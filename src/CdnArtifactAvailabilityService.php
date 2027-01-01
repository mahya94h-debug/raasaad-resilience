<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;

final class CdnArtifactAvailabilityService
{
    private const CDN_HOST='cdn.raasaad.ir';
    private const LICENSES=[
        '0BSD','Apache-2.0','BSD-2-Clause','BSD-3-Clause','CC0-1.0','CC-BY-4.0',
        'CC-BY-SA-4.0','ISC','MIT','MPL-2.0','OFL-1.1','Unlicense',
    ];

    public function __construct(private PDO $db,private ContentAddressedFilesystemStore $store)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
    }

    public function check(string $rawBody,array $headers): array
    {
        if(!$this->validHost($headers)) return $this->response(421,['error'=>'cdn_host_required']);
        try {$request=json_decode($rawBody,true,16,JSON_THROW_ON_ERROR);}
        catch(\JsonException) {return $this->response(422,['error'=>'invalid_cdn_availability_request']);}
        if(!is_array($request)||array_is_list($request)||array_diff(array_keys($request),['artifacts'])||
            !is_array($request['artifacts']??null)||!array_is_list($request['artifacts'])||
            count($request['artifacts'])<1||count($request['artifacts'])>100) {
            return $this->response(422,['error'=>'invalid_cdn_availability_request']);
        }
        $items=[];
        foreach($request['artifacts'] as $entry) {
            if(!is_array($entry)||array_is_list($entry)||array_diff(array_keys($entry),['provider','package','version','path'])||
                ($entry['provider']??null)!=='cdnjs'||
                !is_string($entry['package']??null)||!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,199}$/D',$entry['package'])||
                !is_string($entry['version']??null)||!$this->validVersion($entry['version'])||
                !is_string($entry['path']??null)||$this->safePath($entry['path'])===null) {
                return $this->response(422,['error'=>'invalid_cdn_artifact_coordinate']);
            }
            $items[]=['provider'=>'cdnjs','package'=>$entry['package'],'version'=>$entry['version'],
                'path'=>$this->safePath($entry['path'])];
        }
        $enabled=$this->db->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='cdnjs'")->fetchColumn();
        if((int)$enabled!==1) return $this->response(503,['error'=>'cdnjs_mirror_disabled']);
        $lookup=$this->db->prepare(
            "SELECT a.id,a.sha256,a.object_key,a.byte_size,a.media_type,a.sri_sha256,a.sri_sha384,a.sri_sha512,
                    a.license_id,a.license_evidence_uri,a.attribution_text
             FROM resilience_cdn_artifacts a
             JOIN resilience_cdn_providers p ON p.provider_id=a.provider_id AND p.enabled=1
             WHERE a.provider_id='cdnjs' AND a.namespace='' AND a.package_name=:package
               AND a.version=:version AND a.path=:path
               AND a.state='available_verified' AND a.redistribution_status='approved'
               AND a.license_id IS NOT NULL AND a.license_evidence_uri IS NOT NULL AND a.attribution_text IS NOT NULL
             LIMIT 1"
        );
        $results=[];
        foreach($items as $coordinate) {
            $lookup->execute(['package'=>$coordinate['package'],'version'=>$coordinate['version'],'path'=>$coordinate['path']]);
            $artifact=$lookup->fetch();
            if(!$artifact||!in_array($artifact['license_id'],self::LICENSES,true)||
                !$this->validEvidence((string)$artifact['license_evidence_uri'])||
                trim((string)$artifact['attribution_text'])==='') {
                $results[]=$coordinate+['available'=>false,'url'=>null];
                continue;
            }
            $digest=(string)$artifact['sha256'];$bytes=(int)$artifact['byte_size'];
            $available=preg_match('/^[a-f0-9]{64}$/D',$digest)&&hash_equals($digest,(string)$artifact['object_key'])&&
                $bytes>0&&$this->store->verify($digest)&&$this->store->isPresent($digest,$bytes)&&
                $this->integrityMatches($artifact,$digest);
            if(!$available) {
                $results[]=$coordinate+['available'=>false,'url'=>null];
                continue;
            }
            $segments=array_merge(['cdnjs',$coordinate['package'],$coordinate['version']],explode('/',$coordinate['path']));
            $url='https://cdn.raasaad.ir/'.implode('/',array_map('rawurlencode',$segments));
            $results[]=$coordinate+[
                'available'=>true,'url'=>$url,'mediaType'=>$artifact['media_type'],'bytes'=>$bytes,
                'sri'=>['sha256'=>$artifact['sri_sha256'],'sha384'=>$artifact['sri_sha384'],'sha512'=>$artifact['sri_sha512']],
                'license'=>$artifact['license_id'],'licenseEvidenceUri'=>$artifact['license_evidence_uri'],
                'attribution'=>$artifact['attribution_text'],
            ];
        }
        return $this->response(200,['count'=>count($results),'data'=>$results]);
    }

    private function safePath(string $path): ?string
    {
        if($path===''||strlen($path)>1024||str_starts_with($path,'/')||str_ends_with($path,'/')||
            preg_match('/%(?:2f|5c|00)/i',$path)) return null;
        $parts=explode('/',$path);
        if(count($parts)>32) return null;
        $decoded=[];
        foreach($parts as $part) {
            $value=rawurldecode($part);
            if($value===''||$value==='.'||$value==='..'||str_contains($value,'/')||str_contains($value,'\\')||
                preg_match('/[\\x00-\\x20\\x7F?#]/',$value)) return null;
            $decoded[]=$value;
        }
        return implode('/',$decoded);
    }

    private function validVersion(string $version): bool
    {
        return strlen($version)<=160&&(bool)preg_match(
            '#^(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)(?:-[0-9A-Za-z.-]+)?(?:\\+[0-9A-Za-z.-]+)?$#D',
            $version
        );
    }

    private function integrityMatches(array $artifact,string $digest): bool
    {
        $stream=$this->store->open($digest);
        $contexts=['sha256'=>hash_init('sha256'),'sha384'=>hash_init('sha384'),'sha512'=>hash_init('sha512')];
        try {
            while(!feof($stream)) {
                $chunk=fread($stream,65536);
                if($chunk===false) return false;
                if($chunk==='') continue;
                foreach($contexts as $context) hash_update($context,$chunk);
            }
        } finally {fclose($stream);}
        foreach($contexts as $algorithm=>$context) {
            $expected=$algorithm.'-'.base64_encode(hash_final($context,true));
            if(!is_string($artifact['sri_'.$algorithm]??null)||!hash_equals($expected,(string)$artifact['sri_'.$algorithm])) return false;
        }
        return true;
    }

    private function validEvidence(string $uri): bool
    {
        if($uri===''||strlen($uri)>2048||trim($uri)!==$uri) return false;
        $parts=parse_url($uri);
        if(!is_array($parts)||strtolower((string)($parts['scheme']??''))!=='https'||
            isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||
            isset($parts['fragment'])||isset($parts['port'])) return false;
        $host=strtolower((string)($parts['host']??''));
        foreach(['opensource.org','spdx.org','github.com','raw.githubusercontent.com','creativecommons.org',
            'openfontlicense.org','choosealicense.com','www.gnu.org'] as $allowed) {
            if($host===$allowed||str_ends_with($host,'.'.$allowed)) return true;
        }
        return false;
    }

    private function validHost(array $headers): bool
    {
        foreach($headers as $key=>$value) if(strtolower((string)$key)==='host'&&is_string($value)) {
            return strtolower(trim(explode(':',$value,2)[0]))===self::CDN_HOST;
        }
        return false;
    }

    private function response(int $status,array $body): array
    {
        return ['status'=>$status,'headers'=>['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'no-store'],'body'=>$body];
    }
}
