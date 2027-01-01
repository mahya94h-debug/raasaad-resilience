<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;

final class NpmPackageFileAvailabilityService
{
    private const CDN_HOST='cdn.raasaad.ir';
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

    public function check(string $rawBody,array $headers): array
    {
        if(!$this->validHost($headers)) return $this->response(421,['error'=>'cdn_host_required']);
        try {$request=json_decode($rawBody,true,16,JSON_THROW_ON_ERROR);}
        catch(\JsonException) {return $this->response(422,['error'=>'invalid_file_availability_request']);}
        if(!is_array($request)||array_is_list($request)||array_diff(array_keys($request),['files'])||
            !is_array($request['files']??null)||!array_is_list($request['files'])||
            count($request['files'])<1||count($request['files'])>100) {
            return $this->response(422,['error'=>'invalid_file_availability_request']);
        }
        $files=[];
        foreach($request['files'] as $entry) {
            if(!is_array($entry)||array_is_list($entry)||array_diff(array_keys($entry),['package','version','path'])||
                !is_string($entry['package']??null)||!$this->validPackageName($entry['package'])||
                !is_string($entry['version']??null)||!$this->validVersion($entry['version'])||
                !is_string($entry['path']??null)||$this->decodeRelativePath($entry['path'])===null) {
                return $this->response(422,['error'=>'invalid_package_file_coordinate']);
            }
            $files[]=['package'=>$entry['package'],'version'=>$entry['version'],
                'path'=>$this->decodeRelativePath($entry['path'])];
        }
        $enabled=$this->db->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='npm'")->fetchColumn();
        if((int)$enabled!==1) return $this->response(503,['error'=>'npm_mirror_disabled']);

        $lookup=$this->db->prepare(
            "SELECT f.id,f.sha256,f.object_key,f.byte_size,f.media_type,f.sri_sha256,f.sri_sha384,f.sri_sha512,
                    f.license_id,f.license_evidence_uri,f.attribution_text,f.scan_engine,f.scan_version
             FROM resilience_npm_package_files f
             JOIN resilience_cdn_artifacts p ON p.id=f.parent_artifact_id
             JOIN resilience_cdn_providers provider ON provider.provider_id=p.provider_id
             WHERE f.package_name=:package AND f.version=:version AND f.file_path=:path
               AND f.state='available_verified' AND f.redistribution_status='approved'
               AND f.license_id IS NOT NULL AND f.license_evidence_uri IS NOT NULL AND f.attribution_text IS NOT NULL
               AND p.provider_id='npm' AND p.path='package.tgz'
               AND p.state='available_verified' AND p.redistribution_status='approved' AND provider.enabled=1
               AND f.package_name=(CASE WHEN p.namespace<>'' THEN p.namespace||'/'||p.package_name ELSE p.package_name END)
               AND f.version=p.version
             LIMIT 1"
        );
        $results=[];
        foreach($files as $coordinate) {
            $lookup->execute($coordinate);
            $row=$lookup->fetch();
            if(!$row||!in_array($row['media_type'],[
                'application/javascript','text/css','application/json','text/html','image/svg+xml',
                'image/png','image/jpeg','image/gif','image/webp','image/avif','image/bmp','image/x-icon',
                'font/woff','font/woff2','font/ttf','font/otf','application/wasm','text/plain',
                'application/xml','application/manifest+json','application/pdf',
            ],true)||!in_array($row['license_id'],self::LICENSES,true)||
                !$this->validEvidence((string)$row['license_evidence_uri'])||
                trim((string)$row['attribution_text'])===''||
                trim((string)$row['scan_engine'])===''||trim((string)$row['scan_version'])==='') {
                $results[]=$coordinate+['available'=>false,'url'=>null];
                continue;
            }
            $digest=(string)$row['sha256'];$bytes=(int)$row['byte_size'];
            $available=preg_match('/^[a-f0-9]{64}$/D',$digest)&&hash_equals($digest,(string)$row['object_key'])&&
                $bytes>0&&$this->store->verify($digest)&&$this->store->isPresent($digest,$bytes)&&
                $this->hasStrongIntegrity($row,$digest);
            if(!$available) {
                $results[]=$coordinate+['available'=>false,'url'=>null];
                continue;
            }
            $results[]=$coordinate+[
                'available'=>true,
                'url'=>$this->deliveryUrl($coordinate['package'],$coordinate['version'],$coordinate['path']),
                'mediaType'=>$row['media_type'],'bytes'=>$bytes,
                'sri'=>['sha256'=>$row['sri_sha256'],'sha384'=>$row['sri_sha384'],'sha512'=>$row['sri_sha512']],
                'license'=>$row['license_id'],'licenseEvidenceUri'=>$row['license_evidence_uri'],
                'attribution'=>$row['attribution_text'],
            ];
        }
        return $this->response(200,['count'=>count($results),'data'=>$results]);
    }

    private function deliveryUrl(string $package,string $version,string $path): string
    {
        $packageParts=explode('/',$package);
        $encodedPackage=str_starts_with($package,'@')
            ?'@'.rawurlencode(substr($packageParts[0],1)).'/'.rawurlencode($packageParts[1])
            :rawurlencode($package);
        $encodedPath=implode('/',array_map('rawurlencode',explode('/',$path)));
        return 'https://cdn.raasaad.ir/npm/'.$encodedPackage.'@'.rawurlencode($version).'/'.$encodedPath;
    }

    private function decodeRelativePath(string $path): ?string
    {
        if($path===''||strlen($path)>1024||str_starts_with($path,'/')||str_ends_with($path,'/')||
            preg_match('/%(?:2f|5c|00)/i',$path)) return null;
        $parts=explode('/',$path);
        if(count($parts)>32) return null;
        $decoded=[];
        foreach($parts as $part) {
            $value=rawurldecode($part);
            if($value===''||$value==='.'||$value==='..'||str_contains($value,'/')||str_contains($value,'\\')||
                preg_match('/[\\x00-\\x20\\x7F]/',$value)) return null;
            $decoded[]=$value;
        }
        return implode('/',$decoded);
    }

    private function validPackageName(string $name): bool
    {
        if($name===''||strlen($name)>214||preg_match('/[\\x00-\\x20\\x7F]/',$name)) return false;
        $segment='[a-z0-9][a-z0-9._~-]*';
        return (bool)(preg_match('#^'.$segment.'$#D',$name)||
            preg_match('#^@[a-z0-9][a-z0-9._~-]*/'.$segment.'$#D',$name));
    }

    private function validVersion(string $version): bool
    {
        return strlen($version)<=160&&(bool)preg_match(
            '#^(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)(?:-[0-9A-Za-z.-]+)?(?:\\+[0-9A-Za-z.-]+)?$#D',
            $version
        );
    }

    private function hasStrongIntegrity(array $row,string $digest): bool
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
            if(!is_string($row['sri_'.$algorithm]??null)||!hash_equals($expected,(string)$row['sri_'.$algorithm])) return false;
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
        foreach(self::EVIDENCE_HOSTS as $allowed) if($host===$allowed||str_ends_with($host,'.'.$allowed)) return true;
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
