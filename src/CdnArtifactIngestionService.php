<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;
use Throwable;

final class CdnArtifactIngestionService
{
    private const DEFAULT_MAX_BYTES = 10485760;
    private const MIME_BY_EXTENSION = [
        'js'=>'application/javascript','mjs'=>'application/javascript','cjs'=>'application/javascript',
        'css'=>'text/css','woff'=>'font/woff','woff2'=>'font/woff2','ttf'=>'font/ttf','otf'=>'font/otf',
        'eot'=>'application/vnd.ms-fontobject','png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg',
        'gif'=>'image/gif','webp'=>'image/webp','avif'=>'image/avif','wasm'=>'application/wasm',
        'map'=>'application/json','json'=>'application/json',
    ];

    private PDO $db;
    private SafeHttpFetcher $fetcher;
    private ContentAddressedFilesystemStore $store;
    private string $quarantineRoot;
    private $scanner;
    private int $maxBytes;
    private CdnProviderRegistry $providers;

    public function __construct(
        PDO $db,
        SafeHttpFetcher $fetcher,
        ContentAddressedFilesystemStore $store,
        string $quarantineRoot,
        callable $scanner,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
        ?CdnProviderRegistry $providers = null
    ) {
        if ($quarantineRoot === '' || str_contains($quarantineRoot,"\0") ||
            $maxBytes < 1024 || $maxBytes > self::DEFAULT_MAX_BYTES) {
            throw new RuntimeException('Invalid CDN quarantine or byte-limit configuration.');
        }
        $this->db=$db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
        $this->fetcher=$fetcher;
        $this->store=$store;
        $this->quarantineRoot=rtrim($quarantineRoot,DIRECTORY_SEPARATOR);
        $this->scanner=$scanner;
        $this->maxBytes=$maxBytes;
        $this->providers=$providers ?? new CdnProviderRegistry();
        if (!is_dir($this->quarantineRoot) && !mkdir($this->quarantineRoot,0700,true) && !is_dir($this->quarantineRoot)) {
            throw new RuntimeException('CDN quarantine directory cannot be created.');
        }
        if (is_link($this->quarantineRoot) || !is_writable($this->quarantineRoot)) {
            throw new RuntimeException('CDN quarantine directory is unsafe or not writable.');
        }
    }

    /** @return array{id:string,state:string,sha256:string,bytes:int,media_type:string,created:bool} */
    public function ingest(string $artifactId): array
    {
        if (!preg_match('/^[0-9a-f-]{36}$/iD',$artifactId)) {
            throw new RuntimeException('Invalid CDN artifact identifier.');
        }
        $stmt=$this->db->prepare(
            "SELECT id,provider_id,package_name,version,path,source_uri,redistribution_status,state,
                    sri_sha256,sri_sha384,sri_sha512
             FROM resilience_cdn_artifacts
             WHERE id=:id AND state='eligible_pending_ingestion' AND redistribution_status='approved'
               AND license_evidence_uri IS NOT NULL
               AND EXISTS (SELECT 1 FROM resilience_cdn_providers p WHERE p.provider_id=resilience_cdn_artifacts.provider_id AND p.enabled=1)"
        );
        $stmt->execute(['id'=>$artifactId]);
        $artifact=$stmt->fetch();
        if (!$artifact) {
            throw new RuntimeException('CDN artifact is not eligible for ingestion; rights approval is mandatory.');
        }
        if (!$this->providers->allowsSourceUri((string)$artifact['provider_id'],(string)$artifact['source_uri'])) {
            throw new RuntimeException('CDN source URI is not allowed by the provider registry.');
        }
        $parts=parse_url((string)$artifact['source_uri']);
        if (!is_array($parts)) {
            throw new RuntimeException('CDN source URI is malformed.');
        }
        $path=(string)($parts['path']??'/');
        if (isset($parts['query'])) { $path.='?'.$parts['query']; }
        $response=$this->fetcher->fetch(strtolower((string)$parts['host']),$path,$this->maxBytes,(string)$artifact['provider_id']==='npm');
        if ($response['status']!==200) {
            throw new RuntimeException('CDN upstream returned a non-success status.');
        }
        $body=$response['body'];
        $bytes=strlen($body);
        if ($bytes<1 || $bytes>$this->maxBytes) {
            throw new RuntimeException('CDN artifact size is outside configured bounds.');
        }
        $extension=strtolower(pathinfo((string)$artifact['path'],PATHINFO_EXTENSION));
        if (!isset(self::MIME_BY_EXTENSION[$extension])) {
            $this->quarantineDecision($artifact,'unsupported_file_type','File extension is not permitted for public static delivery.');
            throw new RuntimeException('CDN artifact file type is not permitted.');
        }
        $mediaType=self::MIME_BY_EXTENSION[$extension];
        $headerType=$this->contentType($response['headers']);
        if (!$this->contentTypeAllowed($extension,$headerType)) {
            $this->quarantineDecision($artifact,'content_type_mismatch','Upstream content type did not match the permitted static file class.');
            throw new RuntimeException('CDN artifact content type is not permitted.');
        }

        $sri256='sha256-'.base64_encode(hash('sha256',$body,true));
        $sri384='sha384-'.base64_encode(hash('sha384',$body,true));
        $sri512='sha512-'.base64_encode(hash('sha512',$body,true));
        foreach (['sha256'=>$sri256,'sha384'=>$sri384,'sha512'=>$sri512] as $algorithm=>$computed) {
            $expected=$artifact['sri_'.$algorithm]??null;
            if (is_string($expected) && $expected!=='' && !hash_equals($expected,$computed)) {
                $this->quarantineDecision($artifact,'sri_mismatch','Downloaded bytes did not match the upstream Subresource Integrity digest.');
                throw new RuntimeException('CDN artifact failed SRI verification.');
            }
        }

        $temporary=tempnam($this->quarantineRoot,'cdn-quarantine-');
        if ($temporary===false) {
            throw new RuntimeException('Cannot allocate CDN quarantine file.');
        }
        @chmod($temporary,0600);
        try {
            $written=file_put_contents($temporary,$body,LOCK_EX);
            if ($written===false || $written!==$bytes || is_link($temporary)) {
                throw new RuntimeException('CDN quarantine write failed.');
            }
            $scan=($this->scanner)($temporary);
            if (!is_array($scan) || ($scan['status']??null)!=='clean' ||
                !is_string($scan['engine']??null) || $scan['engine']==='' ||
                !is_string($scan['version']??null) || $scan['version']==='') {
                if (is_array($scan) && ($scan['status']??null)==='infected') {
                    $this->quarantineDecision($artifact,'malware_detected','Antivirus scanner reported infected content.');
                }
                throw new RuntimeException('CDN artifact did not pass the fail-closed malware scan.');
            }
            $stream=fopen($temporary,'rb');
            if ($stream===false) {
                throw new RuntimeException('Cannot reopen CDN quarantine file.');
            }
            try {
                $stored=$this->store->putStream($stream,$this->maxBytes);
            } finally {
                fclose($stream);
            }
            if ($stored['bytes']!==$bytes) {
                throw new RuntimeException('Stored CDN artifact byte count changed.');
            }
            $now=gmdate('c');
            $this->db->beginTransaction();
            try {
                $update=$this->db->prepare(
                    "UPDATE resilience_cdn_artifacts
                     SET state='available_verified',sha256=:sha,object_key=:object,byte_size=:bytes,
                         media_type=:mime,sri_sha256=:sri256,sri_sha384=:sri384,sri_sha512=:sri512,
                         retrieved_at=:retrieved,verified_at=:verified,updated_at=:updated
                     WHERE id=:id AND state='eligible_pending_ingestion' AND redistribution_status='approved'"
                );
                $update->execute([
                    'sha'=>$stored['sha256'],'object'=>$stored['sha256'],'bytes'=>$bytes,'mime'=>$mediaType,
                    'sri256'=>$sri256,'sri384'=>$sri384,'sri512'=>$sri512,
                    'retrieved'=>$now,'verified'=>$now,'updated'=>$now,'id'=>$artifactId,
                ]);
                if ($update->rowCount()!==1) {
                    throw new RuntimeException('CDN artifact rights or state changed during ingestion.');
                }
                $this->audit($artifact,'artifact_ingested','Verified local object published to private content-addressed storage.',[
                    'sha256'=>$stored['sha256'],'bytes'=>$bytes,'media_type'=>$mediaType,
                    'scanner_engine'=>$scan['engine'],'scanner_version'=>$scan['version'],
                ],$now);
                $this->db->commit();
            } catch (Throwable $e) {
                if ($this->db->inTransaction()) { $this->db->rollBack(); }
                throw $e;
            }
            return ['id'=>$artifactId,'state'=>'available_verified','sha256'=>$stored['sha256'],'bytes'=>$bytes,'media_type'=>$mediaType,'created'=>$stored['created']];
        } finally {
            @unlink($temporary);
        }
    }

