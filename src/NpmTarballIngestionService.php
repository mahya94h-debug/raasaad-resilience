<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;
use Throwable;

final class NpmTarballIngestionService
{
    private const MAX_COMPRESSED_BYTES = 104857600;
    private const ALLOWED_CONTENT_TYPES = [
        'application/octet-stream',
        'application/gzip',
        'application/x-gzip',
    ];

    private PDO $db;
    private string $quarantineRoot;
    private $scanner;

    public function __construct(
        PDO $db,
        private SafeHttpStreamFetcher $fetcher,
        private NpmTarballValidator $validator,
        private ContentAddressedFilesystemStore $store,
        string $quarantineRoot,
        callable $scanner,
        private int $maxBytes = self::MAX_COMPRESSED_BYTES
    ) {
        if ($quarantineRoot === '' || str_contains($quarantineRoot, "\0") ||
            $maxBytes < 1024 || $maxBytes > self::MAX_COMPRESSED_BYTES) {
            throw new RuntimeException('Invalid npm quarantine root or byte limit.');
        }
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->scanner = $scanner;
        $this->quarantineRoot = rtrim($quarantineRoot, DIRECTORY_SEPARATOR);
        if (!is_dir($this->quarantineRoot) &&
            !mkdir($this->quarantineRoot, 0700, true) &&
            !is_dir($this->quarantineRoot)) {
            throw new RuntimeException('npm quarantine directory cannot be created.');
        }
        if (is_link($this->quarantineRoot) || !is_writable($this->quarantineRoot)) {
            throw new RuntimeException('npm quarantine directory is unsafe or not writable.');
        }
    }

