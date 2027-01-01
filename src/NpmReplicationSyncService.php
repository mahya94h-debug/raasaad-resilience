<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;
use Throwable;

final class NpmReplicationSyncService
{
    public function __construct(private PDO $db, private NpmReplicationConnector $connector)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    /** @return array{status:string,processed:int,queued:int,deleted:int,last_seq:string,pending:?int} */
    public function syncBatch(int $limit = 1000): array
    {
        if ($limit < 1 || $limit > 10000) {
            throw new RuntimeException('npm replication batch must be between 1 and 10000 changes.');
        }
        $provider = $this->db->prepare('SELECT enabled FROM resilience_cdn_providers WHERE provider_id = :id');
        $provider->execute(['id'=>'npm']);
        $providerRow = $provider->fetch();
        if (!$providerRow || (int) $providerRow['enabled'] !== 1) {
            return ['status'=>'disabled','processed'=>0,'queued'=>0,'deleted'=>0,'last_seq'=>'0','pending'=>null];
        }

        $this->db->prepare(
            "INSERT INTO resilience_cdn_provider_sync_state (provider_id,cursor,updated_at)
             VALUES ('npm',NULL,:updated)
             ON CONFLICT(provider_id) DO NOTHING"
        )->execute(['updated'=>gmdate('c')]);

        $state = $this->db->prepare(
            "SELECT cursor FROM resilience_cdn_provider_sync_state WHERE provider_id = 'npm'"
        );
        $state->execute();
        $cursor = $state->fetchColumn();
        $since = '0';
        if (is_string($cursor) && $cursor !== '') {
            try {
                $decoded = json_decode($cursor, true, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new RuntimeException('npm replication checkpoint is corrupt; operator recovery is required.');
            }
            if (!is_array($decoded) || !isset($decoded['since']) || !is_string($decoded['since']) ||
                $decoded['since'] === '' || strlen($decoded['since']) > 200 ||
                preg_match('/[\\x00-\\x20\\x7F]/', $decoded['since'])) {
                throw new RuntimeException('npm replication checkpoint has an invalid shape.');
            }
            $since = $decoded['since'];
        }

        try {
            $feed = $this->connector->getChanges($since, $limit);
        } catch (Throwable $e) {
            $this->db->prepare(
                "UPDATE resilience_cdn_provider_sync_state
                 SET last_error_code = 'replication_feed_failed', updated_at = :updated
                 WHERE provider_id = 'npm'"
            )->execute(['updated'=>gmdate('c')]);
            throw $e;
        }
        $now = gmdate('c');
        $queued = 0;
        $deleted = 0;
        $find = $this->db->prepare(
            'SELECT last_change_seq FROM resilience_npm_change_queue WHERE package_name = :name'
        );
        $insert = $this->db->prepare(
            "INSERT INTO resilience_npm_change_queue
                (package_name,last_change_seq,is_deleted,status,last_seen_at,created_at,updated_at)
             VALUES (:name,:seq,:deleted,:status,:seen,:created,:updated)"
        );
        $update = $this->db->prepare(
            "UPDATE resilience_npm_change_queue
             SET last_change_seq = :seq, is_deleted = :deleted, status = :status,
                 last_seen_at = :seen, updated_at = :updated
             WHERE package_name = :name"
        );

        $this->db->beginTransaction();
        try {
            foreach ($feed['changes'] as $change) {
                $find->execute(['name'=>$change['id']]);
                $existingSequence = $find->fetchColumn();
                if (is_string($existingSequence) &&
                    self::compareSequence($change['seq'], $existingSequence) <= 0) {
                    continue;
                }
                $isDeleted = $change['deleted'];
                $params = [
                    'name'=>$change['id'],
                    'seq'=>$change['seq'],
                    'deleted'=>$isDeleted ? 1 : 0,
                    'status'=>$isDeleted ? 'withdrawn' : 'pending',
                    'seen'=>$now,
                    'created'=>$now,
                    'updated'=>$now,
                ];
                if ($existingSequence === false) {
                    $insert->execute($params);
                } else {
                    $updateParams = $params;
                    unset($updateParams['created']);
                    $update->execute($updateParams);
                }
                $queued += $isDeleted ? 0 : 1;
                $deleted += $isDeleted ? 1 : 0;
            }

            $newCursor = json_encode(['since'=>$feed['last_seq']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $this->db->prepare(
                "UPDATE resilience_cdn_provider_sync_state
                 SET cursor = :cursor, last_success_at = :success, last_error_code = NULL, updated_at = :updated
                 WHERE provider_id = 'npm'"
            )->execute(['cursor'=>$newCursor,'success'=>$now,'updated'=>$now]);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return [
            'status'=>'ok',
            'processed'=>count($feed['changes']),
            'queued'=>$queued,
            'deleted'=>$deleted,
            'last_seq'=>$feed['last_seq'],
            'pending'=>$feed['pending'],
        ];
    }

    private static function compareSequence(string $left, string $right): int
    {
        $left = ltrim($left, '0');
        $right = ltrim($right, '0');
        $left = $left === '' ? '0' : $left;
        $right = $right === '' ? '0' : $right;
        if (strlen($left) !== strlen($right)) {
            return strlen($left) <=> strlen($right);
        }
        return strcmp($left, $right);
    }
}
