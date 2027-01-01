<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use Throwable;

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

    public function reviewQueue(array $query,array $headers): array
    {
        if(!$this->authorized($headers)) return $this->response(401,['error'=>'operator_unauthorized']);
        $limit=filter_var($query['limit']??'100',FILTER_VALIDATE_INT);
        if($limit===false || $limit<1 || $limit>100) return $this->response(422,['error'=>'invalid_limit']);
        $stmt=$this->db->prepare(
            "SELECT f.id,f.parent_artifact_id,f.package_name,f.version,f.file_path,f.sha256,f.object_key,f.byte_size,
                    f.media_type,f.scan_engine,f.scan_version,f.created_at,
                    p.sha256 AS parent_sha256,p.object_key AS parent_object_key,p.byte_size AS parent_byte_size
             FROM resilience_npm_package_files f
             JOIN resilience_cdn_artifacts p ON p.id=f.parent_artifact_id
             JOIN resilience_cdn_providers provider ON provider.provider_id=p.provider_id
             WHERE f.state='pending_rights_review' AND f.redistribution_status='pending'
               AND p.provider_id='npm' AND p.state='available_verified' AND p.redistribution_status='approved'
               AND provider.enabled=1 AND f.package_name=(CASE WHEN p.namespace<>'' THEN p.namespace||'/'||p.package_name ELSE p.package_name END)
               AND p.license_id IS NOT NULL AND p.license_evidence_uri IS NOT NULL
             ORDER BY f.created_at ASC,f.id ASC LIMIT :limit"
        );
        $stmt->bindValue(':limit',$limit,PDO::PARAM_INT);
        $stmt->execute();
        $data=[];
        foreach($stmt->fetchAll() as $row) {
            if(!hash_equals((string)$row['sha256'],(string)$row['object_key']) ||
                !hash_equals((string)$row['parent_sha256'],(string)$row['parent_object_key']) ||
                !$this->store->verify((string)$row['sha256']) ||
                !$this->store->isPresent((string)$row['sha256'],(int)$row['byte_size']) ||
                !$this->store->verify((string)$row['parent_sha256']) ||
                !$this->store->isPresent((string)$row['parent_sha256'],(int)$row['parent_byte_size'])) continue;
            unset($row['object_key'],$row['parent_sha256'],$row['parent_object_key'],$row['parent_byte_size']);
            $data[]=$row;
        }
        return $this->response(200,['data'=>$data]);
    }

    public function decide(string $fileId,string $rawBody,array $headers): array
    {
        $actor=$this->credential($headers);
        if($actor==='') return $this->response(401,['error'=>'operator_unauthorized']);
        if(!preg_match('/^[0-9a-f-]{36}$/iD',$fileId)) return $this->response(404,['error'=>'package_file_not_found']);
        try {$data=json_decode($rawBody,true,16,JSON_THROW_ON_ERROR);}
        catch(\JsonException) {return $this->response(422,['error'=>'invalid_package_file_decision']);}
        $allowed=['action','reason','licenseId','licenseEvidenceUri','attributionText'];
        if(!is_array($data)||array_is_list($data)||array_diff(array_keys($data),$allowed)) {
            return $this->response(422,['error'=>'invalid_package_file_decision']);
        }
        $action=$data['action']??null;
        $reason=is_string($data['reason']??null)?trim($data['reason']):'';
        if(!in_array($action,['approve','deny','revoke'],true)||strlen($reason)<20||strlen($reason)>1000) {
            return $this->response(422,['error'=>'invalid_package_file_decision']);
        }
        $licenseId=is_string($data['licenseId']??null)?trim($data['licenseId']):'';
        $evidence=is_string($data['licenseEvidenceUri']??null)?trim($data['licenseEvidenceUri']):'';
        $attribution=is_string($data['attributionText']??null)?trim($data['attributionText']):'';
        if($action==='approve' && (!in_array($licenseId,self::LICENSES,true)||
            !$this->validEvidence($evidence)||strlen($attribution)<10||strlen($attribution)>2000)) {
            return $this->response(422,['error'=>'file_level_rights_evidence_required']);
        }

        $this->db->beginTransaction();
        try {
            $stmt=$this->db->prepare(
                "SELECT f.*,p.package_name AS parent_package,p.version AS parent_version,p.state AS parent_state,
                        p.redistribution_status AS parent_rights,p.license_id AS parent_license,
                        p.license_evidence_uri AS parent_evidence,p.sha256 AS parent_sha256,p.object_key AS parent_object_key,
                        p.byte_size AS parent_byte_size,provider.enabled,provider.policy_revision
                 FROM resilience_npm_package_files f
                 JOIN resilience_cdn_artifacts p ON p.id=f.parent_artifact_id
                 JOIN resilience_cdn_providers provider ON provider.provider_id=p.provider_id
                 WHERE f.id=:id AND p.provider_id='npm'
                   AND f.package_name=(CASE WHEN p.namespace<>'' THEN p.namespace||'/'||p.package_name ELSE p.package_name END) LIMIT 1"
            );
            $stmt->execute(['id'=>$fileId]);
            $file=$stmt->fetch();
            if(!$file) {$this->db->rollBack();return $this->response(404,['error'=>'package_file_not_found']);}
            $pending=$file['state']==='pending_rights_review'&&$file['redistribution_status']==='pending';
            $approved=$file['state']==='available_verified'&&$file['redistribution_status']==='approved';
            if(($action==='revoke'?!($pending||$approved):!$pending)) {
                $this->db->rollBack();
                return $this->response(409,['error'=>'package_file_not_in_decision_state']);
            }
            if($action!=='revoke' && ($file['parent_state']!=='available_verified'||$file['parent_rights']!=='approved'||
                (int)$file['enabled']!==1||!$file['parent_license']||!$file['parent_evidence']||
                !preg_match('/^[a-f0-9]{64}$/D',(string)$file['sha256'])||
                !hash_equals((string)$file['sha256'],(string)$file['object_key'])||
                (int)$file['byte_size']<1||trim((string)$file['scan_engine'])===''||trim((string)$file['scan_version'])===''||
                !hash_equals((string)$file['parent_sha256'],(string)$file['parent_object_key'])||
                !$this->store->verify((string)$file['sha256'])||
                !$this->store->isPresent((string)$file['sha256'],(int)$file['byte_size'])||
                !$this->store->verify((string)$file['parent_sha256'])||
                !$this->store->isPresent((string)$file['parent_sha256'],(int)$file['parent_byte_size']))) {
                $this->db->rollBack();
                return $this->response(409,['error'=>'parent_or_file_verification_unavailable']);
            }
            $now=gmdate('c');
            if($action==='approve') {
                $update=$this->db->prepare(
                    "UPDATE resilience_npm_package_files SET redistribution_status='approved',state='available_verified',
                       license_id=:license,license_evidence_uri=:evidence,attribution_text=:attribution,updated_at=:updated
                     WHERE id=:id AND state='pending_rights_review' AND redistribution_status='pending'"
                );
                $update->execute(['license'=>$licenseId,'evidence'=>$evidence,'attribution'=>$attribution,'updated'=>$now,'id'=>$fileId]);
                $nextState='available_verified';$nextRights='approved';
            } elseif($action==='deny') {
                $this->db->prepare(
                    "UPDATE resilience_npm_package_files SET redistribution_status='denied',state='denied_rights',updated_at=:updated
                     WHERE id=:id AND state='pending_rights_review' AND redistribution_status='pending'"
                )->execute(['updated'=>$now,'id'=>$fileId]);
                $nextState='denied_rights';$nextRights='denied';
            } else {
                $this->db->prepare(
                    "UPDATE resilience_npm_package_files SET redistribution_status='revoked',state='quarantined',updated_at=:updated
                     WHERE id=:id AND state='pending_rights_review' AND redistribution_status='pending'"
                )->execute(['updated'=>$now,'id'=>$fileId]);
                $nextState='quarantined';$nextRights='revoked';
            }
            $auditAction='npm_package_file_'.$action;
            $this->db->prepare(
                "INSERT INTO resilience_cdn_audit_events
                 (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
                 VALUES (:parent,'npm',:action,:actor,:reason,:policy,:metadata,:created)"
            )->execute([
                'parent'=>$file['parent_artifact_id'],'action'=>$auditAction,'actor'=>$actor,'reason'=>$reason,
                'policy'=>$file['policy_revision'],
                'metadata'=>json_encode([
                    'file_id'=>$fileId,'package'=>$file['package_name'],'version'=>$file['version'],
                    'file_path'=>$file['file_path'],'sha256'=>$file['sha256'],'byte_size'=>(int)$file['byte_size'],
                    'license_id'=>$action==='approve'?$licenseId:null,
                    'license_evidence_uri'=>$action==='approve'?$evidence:null,
                    'attribution_text'=>$action==='approve'?$attribution:null,
                    'state_after'=>$nextState,'rights_after'=>$nextRights,
                ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
                'created'=>$now,
            ]);
            $this->db->commit();
            return $this->response(200,['id'=>$fileId,'state'=>$nextState,'redistributionStatus'=>$nextRights]);
        } catch(Throwable $e) {
            if($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function validEvidence(string $uri): bool
    {
        if($uri===''||strlen($uri)>2048||trim($uri)!==$uri) return false;
        $parts=parse_url($uri);
        if(!is_array($parts)||strtolower((string)($parts['scheme']??''))!=='https'||
            isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||
            isset($parts['fragment'])||isset($parts['port'])) return false;
        $host=strtolower((string)($parts['host']??''));
        foreach(self::EVIDENCE_HOSTS as $allowed) if($host===$allowed||str_ends_with($host,'.'.$allowed)) return true;
        return false;
    }

    private function authorized(array $headers): bool {return $this->credential($headers)!=='';}

    private function credential(array $headers): string
    {
        $expected=getenv('RESILIENCE_OPERATOR_TOKEN')?:'';
        $authorization=$headers['authorization']??$headers['Authorization']??'';
        if(strlen($expected)<32||!is_string($authorization)||
            !preg_match('/^Bearer ([A-Za-z0-9._~+\/-]{32,512})$/D',$authorization,$match)) return '';
        return hash_equals(hash('sha256',$expected),hash('sha256',$match[1]))?hash('sha256',$match[1]):'';
    }

    private function response(int $status,array $body): array {return ['status'=>$status,'body'=>$body];}
}
