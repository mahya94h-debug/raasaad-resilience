<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use Throwable;
use JsonException;

final class NpmPackageFileReviewService
{
    private const LICENSES=[
        '0BSD','Apache-2.0','BSD-2-Clause','BSD-3-Clause','CC0-1.0','CC-BY-4.0',
        'CC-BY-SA-4.0','ISC','MIT','MPL-2.0','OFL-1.1','Unlicense',
    ];
    private const EVIDENCE_HOSTS=[
        'opensource.org','spdx.org','github.com','raw.githubusercontent.com',
        'creativecommons.org','openfontlicense.org','choosealicense.com','www.gnu.org',
    ];

    public function __construct(private PDO $db,private ContentAddressedFilesystemStore $store)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
    }

    public function reviewQueue(array $headers,array $query=[]): array
    {
        if(!$this->operatorAuthorized($headers)) return $this->response(401,['error'=>'operator_unauthorized']);
        $limit=filter_var($query['limit']??100,FILTER_VALIDATE_INT);
        if($limit===false || $limit<1 || $limit>100) return $this->response(422,['error'=>'invalid_limit']);
        $stmt=$this->db->prepare(
            "SELECT f.id,f.package_name,f.version,f.file_path,f.sha256,f.byte_size,f.media_type,
                    f.sri_sha256,f.sri_sha384,f.sri_sha512,f.created_at,
                    a.license_id AS parent_license_id,a.license_evidence_uri AS parent_license_evidence_uri
             FROM resilience_npm_package_files f
             JOIN resilience_cdn_artifacts a ON a.id=f.parent_artifact_id
             WHERE f.state='pending_rights_review' AND f.redistribution_status='pending'
             ORDER BY f.created_at ASC,f.id ASC LIMIT :limit"
        );
        $stmt->bindValue(':limit',$limit,PDO::PARAM_INT);
        $stmt->execute();
        return $this->response(200,[
            'data'=>$stmt->fetchAll(),
            'notice'=>'Parent package license approval is not inherited; review each file and its notices independently.',
        ]);
    }

    public function decide(string $fileId,string $rawBody,array $headers): array
    {
        if(!$this->operatorAuthorized($headers)) return $this->response(401,['error'=>'operator_unauthorized']);
        if(!preg_match('/^[0-9a-f-]{36}$/iD',$fileId)) return $this->response(404,['error'=>'npm_file_not_found']);
        try {$data=json_decode($rawBody,true,16,JSON_THROW_ON_ERROR);}
        catch(JsonException) {return $this->response(422,['error'=>'invalid_npm_file_review_decision']);}
        if(!is_array($data)||array_is_list($data)||
            array_diff(array_keys($data),['action','reason','licenseId','licenseEvidenceUri','attributionText'])) {
            return $this->response(422,['error'=>'invalid_npm_file_review_decision']);
        }
        $action=$data['action']??null;
        $reason=is_string($data['reason']??null)?trim($data['reason']):'';
        if(!in_array($action,['approve','deny','revoke'],true)||strlen($reason)<10||strlen($reason)>500) {
            return $this->response(422,['error'=>'invalid_npm_file_review_decision']);
        }
        $license=$evidence=$attribution=null;
        if($action==='approve') {
            $license=is_string($data['licenseId']??null)?$data['licenseId']:'';
            $evidence=is_string($data['licenseEvidenceUri']??null)?$data['licenseEvidenceUri']:'';
            $attribution=is_string($data['attributionText']??null)?trim($data['attributionText']):'';
            if(!in_array($license,self::LICENSES,true)||!$this->validEvidenceUri($evidence)||
                strlen($attribution)<5||strlen($attribution)>2000) {
                return $this->response(422,['error'=>'npm_file_rights_evidence_invalid']);
            }
        } elseif(isset($data['licenseId'])||isset($data['licenseEvidenceUri'])||isset($data['attributionText'])) {
            return $this->response(422,['error'=>'npm_file_review_fields_not_allowed']);
        }

        $this->db->beginTransaction();
        try {
            $stmt=$this->db->prepare(
                "SELECT f.id,f.parent_artifact_id,f.package_name,f.version,f.file_path,f.sha256,f.object_key,f.byte_size,
                        f.sri_sha256,f.sri_sha384,f.sri_sha512,f.media_type,f.state,f.redistribution_status,
                        a.state AS parent_state,a.redistribution_status AS parent_rights,
                        p.enabled,p.policy_revision
                 FROM resilience_npm_package_files f
                 JOIN resilience_cdn_artifacts a ON a.id=f.parent_artifact_id
                 JOIN resilience_cdn_providers p ON p.provider_id=a.provider_id
                 WHERE f.id=:id AND a.provider_id='npm' AND f.package_name=a.package_name AND f.version=a.version"
            );
            $stmt->execute(['id'=>$fileId]);
            $file=$stmt->fetch();
            if(!$file) {$this->db->rollBack();return $this->response(404,['error'=>'npm_file_not_found']);}
            $now=gmdate('c');
            if($action==='approve') {
                if($file['state']!=='pending_rights_review'||$file['redistribution_status']!=='pending') {
                    $this->db->rollBack();return $this->response(409,['error'=>'npm_file_not_pending_review']);
                }
                if($file['parent_state']!=='available_verified'||$file['parent_rights']!=='approved'||(int)$file['enabled']!==1) {
                    $this->db->rollBack();return $this->response(409,['error'=>'npm_parent_not_eligible']);
                }
                $digest=(string)$file['sha256'];$bytes=(int)$file['byte_size'];
                if(!preg_match('/^[a-f0-9]{64}$/D',$digest)||!hash_equals($digest,(string)$file['object_key'])||
                    !$this->validSri($file,$digest) || !$this->store->isPresent($digest,$bytes)||!$this->store->verify($digest)) {
                    $this->db->prepare(
                        "UPDATE resilience_npm_package_files SET state='quarantined',updated_at=:updated WHERE id=:id"
                    )->execute(['updated'=>$now,'id'=>$fileId]);
                    $this->audit($file,'npm_package_file_object_missing',
                        'Operator review found a missing or invalid private file object.',['sha256'=>$digest]);
                    $this->db->commit();
                    return $this->response(409,['error'=>'npm_file_object_unavailable']);
                }
                $update=$this->db->prepare(
                    "UPDATE resilience_npm_package_files
                     SET state='available_verified',redistribution_status='approved',license_id=:license,
                         license_evidence_uri=:evidence,attribution_text=:attribution,updated_at=:updated
                     WHERE id=:id AND state='pending_rights_review' AND redistribution_status='pending'
                       AND EXISTS (SELECT 1 FROM resilience_cdn_artifacts a
                         JOIN resilience_cdn_providers p ON p.provider_id=a.provider_id
                         WHERE a.id=resilience_npm_package_files.parent_artifact_id AND a.provider_id='npm'
                           AND a.state='available_verified' AND a.redistribution_status='approved' AND p.enabled=1)"
                );
                $update->execute([
                    'license'=>$license,'evidence'=>$evidence,'attribution'=>$attribution,
                    'updated'=>$now,'id'=>$fileId,
                ]);
                if($update->rowCount()!==1) {
                    $this->db->rollBack();return $this->response(409,['error'=>'npm_parent_not_eligible']);
                }
                $this->audit($file,'npm_package_file_approved',$reason,[
                    'license_id'=>$license,'license_evidence_uri'=>$evidence,'attribution_text'=>$attribution,
                ]);
            } elseif($action==='deny') {
                if($file['state']!=='pending_rights_review'||$file['redistribution_status']!=='pending') {
                    $this->db->rollBack();return $this->response(409,['error'=>'npm_file_not_pending_review']);
                }
                $this->db->prepare(
                    "UPDATE resilience_npm_package_files SET state='denied_rights',redistribution_status='denied',updated_at=:updated
                     WHERE id=:id AND state='pending_rights_review' AND redistribution_status='pending'"
                )->execute(['updated'=>$now,'id'=>$fileId]);
                $this->audit($file,'npm_package_file_denied',$reason,[]);
            } else {
                if($file['state']!=='available_verified'||$file['redistribution_status']!=='approved') {
                    $this->db->rollBack();return $this->response(409,['error'=>'npm_file_not_approved']);
                }
                $this->db->prepare(
                    "UPDATE resilience_npm_package_files SET state='denied_rights',redistribution_status='revoked',updated_at=:updated
                     WHERE id=:id AND state='available_verified' AND redistribution_status='approved'"
                )->execute(['updated'=>$now,'id'=>$fileId]);
                $this->audit($file,'npm_package_file_revoked',$reason,[]);
            }
            $this->db->commit();
            return $this->response(200,['id'=>$fileId,'action'=>$action,'status'=>$action==='approve'?'available_verified':($action==='deny'?'denied_rights':'revoked')]);
        } catch(Throwable $e) {
            if($this->db->inTransaction()) $this->db->rollBack();
            error_log('RaaSaaD npm file rights review failed: '.$e->getMessage());
            return $this->response(500,['error'=>'npm_file_review_failed']);
        }
    }

    private function audit(array $file,string $action,string $reason,array $metadata): void
    {
        $this->db->prepare(
            "INSERT INTO resilience_cdn_audit_events
             (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
             SELECT a.id,'npm',:action,'operator',:reason,p.policy_revision,:metadata,:created
             FROM resilience_cdn_artifacts a JOIN resilience_cdn_providers p ON p.provider_id=a.provider_id
             WHERE a.id=:parent"
        )->execute([
            'action'=>$action,'reason'=>$reason,
            'metadata'=>json_encode($metadata+[
                'npm_file_id'=>$file['id'],'package_name'=>$file['package_name'],
                'version'=>$file['version'],'file_path'=>$file['file_path'],'sha256'=>$file['sha256'],
            ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
            'created'=>gmdate('c'),'parent'=>$file['parent_artifact_id'],
        ]);
    }

    private function validSri(array $file,string $sha256): bool
    {
        $lengths=['sri_sha256'=>32,'sri_sha384'=>48,'sri_sha512'=>64];
        foreach($lengths as $field=>$length) {
            $value=$file[$field]??null;
            if(!is_string($value)||!preg_match('/^sha(256|384|512)-([A-Za-z0-9+\\/]+={0,2})$/D',$value,$match)) return false;
            $raw=base64_decode($match[2],true);
            if($raw===false||strlen($raw)!==$length) return false;
            if($field==='sri_sha256') {
                $expected=hex2bin($sha256);
                if($expected===false||!hash_equals($expected,$raw)) return false;
            }
        }
        return true;
    }

    private function operatorAuthorized(array $headers): bool
    {
        $expected=getenv('RESILIENCE_OPERATOR_TOKEN')?:'';
        $authorization=$headers['authorization']??$headers['Authorization']??'';
        if(strlen($expected)<32||!is_string($authorization)||
            !preg_match('/^Bearer ([A-Za-z0-9._~+\/-]{32,512})$/D',$authorization,$match)) return false;
        return hash_equals(hash('sha256',$expected),hash('sha256',$match[1]));
    }

    private function validEvidenceUri(string $uri): bool
    {
        if($uri===''||strlen($uri)>2048||trim($uri)!==$uri) return false;
        $parts=parse_url($uri);
        if(!is_array($parts)||strtolower((string)($parts['scheme']??''))!=='https'||
            isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment'])||
            (isset($parts['port'])&&$parts['port']!==443)) return false;
        $host=strtolower((string)($parts['host']??''));
        return App::validHost($host)&&in_array($host,self::EVIDENCE_HOSTS,true)&&
            App::validRelativePath((string)($parts['path']??'/'));
    }

    private function response(int $status,array $body): array
    {
        return ['status'=>$status,'body'=>$body];
    }
}
