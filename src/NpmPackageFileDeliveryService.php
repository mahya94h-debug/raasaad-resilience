<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;
use Throwable;

final class NpmPackageFileDeliveryService
{
    private const CDN_HOST='cdn.raasaad.ir';
    private const MIME_TYPES=[
        'application/javascript','text/css','application/json','text/html','image/svg+xml',
        'image/png','image/jpeg','image/gif','image/webp','image/avif','image/bmp','image/x-icon',
        'font/woff','font/woff2','font/ttf','font/otf','application/wasm','text/plain',
        'application/xml','application/manifest+json','application/pdf',
    ];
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

    public function serve(string $encodedPackage,string $encodedVersion,string $encodedPath,string $method,array $headers): array
    {
        if(!$this->validHost($headers)) return $this->json(421,['error'=>'cdn_host_required']);
        if($method==='OPTIONS') return ['status'=>204,'headers'=>$this->corsHeaders(),'body'=>''];
        if(!in_array($method,['GET','HEAD'],true)) return $this->json(405,['error'=>'method_not_allowed'],['Allow'=>'GET, HEAD, OPTIONS']);
        if(preg_match('/%(?:2f|5c|00)/i',$encodedPackage) ||
            preg_match('/%(?:2f|5c|00)/i',$encodedVersion) ||
            preg_match('/%(?:2f|5c|00)/i',$encodedPath)) return $this->json(404,['error'=>'not_found']);
        $package=rawurldecode($encodedPackage);
        $version=rawurldecode($encodedVersion);
        $filePath=$this->decodeRelativePath($encodedPath);
        if(!$this->validPackageName($package)||!$this->validVersion($version)||$filePath===null) {
            return $this->json(404,['error'=>'not_found']);
        }
        $enabled=$this->db->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='npm'")->fetchColumn();
        if((int)$enabled!==1) return $this->json(503,['error'=>'npm_mirror_disabled']);

        $stmt=$this->db->prepare(
            "SELECT f.id,f.sha256,f.object_key,f.byte_size,f.media_type,f.sri_sha256,f.sri_sha384,f.sri_sha512,
                    f.license_id,f.license_evidence_uri,f.attribution_text,f.scan_engine,f.scan_version,
                    p.id AS parent_id,p.state AS parent_state,p.redistribution_status AS parent_rights,
                    p.namespace,p.package_name AS parent_package,p.version AS parent_version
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
        $stmt->execute(['package'=>$package,'version'=>$version,'path'=>$filePath]);
        $file=$stmt->fetch();
        if(!$file) return $this->json(404,['error'=>'package_file_not_available_locally']);
        if(!in_array($file['media_type'],self::MIME_TYPES,true)||!in_array($file['license_id'],self::LICENSES,true)||
            !$this->validEvidence((string)$file['license_evidence_uri'])||trim((string)$file['attribution_text'])===''||
            trim((string)$file['scan_engine'])===''||trim((string)$file['scan_version'])==='') {
            return $this->json(503,['error'=>'package_file_metadata_invalid']);
        }
        $digest=(string)$file['sha256'];
        $bytes=(int)$file['byte_size'];
        if(!preg_match('/^[a-f0-9]{64}$/D',$digest)||!hash_equals($digest,(string)$file['object_key'])||
            $bytes<1||!$this->store->verify($digest)||!$this->store->isPresent($digest,$bytes)||
            !$this->hasStrongIntegrity($file,$digest)) {
            $this->quarantineMissingObject($file);
            return $this->json(503,['error'=>'package_file_temporarily_unavailable'],['Retry-After'=>'60']);
        }
        $etag='"'.$digest.'"';
        $responseHeaders=$this->corsHeaders()+[
            'Content-Type'=>$file['media_type'],
            'Content-Length'=>(string)$bytes,
            'ETag'=>$etag,
            'Cache-Control'=>'public, max-age=300, must-revalidate',
            'Accept-Ranges'=>'bytes',
            'X-Content-Type-Options'=>'nosniff',
            'Referrer-Policy'=>'no-referrer',
        ];
        if($this->etagMatches($this->header($headers,'if-none-match'),$etag)) {
            unset($responseHeaders['Content-Length']);
            return ['status'=>304,'headers'=>$responseHeaders,'body'=>''];
        }
        return [
            'status'=>200,
            'headers'=>$responseHeaders,
            'internalRedirect'=>'/_cdn_objects/'.$this->store->relativePathFor($digest),
            'body'=>'',
        ];
    }

    private function decodeRelativePath(string $encoded): ?string
    {
        if($encoded===''||strlen($encoded)>1024||str_starts_with($encoded,'/')||str_ends_with($encoded,'/')) return null;
        $parts=explode('/',$encoded);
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

    private function hasStrongIntegrity(array $file,string $digest): bool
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
        } finally {
            fclose($stream);
        }
        foreach($contexts as $algorithm=>$context) {
            $key='sri_'.$algorithm;
            $expected=$algorithm.'-'.base64_encode(hash_final($context,true));
            if(!is_string($file[$key]??null)||!hash_equals($expected,(string)$file[$key])) return false;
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

    private function quarantineMissingObject(array $file): void
    {
        $now=gmdate('c');
        $this->db->beginTransaction();
        try {
            $update=$this->db->prepare(
                "UPDATE resilience_npm_package_files SET state='quarantined',redistribution_status='revoked',updated_at=:updated
                 WHERE id=:id AND state='available_verified' AND redistribution_status='approved'"
            );
            $update->execute(['updated'=>$now,'id'=>$file['id']]);
            if($update->rowCount()===1) {
                $this->db->prepare(
                    "INSERT INTO resilience_cdn_audit_events
                     (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
                     SELECT :parent,'npm','npm_package_file_object_missing','npm-file-delivery-edge',
                       'Approved package file object missing or digest/size binding invalid.',
                       policy_revision,:metadata,:created
                     FROM resilience_cdn_providers WHERE provider_id='npm'"
                )->execute([
                    'parent'=>$file['parent_id'],'metadata'=>json_encode(['file_id'=>$file['id'],'sha256'=>$file['sha256']],
                        JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),'created'=>$now,
                ]);
            }
            $this->db->commit();
        } catch(Throwable $e) {
            if($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function etagMatches(string $header,string $etag): bool
    {
        foreach(explode(',',$header) as $candidate) {
            $candidate=trim($candidate);
            if($candidate==='*'||$candidate===$etag||$candidate==='W/'.$etag) return true;
        }
        return false;
    }

    private function validHost(array $headers): bool
    {
        foreach($headers as $key=>$value) {
            if(strtolower((string)$key)==='host'&&is_string($value)) {
                return strtolower(trim(explode(':',$value,2)[0]))===self::CDN_HOST;
            }
        }
        return false;
    }

    private function header(array $headers,string $name): string
    {
        foreach($headers as $key=>$value) if(strtolower((string)$key)===strtolower($name)&&is_string($value)) return $value;
        return '';
    }

    private function corsHeaders(): array
    {
        return [
            'Access-Control-Allow-Origin'=>'*',
            'Access-Control-Allow-Methods'=>'GET, HEAD, OPTIONS',
            'Access-Control-Allow-Headers'=>'If-None-Match, Range',
            'Cross-Origin-Resource-Policy'=>'cross-origin',
            'X-Content-Type-Options'=>'nosniff',
        ];
    }

    private function json(int $status,array $body,array $headers=[]): array
    {
        return ['status'=>$status,'headers'=>$headers+['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'no-store'],
            'body'=>$body];
    }
}
