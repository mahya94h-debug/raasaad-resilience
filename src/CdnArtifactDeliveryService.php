<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;
use Throwable;

final class CdnArtifactDeliveryService
{
    private const CDN_HOST = 'cdn.raasaad.ir';
    private const MAX_BYTES = 10485760;
    private const SAFE_MIME_TYPES = [
        'application/javascript','text/javascript','application/x-javascript','text/css',
        'font/woff','font/woff2','font/ttf','font/otf','application/font-woff',
        'application/vnd.ms-fontobject','application/wasm','application/json','text/plain',
        'image/png','image/jpeg','image/gif','image/webp','image/avif','image/svg+xml',
        'application/octet-stream',
    ];

    public function __construct(private PDO $db, private ContentAddressedFilesystemStore $store)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed> */
    public function serve(string $library,string $version,string $file,string $method,array $headers): array
    {
        if (!$this->validHost($headers)) { return $this->response(421,['error'=>'cdn_host_required']); }
        if (!in_array($method,['GET','HEAD','OPTIONS'],true)) {
            return $this->response(405,['error'=>'method_not_allowed'],['Allow'=>'GET, HEAD, OPTIONS']);
        }
        if ($method==='OPTIONS') { return $this->optionsResponse(); }
        if (preg_match('/%(?:2f|5c|00|25)/i',$file)) {
            return $this->response(404,['error'=>'not_found']);
        }
        $file=rawurldecode($file);
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,199}$/D',$library) ||
            !preg_match('/^[0-9][A-Za-z0-9.+_-]{0,159}$/D',$version) ||
            !$this->validFilePath($file)) {
            return $this->response(404,['error'=>'not_found']);
        }
        return $this->serveArtifact('cdnjs','',$library,$version,$file,$method,$headers);
    }

    /** @return array<string,mixed> */
    public function serveJsdelivr(string $encodedPackage,string $encodedVersion,string $encodedFile,string $method,array $headers): array
    {
        if (!$this->validHost($headers)) { return $this->response(421,['error'=>'cdn_host_required']); }
        if (!in_array($method,['GET','HEAD','OPTIONS'],true)) {
            return $this->response(405,['error'=>'method_not_allowed'],['Allow'=>'GET, HEAD, OPTIONS']);
        }
        if ($method==='OPTIONS') { return $this->optionsResponse(); }
        if (preg_match('/%(?:2f|5c|00|25)/i',$encodedFile)) {
            return $this->response(404,['error'=>'not_found']);
        }
        $package=rawurldecode($encodedPackage);
        $version=rawurldecode($encodedVersion);
        $file=rawurldecode($encodedFile);
        if (!$this->validPackageName($package) || !$this->validNpmVersion($version) || !$this->validFilePath($file)) {
            return $this->response(404,['error'=>'not_found']);
        }
        if (str_starts_with($package,'@')) {
            [$namespace,$packageName]=explode('/',$package,2);
        } else {
            $namespace='';
            $packageName=$package;
        }
        return $this->serveArtifact('jsdelivr',$namespace,$packageName,$version,$file,$method,$headers);
    }

    /** @return array<string,mixed> */
    private function serveArtifact(string $provider,string $namespace,string $package,string $version,string $file,string $method,array $headers): array
    {
        $stmt=$this->db->prepare(
            "SELECT a.id,a.sha256,a.object_key,a.byte_size,a.media_type,a.verified_at
             FROM resilience_cdn_artifacts a
             JOIN resilience_cdn_providers p ON p.provider_id=a.provider_id AND p.enabled=1
             WHERE a.provider_id=:provider AND a.namespace=:namespace AND a.package_name=:package
               AND a.version=:version AND a.path=:path
               AND a.state='available_verified' AND a.redistribution_status='approved'
             LIMIT 1"
        );
        $stmt->execute([
            'provider'=>$provider,'namespace'=>$namespace,'package'=>$package,'version'=>$version,'path'=>$file,
        ]);
        $artifact=$stmt->fetch();
        if (!$artifact) { return $this->response(404,['error'=>'artifact_not_available']); }

        $digest=(string)$artifact['sha256'];
        $bytes=(int)$artifact['byte_size'];
        $mime=(string)$artifact['media_type'];
        if (!preg_match('/^[a-f0-9]{64}$/D',$digest) || !hash_equals($digest,(string)$artifact['object_key']) ||
            $bytes<1 || $bytes>self::MAX_BYTES || !in_array($mime,self::SAFE_MIME_TYPES,true)) {
            return $this->response(404,['error'=>'artifact_not_available']);
        }
        if (!$this->store->isPresent($digest,$bytes)) {
            $this->quarantineMissingObject($artifact['id'],$provider);
            return $this->response(503,['error'=>'artifact_temporarily_unavailable']);
        }

        $etag='"'.$digest.'"';
        $responseHeaders=[
            'Content-Type'=>$mime,
            'Content-Length'=>(string)$bytes,
            'ETag'=>$etag,
            'Cache-Control'=>'public, max-age=3600',
            'Accept-Ranges'=>'bytes',
            'Access-Control-Allow-Origin'=>'*',
            'Access-Control-Allow-Methods'=>'GET, HEAD, OPTIONS',
            'Access-Control-Allow-Headers'=>'Range, If-None-Match',
            'Access-Control-Expose-Headers'=>'Content-Length, Content-Range, ETag, Accept-Ranges',
            'Cross-Origin-Resource-Policy'=>'cross-origin',
            'X-Content-Type-Options'=>'nosniff',
            'Referrer-Policy'=>'no-referrer',
        ];
        $modified=strtotime((string)$artifact['verified_at']);
        if ($modified!==false) {
            $responseHeaders['Last-Modified']=gmdate('D, d M Y H:i:s',$modified).' GMT';
        }
        if ($this->etagMatches($this->header($headers,'if-none-match'),$etag)) {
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

    private function quarantineMissingObject(string $artifactId,string $provider): void
    {
        $now=gmdate('c');
        $this->db->beginTransaction();
        try {
            $update=$this->db->prepare(
                "UPDATE resilience_cdn_artifacts SET state='quarantined',updated_at=:updated
                 WHERE id=:id AND provider_id=:provider AND state='available_verified'
                   AND redistribution_status='approved'"
            );
            $update->execute(['updated'=>$now,'id'=>$artifactId,'provider'=>$provider]);
            if ($update->rowCount()===1) {
                $policy=$this->db->prepare('SELECT policy_revision FROM resilience_cdn_providers WHERE provider_id=:provider');
                $policy->execute(['provider'=>$provider]);
                $audit=$this->db->prepare(
                    'INSERT INTO resilience_cdn_audit_events
                     (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
                     VALUES (:artifact,:provider,\'object_missing\',\'cdn-edge\',
                       \'Verified private object is missing or has a size mismatch.\',:policy,\'{}\',:created)'
                );
                $audit->execute([
                    'artifact'=>$artifactId,'provider'=>$provider,
                    'policy'=>(string)($policy->fetchColumn()?:'unversioned'),'created'=>$now,
                ]);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            throw $e;
        }
    }

    private function validHost(array $headers): bool
    {
        $host=strtolower(trim(explode(':',$this->header($headers,'host'),2)[0]));
        return $host===self::CDN_HOST;
    }

    private function validPackageName(string $package): bool
    {
        if ($package==='' || strlen($package)>214 || preg_match('/[\\x00-\\x20\\x7F]/',$package)) {
            return false;
        }
        $segment='[a-z0-9][a-z0-9._~-]*';
        return (bool)(preg_match('#^'.$segment.'$#D',$package) ||
            preg_match('#^@[a-z0-9][a-z0-9._~-]*/'.$segment.'$#D',$package));
    }

    private function validNpmVersion(string $version): bool
    {
        return strlen($version)<=160 && (bool)preg_match(
            '#^(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)(?:-[0-9A-Za-z.-]+)?(?:\\+[0-9A-Za-z.-]+)?$#D',
            $version
        );
    }

    private function validFilePath(string $file): bool
    {
        if ($file==='' || strlen($file)>1024 || str_starts_with($file,'/') ||
            str_contains($file,'\\') || preg_match('/[\\x00-\\x1F\\x7F]/',$file)) {
            return false;
        }
        foreach (explode('/',$file) as $segment) {
            if ($segment==='' || $segment==='.' || $segment==='..') { return false; }
        }
        return true;
    }

    private function etagMatches(string $header,string $etag): bool
    {
        foreach (explode(',',$header) as $candidate) {
            $candidate=trim($candidate);
            if ($candidate==='*' || preg_replace('/^W\\//','',$candidate)===$etag) { return true; }
        }
        return false;
    }

    private function header(array $headers,string $name): string
    {
        foreach ($headers as $key=>$value) {
            if (strtolower((string)$key)===strtolower($name) && is_string($value)) { return $value; }
        }
        return '';
    }

    private function optionsResponse(): array
    {
        return ['status'=>204,'headers'=>[
            'Access-Control-Allow-Origin'=>'*',
            'Access-Control-Allow-Methods'=>'GET, HEAD, OPTIONS',
            'Access-Control-Allow-Headers'=>'Range, If-None-Match',
            'Access-Control-Max-Age'=>'86400',
            'Cross-Origin-Resource-Policy'=>'cross-origin',
        ],'body'=>''];
    }

    private function response(int $status,array $body,array $headers=[]): array
    {
        return ['status'=>$status,'headers'=>$headers,'body'=>$body];
    }
}