    private function contentType(array $headers): string
    {
        foreach ($headers as $name=>$value) {
            if (strtolower((string)$name)==='content-type' && is_string($value)) {
                return strtolower(trim(explode(';',$value,2)[0]));
            }
        }
        return '';
    }

    private function contentTypeAllowed(string $extension,string $actual): bool
    {
        if ($actual==='application/octet-stream') { return in_array($extension,['woff','woff2','ttf','otf','eot','wasm','png','jpg','jpeg','gif','webp','avif'],true); }
        $expected=self::MIME_BY_EXTENSION[$extension];
        if ($actual===$expected) { return true; }
        return match ($extension) {
            'js','mjs','cjs' => in_array($actual,['text/javascript','application/x-javascript'],true),
            'css' => false,
            'woff' => $actual==='application/font-woff',
            'map','json' => $actual==='text/plain',
            default => false,
        };
    }

    private function quarantineDecision(array $artifact,string $action,string $reason): void
    {
        $now=gmdate('c');
        $this->db->beginTransaction();
        try {
            $update=$this->db->prepare(
                "UPDATE resilience_cdn_artifacts SET state='quarantined',updated_at=:updated
                 WHERE id=:id AND state='eligible_pending_ingestion' AND redistribution_status='approved'"
            );
            $update->execute(['updated'=>$now,'id'=>$artifact['id']]);
            if ($update->rowCount()===1) {
                $this->audit($artifact,$action,$reason,[],$now);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            throw $e;
        }
    }

    private function audit(array $artifact,string $action,string $reason,array $metadata,string $now): void
    {
        $policy=$this->db->prepare('SELECT policy_revision FROM resilience_cdn_providers WHERE provider_id=:id');
        $policy->execute(['id'=>$artifact['provider_id']]);
        $stmt=$this->db->prepare(
            'INSERT INTO resilience_cdn_audit_events
             (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
             VALUES (:artifact,:provider,:action,:actor,:reason,:policy,:metadata,:created)'
        );
        $stmt->execute([
            'artifact'=>$artifact['id'],'provider'=>$artifact['provider_id'],'action'=>$action,
            'actor'=>'ingestion-worker:cdn','reason'=>$reason,
            'policy'=>(string)($policy->fetchColumn()?:'unversioned'),
            'metadata'=>json_encode($metadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
            'created'=>$now,
        ]);
    }
}
