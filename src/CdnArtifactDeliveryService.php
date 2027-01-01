<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;

final class CdnArtifactDeliveryService
{
    private const CDN_HOST = 'cdn.raasaad.ir';
    private const SAFE_MIME_TYPES = [
        'application/javascript','text/javascript','text/css','font/woff','font/woff2','font/ttf',
        'font/otf','application/vnd.ms-fontobject','image/png','image/jpeg','image/gif',
        'image/webp','image/avif','application/wasm','application/json',
    ];

    public function __construct(private PDO $db,private ContentAddressedFilesystemStore $store) {}

    public function serve(string $library,string $version,string $file,string $method,array $headers,string $providerId='cdnjs'): array
    {
        $host=$this->header($headers,'host');
        $host=strtolower(trim(explode(':',$host,2)[0]));
        if ($host!==self::CDN_HOST) { return $this->json(421,['error'=>'cdn_host_required']); }
        if ($method==='OPTIONS') {
            return ['status'=>204,'headers'=>$this->corsHeaders(),'body'=>''];
        }
        if (!in_array($method,['GET','HEAD'],true)) {
            return $this->json(405,['error'=>'method_not_allowed'],['Allow'=>'GET, HEAD, OPTIONS']);
        }
        if (preg_match('/%(?:2f|5c|00)/i',$file)) { return $this->json(404,['error'=>'not_found']); }
        $library=rawurldecode($library);
        $version=rawurldecode($version);
        $file=rawurldecode($file);
        if (!in_array($providerId,['cdnjs','google-fonts'],true) ||
            !($providerId==='google-fonts'
                ? (bool)preg_match('/^[\\p{L}\\p{N}][\\p{L}\\p{N} ._-]{0,159}$/uD',$library)
                : (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,199}$/D',$library)) ||
            !($providerId==='google-fonts'
                ? (bool)preg_match('/^v[0-9]{1,12}$/D',$version)
                : (bool)preg_match('/^[0-9][A-Za-z0-9.+_-]{0,159}$/D',$version)) ||
            $file==='' || strlen($file)>1024 || str_starts_with($file,'/') ||
            str_contains($file,'\\') || !App::validRelativePath('/'.$file)) {
            return $this->json(404,['error'=>'not_found']);
        }
        $stmt=$this->db->prepare(
            "SELECT a.id,a.provider_id,a.sha256,a.object_key,a.byte_size,a.media_type,a.verified_at
             FROM resilience_cdn_artifacts a
             JOIN resilience_cdn_providers p ON p.provider_id=a.provider_id AND p.enabled=1
             WHERE a.provider_id=:provider AND a.package_name=:library AND a.version=:version AND a.path=:path
               AND a.state='available_verified' AND a.redistribution_status='approved'
             LIMIT 1"
        );
        $stmt->execute(['provider'=>$providerId,'library'=>$library,'version'=>$version,'path'=>$file]);
        $artifact=$stmt->fetch(PDO::FETCH_ASSOC);
        if (!$artifact) { return $this->json(404,['error'=>'not_found']); }
        $digest=(string)$artifact['sha256'];
        $bytes=(int)$artifact['byte_size'];
        $mime=(string)$artifact['media_type'];
        if (!preg_match('/^[a-f0-9]{64}$/D',$digest) || !hash_equals($digest,(string)$artifact['object_key']) ||
            $bytes<1 || $bytes>10485760 || !in_array($mime,self::SAFE_MIME_TYPES,true)) {
            return $this->json(404,['error'=>'not_found']);
        }
        if (!$this->store->isPresent($digest,$bytes)) {
            $this->quarantineMissingObject($artifact);
            return $this->json(503,['error'=>'artifact_temporarily_unavailable']);
        }
        $etag='"'.$digest.'"';
        $ifNoneMatch=$this->header($headers,'if-none-match');
        $responseHeaders=$this->corsHeaders()+[
            'Content-Type'=>$mime,
            'Content-Length'=>(string)$bytes,
            'ETag'=>$etag,
            'Cache-Control'=>'public, max-age=3600',
            'Accept-Ranges'=>'bytes',
            'Content-Disposition'=>'inline',
            'X-Content-Type-Options'=>'nosniff',
            'Referrer-Policy'=>'no-referrer',
            'Timing-Allow-Origin'=>'*',
        ];
        $verified=strtotime((string)$artifact['verified_at']);
        if ($verified!==false) { $responseHeaders['Last-Modified']=gmdate('D, d M Y H:i:s',$verified).' GMT'; }
        $etagMatch=false;
        foreach (explode(',',$ifNoneMatch) as $candidate) {
            $candidate=trim($candidate);
            if ($candidate==='*' || preg_replace('/^W\\//','',$candidate)===$etag) { $etagMatch=true; break; }
        }
        if ($etagMatch) {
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

    private function quarantineMissingObject(array $artifact): void
    {
        $now=gmdate('c');
        $this->db->beginTransaction();
        try {
            $update=$this->db->prepare(
                "UPDATE resilience_cdn_artifacts SET state='quarantined',updated_at=:updated
                 WHERE id=:id AND state='available_verified' AND redistribution_status='approved'"
            );
            $update->execute(['updated'=>$now,'id'=>$artifact['id']]);
            if ($update->rowCount()===1) {
                $audit=$this->db->prepare(
                    "INSERT INTO resilience_cdn_audit_events
                     (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
                     VALUES (:artifact,:provider,'object_missing','delivery-edge','Verified object missing or size mismatch.','delivery-v1','{}',:created)"
                );
                $audit->execute(['artifact'=>$artifact['id'],'provider'=>$artifact['provider_id'],'created'=>$now]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            throw $e;
        }
    }

    private function header(array $headers,string $name): string
    {
        foreach ($headers as $key=>$value) {
            if (strtolower((string)$key)===strtolower($name) && is_string($value)) { return $value; }
        }
        return '';
    }

    private function corsHeaders(): array
    {
        return [
            'Access-Control-Allow-Origin'=>'*',
            'Access-Control-Allow-Methods'=>'GET, HEAD, OPTIONS',
            'Access-Control-Allow-Headers'=>'If-None-Match, Range',
            'Cross-Origin-Resource-Policy'=>'cross-origin',
        ];
    }

    private function json(int $status,array $body,array $headers=[]): array
    {
        return ['status'=>$status,'body'=>$body,'headers'=>$headers];
    }
}