    /** @return array{id:string,state:string,sha256:string,bytes:int,entries:int,expanded_bytes:int,created:bool} */
    public function ingest(string $artifactId): array
    {
        if (!preg_match('/^[0-9a-f-]{36}$/iD', $artifactId)) {
            throw new RuntimeException('Invalid npm artifact identifier.');
        }

        $lockPath = $this->quarantineRoot . DIRECTORY_SEPARATOR . $artifactId . '.lock';
        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open npm artifact ingestion lock.');
        }
        @chmod($lockPath, 0600);
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new RuntimeException('npm artifact is already being ingested.');
        }

        $temporary = null;
        try {
            $artifact = $this->loadEligibleArtifact($artifactId);
            if (!$artifact) {
                throw new RuntimeException('npm artifact is not rights-approved and eligible for ingestion.');
            }
            $temporary = tempnam($this->quarantineRoot, 'npm-tarball-');
            if ($temporary === false) {
                throw new RuntimeException('Cannot allocate npm quarantine file.');
            }
            @chmod($temporary, 0600);

            $response = $this->fetcher->fetchToFile(
                (string) $artifact['source_uri'],
                $temporary,
                $this->maxBytes
            );
            $contentType = '';
            foreach ($response['headers'] as $name => $value) {
                if (strtolower((string) $name) === 'content-type' && is_string($value)) {
                    $contentType = strtolower(trim(explode(';', $value, 2)[0]));
                    break;
                }
            }
            if (!in_array($contentType, self::ALLOWED_CONTENT_TYPES, true)) {
                $this->quarantine($artifact, 'npm_tarball_content_type_rejected',
                    'npm tarball response content type is not an allowed gzip/octet-stream type.');
                throw new RuntimeException('npm tarball content type is not permitted.');
            }
            if ($response['bytes'] < 18 || $response['bytes'] > $this->maxBytes ||
                !is_file($temporary) || is_link($temporary) || filesize($temporary) !== $response['bytes']) {
                $this->quarantine($artifact, 'npm_tarball_size_rejected',
                    'npm tarball byte count is outside the configured bounds or inconsistent.');
                throw new RuntimeException('npm tarball size or streamed byte count is invalid.');
            }

            $this->verifySri($artifact, $temporary);
            try {
                $validation = $this->validator->validate($temporary, (string) $artifact['package_name'], (string) $artifact['version']);
            } catch (Throwable $e) {
                $this->quarantine($artifact, 'npm_tarball_archive_rejected',
                    'npm tarball failed bounded gzip/tar structural validation.');
                throw $e;
            }

            try {
                $scan = ($this->scanner)($temporary);
            } catch (Throwable $e) {
                // Scanner unavailability is retryable, but never treated as clean.
                throw new RuntimeException('npm tarball malware scan could not be completed.', 0, $e);
            }
            if (!is_array($scan) || ($scan['status'] ?? null) !== 'clean' ||
                !is_string($scan['engine'] ?? null) || $scan['engine'] === '' ||
                !is_string($scan['version'] ?? null) || $scan['version'] === '') {
                if (is_array($scan) && ($scan['status'] ?? null) === 'infected') {
                    $this->quarantine($artifact, 'npm_tarball_malware_detected',
                        'Antivirus scanner reported infected npm tarball content.');
                }
                throw new RuntimeException('npm tarball did not pass the fail-closed malware scan.');
            }

            $stream = fopen($temporary, 'rb');
            if ($stream === false) {
                throw new RuntimeException('Cannot reopen npm quarantine file.');
            }
            try {
                $stored = $this->store->putStream($stream, $this->maxBytes);
            } finally {
                fclose($stream);
            }
            if ($stored['bytes'] !== $response['bytes'] || !$this->store->verify($stored['sha256'])) {
                throw new RuntimeException('Stored npm tarball failed digest or size verification.');
            }

            $now = gmdate('c');
            $this->db->beginTransaction();
            try {
                // Re-read rights and provider state in the publication transaction.
                $fresh = $this->loadEligibleArtifact($artifactId);
                if (!$fresh) {
                    throw new RuntimeException('npm rights or provider eligibility changed during ingestion.');
                }
                foreach (['source_uri','package_name','version','license_id','license_evidence_uri',
                    'sri_sha256','sri_sha384','sri_sha512','policy_revision'] as $field) {
                    if (!hash_equals((string) ($artifact[$field] ?? ''), (string) ($fresh[$field] ?? ''))) {
                        throw new RuntimeException('npm rights evidence, provider policy or immutable package metadata changed during ingestion.');
                    }
                }
                $update = $this->db->prepare(
                    "UPDATE resilience_cdn_artifacts
                     SET state='available_verified',sha256=:sha,object_key=:object,byte_size=:bytes,
                         media_type='application/gzip',sri_sha256=:computed256,sri_sha384=:computed384,
                         sri_sha512=:computed512,retrieved_at=:retrieved,verified_at=:verified,updated_at=:updated
                     WHERE id=:id AND provider_id='npm' AND state='eligible_pending_ingestion'
                       AND redistribution_status='approved' AND license_evidence_uri IS NOT NULL
                       AND source_uri=:source AND package_name=:package AND version=:version
                       AND license_id=:license AND license_evidence_uri=:evidence
                       AND COALESCE(sri_sha256,'')=:expected256
                       AND COALESCE(sri_sha384,'')=:expected384
                       AND COALESCE(sri_sha512,'')=:expected512
                       AND EXISTS (
                         SELECT 1 FROM resilience_cdn_providers p
                         WHERE p.provider_id='npm' AND p.enabled=1 AND p.policy_revision=:policy_revision
                       )"
                );
                $update->execute([
                    'sha'=>$stored['sha256'],'object'=>$stored['sha256'],'bytes'=>$stored['bytes'],
                    'computed256'=>$this->sri('sha256', $temporary),
                    'computed384'=>$this->sri('sha384', $temporary),
                    'computed512'=>$this->sri('sha512', $temporary),
                    'retrieved'=>$now,'verified'=>$now,'updated'=>$now,'id'=>$artifactId,
                    'source'=>$artifact['source_uri'],'package'=>$artifact['package_name'],
                    'version'=>$artifact['version'],'license'=>$artifact['license_id'],
                    'evidence'=>$artifact['license_evidence_uri'],
                    'expected256'=>$artifact['sri_sha256'] ?? '',
                    'expected384'=>$artifact['sri_sha384'] ?? '',
                    'expected512'=>$artifact['sri_sha512'] ?? '',
                    'policy_revision'=>$artifact['policy_revision'],
                ]);
                if ($update->rowCount() !== 1) {
                    throw new RuntimeException('npm rights or artifact state changed before publication.');
                }
                $this->audit($artifact, 'npm_tarball_ingested',
                    'Rights-approved npm tarball passed SRI, archive and malware checks and was stored privately.',
                    [
                        'sha256'=>$stored['sha256'],'bytes'=>$stored['bytes'],
                        'entries'=>$validation['entries'],'expanded_bytes'=>$validation['expanded_bytes'],
                        'scanner_engine'=>$scan['engine'],'scanner_version'=>$scan['version'],
                        'upstream_url'=>$response['final_url'],'redirects'=>$response['redirects'],
                    ], $now);
                $this->db->commit();
            } catch (Throwable $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                throw $e;
            }

            return [
                'id'=>$artifactId,'state'=>'available_verified','sha256'=>$stored['sha256'],
                'bytes'=>$stored['bytes'],'entries'=>$validation['entries'],
                'expanded_bytes'=>$validation['expanded_bytes'],'created'=>$stored['created'],
            ];
        } finally {
            if (is_string($temporary) && is_file($temporary) && !is_link($temporary)) {
                @unlink($temporary);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function loadEligibleArtifact(string $artifactId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT a.id,a.provider_id,a.package_name,a.version,a.source_uri,a.redistribution_status,
                    a.state,a.license_id,a.license_evidence_uri,a.sri_sha256,a.sri_sha384,a.sri_sha512,p.policy_revision
             FROM resilience_cdn_artifacts a
             JOIN resilience_cdn_providers p ON p.provider_id=a.provider_id
             WHERE a.id=:id AND a.provider_id='npm' AND a.state='eligible_pending_ingestion'
               AND a.redistribution_status='approved' AND a.license_evidence_uri IS NOT NULL
               AND a.license_id IS NOT NULL AND p.enabled=1"
        );
        $stmt->execute(['id'=>$artifactId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    private function verifySri(array $artifact, string $path): void
    {
        $provided = 0;
        foreach (['sha256','sha384','sha512'] as $algorithm) {
            $expected = $artifact['sri_' . $algorithm] ?? null;
            if ($expected === null || $expected === '') {
                continue;
            }
            $provided++;
            if (!preg_match('/^' . $algorithm . '-([A-Za-z0-9+\\/]+={0,2})$/D', (string) $expected, $match)) {
                $this->quarantine($artifact, 'npm_tarball_sri_invalid', 'Stored upstream SRI metadata is malformed.');
                throw new RuntimeException('Stored npm upstream SRI metadata is malformed.');
            }
            $raw = base64_decode($match[1], true);
            $expectedLength = ['sha256'=>32,'sha384'=>48,'sha512'=>64][$algorithm];
            if ($raw === false || strlen($raw) !== $expectedLength ||
                !hash_equals((string) $expected, $this->sri($algorithm, $path))) {
                $this->quarantine($artifact, 'npm_tarball_sri_mismatch',
                    'Downloaded npm tarball bytes do not match the stored upstream SRI metadata.');
                throw new RuntimeException('npm tarball failed upstream SRI verification.');
            }
        }
        if ($provided === 0) {
            $this->quarantine($artifact, 'npm_tarball_sri_missing', 'No strong upstream SRI digest was stored.');
            throw new RuntimeException('npm tarball requires at least one SHA-256/384/512 SRI digest.');
        }
    }

    private function sri(string $algorithm, string $path): string
    {
        $digest = hash_file($algorithm, $path, true);
        if (!is_string($digest)) {
            throw new RuntimeException('Cannot compute npm tarball integrity digest.');
        }
        return $algorithm . '-' . base64_encode($digest);
    }

    private function quarantine(array $artifact, string $action, string $reason): void
    {
        $now = gmdate('c');
        $this->db->beginTransaction();
        try {
            $update = $this->db->prepare(
                "UPDATE resilience_cdn_artifacts SET state='quarantined',updated_at=:updated
                 WHERE id=:id AND provider_id='npm' AND state='eligible_pending_ingestion'
                   AND redistribution_status='approved'"
            );
            $update->execute(['updated'=>$now,'id'=>$artifact['id']]);
            if ($update->rowCount() === 1) {
                $this->audit($artifact, $action, $reason, [], $now);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private function audit(array $artifact, string $action, string $reason, array $metadata, string $now): void
    {
        $policy = $this->db->prepare("SELECT policy_revision FROM resilience_cdn_providers WHERE provider_id='npm'");
        $policy->execute();
        $revision = (string) ($policy->fetchColumn() ?: 'unversioned');
        $stmt = $this->db->prepare(
            'INSERT INTO resilience_cdn_audit_events
             (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
             VALUES (:artifact,\'npm\',:action,\'npm-ingestion-worker\',:reason,:policy,:metadata,:created)'
        );
        $stmt->execute([
            'artifact'=>$artifact['id'],'action'=>$action,'reason'=>$reason,'policy'=>$revision,
            'metadata'=>json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'created'=>$now,
        ]);
    }
}
