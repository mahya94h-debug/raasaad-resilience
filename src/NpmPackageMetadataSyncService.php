<?php

declare(strict_types=1);

namespace Raasaad\\Resilience;

use PDO;
use RuntimeException;
use Throwable;

final class NpmPackageMetadataSyncService
{
    public function __construct(private PDO $db, private NpmPackageMetadataConnector $connector)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    /** @return array{status:string,processed:int,fetched:int,failed:int,remaining:int} */
    public function syncBatch(int $limit = 10): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new RuntimeException('npm metadata batch must be between 1 and 100 packages.');
        }
        $provider = $this->db->prepare("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='npm'");
        $provider->execute();
        if ((int) $provider->fetchColumn() !== 1) {
            return ['status'=>'disabled','processed'=>0,'fetched'=>0,'failed'=>0,'remaining'=>0];
        }
        $query = $this->db->prepare(
            "SELECT package_name,last_change_seq FROM resilience_npm_change_queue
             WHERE status='pending' AND is_deleted=0 ORDER BY updated_at ASC, package_name ASC LIMIT :limit"
        );
        $query->bindValue(':limit', $limit, PDO::PARAM_INT);
        $query->execute();
        $packages = $query->fetchAll();
        $fetched = 0;
        $failed = 0;
        foreach ($packages as $package) {
            $name = (string) $package['package_name'];
            try {
                $metadata = $this->connector->getPackage($name);
                $now = gmdate('c');
                $this->db->beginTransaction();
                try {
                    $stillPending = $this->db->prepare(
                        "SELECT 1 FROM resilience_npm_change_queue
                         WHERE package_name=:name AND status='pending' AND is_deleted=0 AND last_change_seq=:seq"
                    );
                    $stillPending->execute(['name'=>$name,'seq'=>$package['last_change_seq']]);
                    if ($stillPending->fetchColumn()) {
                        $save = $this->db->prepare(
                            "INSERT INTO resilience_npm_package_metadata
                             (package_name,last_change_seq,modified_at,latest_version,version_count,payload_sha256,metadata_json,fetched_at,created_at,updated_at)
                             VALUES (:name,:seq,:modified,:latest,:count,:sha,:json,:fetched,:created,:updated)
                             ON CONFLICT(package_name) DO UPDATE SET
                               last_change_seq=excluded.last_change_seq,modified_at=excluded.modified_at,
                               latest_version=excluded.latest_version,version_count=excluded.version_count,
                               payload_sha256=excluded.payload_sha256,metadata_json=excluded.metadata_json,
                               fetched_at=excluded.fetched_at,updated_at=excluded.updated_at"
                        );
                        $save->execute([
                            'name'=>$name,'seq'=>$package['last_change_seq'],'modified'=>$metadata['modified'],
                            'latest'=>$metadata['latest_version'],'count'=>$metadata['version_count'],
                            'sha'=>$metadata['payload_sha256'],'json'=>$metadata['metadata_json'],
                            'fetched'=>$now,'created'=>$now,'updated'=>$now,
                        ]);
                        $mark = $this->db->prepare(
                            "UPDATE resilience_npm_change_queue SET status='metadata_fetched',metadata_error_code=NULL,updated_at=:updated
                             WHERE package_name=:name AND status='pending' AND last_change_seq=:seq"
                        );
                        $mark->execute(['updated'=>$now,'name'=>$name,'seq'=>$package['last_change_seq']]);
                        $fetched += $mark->rowCount();
                    }
                    $this->db->commit();
                } catch (Throwable $e) {
                    if ($this->db->inTransaction()) { $this->db->rollBack(); }
                    throw $e;
                }
            } catch (Throwable $e) {
                $failed++;
                $this->db->prepare(
                    "UPDATE resilience_npm_change_queue SET metadata_error_code='metadata_fetch_failed',updated_at=:updated
                     WHERE package_name=:name AND status='pending'"
                )->execute(['updated'=>gmdate('c'),'name'=>$name]);
            }
        }
        $remaining = (int) $this->db->query(
            "SELECT COUNT(*) FROM resilience_npm_change_queue WHERE status='pending' AND is_deleted=0"
        )->fetchColumn();
        return ['status'=>'ok','processed'=>count($packages),'fetched'=>$fetched,'failed'=>$failed,'remaining'=>$remaining];
    }
}
