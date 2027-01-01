<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;
use Throwable;

final class CdnjsCatalogSyncService
{
    private const MAX_VERSIONS_PER_RUN = 10;
    private const MAX_FILES_PER_RUN = 5000;

    public function __construct(
        private PDO $db,
        private CdnjsCatalogConnector $connector,
        private CdnProviderRegistry $providers = new CdnProviderRegistry()
    ) {
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    /** @return array{library:string,versions_processed:int,artifacts_created:int,artifacts_seen:int} */
    public function syncLibrary(string $library, int $maxVersions = 3): array
    {
        if ($maxVersions < 1 || $maxVersions > self::MAX_VERSIONS_PER_RUN) {
            throw new RuntimeException('CDN sync version batch is outside the permitted bounds.');
        }
        $provider = $this->db->prepare('SELECT enabled, policy_revision FROM resilience_cdn_providers WHERE provider_id = :id');
        $provider->execute(['id'=>'cdnjs']);
        $providerRow = $provider->fetch();
        if (!$providerRow || (int) $providerRow['enabled'] !== 1) {
            throw new RuntimeException('cdnjs provider is disabled pending explicit operator policy approval.');
        }

        $libraryData = $this->connector->getLibrary($library);
        $versions = array_slice($libraryData['versions'], 0, $maxVersions);
        $created = 0;
        $seen = 0;
        $processed = 0;
        $now = gmdate('c');
        $insert = $this->db->prepare(
            'INSERT INTO resilience_cdn_artifacts
                (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
                 license_evidence_uri,attribution_text,redistribution_status,state,media_type,byte_size,
                 sha256,sri_sha256,sri_sha384,sri_sha512,object_key,retrieved_at,verified_at,
                 last_seen_upstream_at,created_at,updated_at)
             VALUES
                (:id,:provider,:namespace,:package,:version,:path,:immutable,:source,:license,
                 NULL,NULL,\'pending\',\'discovered\',NULL,NULL,NULL,:sri256,:sri384,:sri512,NULL,NULL,NULL,
                 :seen,:created,:updated)
             ON CONFLICT(provider_id,namespace,package_name,version,path) DO NOTHING'
        );
        $touch = $this->db->prepare(
            'UPDATE resilience_cdn_artifacts
             SET last_seen_upstream_at = :seen, updated_at = :updated
             WHERE provider_id = :provider AND namespace = :namespace AND package_name = :package
               AND version = :version AND path = :path'
        );
        $audit = $this->db->prepare(
            'INSERT INTO resilience_cdn_audit_events
                (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
             VALUES (NULL,\'cdnjs\',\'catalog_version_synced\',\'provider-sync:cdnjs\',:reason,:policy,:metadata,:created)'
        );

        foreach ($versions as $version) {
            $manifest = $this->connector->getVersionFiles($library, $version);
            if (count($manifest['files']) > self::MAX_FILES_PER_RUN - $seen) {
                throw new RuntimeException('CDN sync file batch exceeds the configured bound.');
            }
            $this->db->beginTransaction();
            try {
                foreach ($manifest['files'] as $file) {
                    $segments = array_merge(['ajax','libs',$library,$version], explode('/', $file['path']));
                    $encodedPath = implode('/', array_map('rawurlencode', $segments));
                    $sourceUri = 'https://cdnjs.cloudflare.com/' . $encodedPath;
                    if (!$this->providers->allowsSourceUri('cdnjs', $sourceUri)) {
                        throw new RuntimeException('Generated cdnjs source URI failed provider allowlist validation.');
                    }
                    $sri256 = null;
                    $sri384 = null;
                    $sri512 = null;
                    if (is_string($file['sri'])) {
                        if (str_starts_with($file['sri'], 'sha256-')) { $sri256 = $file['sri']; }
                        if (str_starts_with($file['sri'], 'sha384-')) { $sri384 = $file['sri']; }
                        if (str_starts_with($file['sri'], 'sha512-')) { $sri512 = $file['sri']; }
                    }
                    $license = is_string($manifest['license']) ? substr($manifest['license'], 0, 120) : null;
                    $params = [
                        'id'=>self::uuid(),'provider'=>'cdnjs','namespace'=>'','package'=>$library,
                        'version'=>$version,'path'=>$file['path'],'immutable'=>$version,'source'=>$sourceUri,
                        'license'=>$license,'redistribution'=>'pending','state'=>'discovered','sri256'=>$sri256,'sri384'=>$sri384,'sri512'=>$sri512,
                        'seen'=>$now,'created'=>$now,'updated'=>$now,
                    ];
                    $insert->execute($params);
                    $created += $insert->rowCount();
                    $touch->execute([
                        'seen'=>$now,'updated'=>$now,'provider'=>'cdnjs','namespace'=>'',
                        'package'=>$library,'version'=>$version,'path'=>$file['path'],
                    ]);
                    $seen++;
                }
                $audit->execute([
                    'provider'=>'cdnjs','action'=>'catalog_version_synced','actor'=>'provider-sync:cdnjs',
                    'reason'=>'Read-only official cdnjs catalog metadata synchronized; rights remain pending review.',
                    'policy'=>(string) $providerRow['policy_revision'],
                    'metadata'=>json_encode([
                        'library'=>$library,'version'=>$version,'file_count'=>count($manifest['files']),
                    ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
                    'created'=>$now,
                ]);
                $this->db->commit();
                $processed++;
            } catch (Throwable $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                throw $e;
            }
        }

        return [
            'library'=>$library,
            'versions_processed'=>$processed,
            'artifacts_created'=>$created,
            'artifacts_seen'=>$seen,
        ];
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
    }
}
