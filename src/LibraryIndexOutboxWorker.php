<?php

declare(strict_types=1);

namespace Raasaad\\Resilience;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Leased, retryable publisher for the transactional library search outbox.
 * The injected indexer receives only currently approved, clean documents.
 */
final class LibraryIndexOutboxWorker
{
    private PDO $db;
    private ContentAddressedFilesystemStore $store;
    private $indexBatch;
    private int $leaseSeconds;
    private int $maxAttempts;

    public function __construct(PDO $db, ContentAddressedFilesystemStore $store, callable $indexBatch, int $leaseSeconds = 120, int $maxAttempts = 8)
    {
        if ($leaseSeconds < 15 || $leaseSeconds > 3600 || $maxAttempts < 1 || $maxAttempts > 20) {
            throw new RuntimeException('Invalid library index worker lease or retry configuration.');
        }
        $this->db = $db;
        $this->store = $store;
        $this->indexBatch = $indexBatch;
        $this->leaseSeconds = $leaseSeconds;
        $this->maxAttempts = $maxAttempts;
    }

    /** @return array{claimed:int,indexed:int,stale:int,retried:int,failed:int} */
    public function runOnce(string $workerId, int $limit = 25): array
    {
        if (!preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $workerId) || $limit < 1 || $limit > 250) {
            throw new RuntimeException('Invalid library index worker identity or batch limit.');
        }
        $claims = $this->claim($workerId, $limit);
        $counts = ['claimed'=>count($claims),'indexed'=>0,'stale'=>0,'retried'=>0,'failed'=>0];
        $eligible = [];
        $claimByDocument = [];

        foreach ($claims as $claim) {
            try {
                $row = $this->loadDocument($claim['document_id']);
                if (!$row || $row['item_status'] !== 'approved' || $row['scan_status'] !== 'clean' ||
                    $row['media_type'] !== 'application/epub+zip' || !$this->store->verify((string)$row['sha256'])) {
                    $this->finish($claim, 'failed', 'Rights approval or clean EPUB scan gate no longer holds.', true);
                    $counts['failed']++;
                    continue;
                }
                $actual = hash('sha256', (string)$row['text_content']);
                if (!hash_equals((string)$row['content_sha256'], $actual)) {
                    $this->finish($claim, 'failed', 'Persisted text digest does not match its content.', true);
                    $counts['failed']++;
                    continue;
                }
                if (!hash_equals((string)$claim['payload_sha256'], (string)$row['content_sha256'])) {
                    // A newer extraction superseded this event; do not index stale content.
                    $this->finish($claim, 'done', null, false);
                    $counts['stale']++;
                    continue;
                }
                $eligible[] = [
                    'id'=>(string)$row['id'],
                    'file_id'=>(string)$row['file_id'],
                    'source_path'=>(string)$row['source_path'],
                    'ordinal'=>(int)$row['ordinal'],
                    'text'=>(string)$row['text_content'],
                    'script_hint'=>(string)$row['script_hint'],
                    'content_sha256'=>(string)$row['content_sha256'],
                    'extractor_version'=>(string)$row['extractor_version'],
                ];
                $claimByDocument[(string)$row['id']] = $claim;
            } catch (Throwable $e) {
                $outcome = $this->retry($claim, $e->getMessage());
                $counts[$outcome]++;
            }
        }

        if ($eligible === []) {
            return $counts;
        }

        try {
            $results = ($this->indexBatch)($eligible);
            if (!is_array($results)) {
                throw new RuntimeException('Search indexer returned an invalid batch result.');
            }
        } catch (Throwable $e) {
            foreach ($eligible as $document) {
                $outcome = $this->retry($claimByDocument[$document['id']], $e->getMessage());
                $counts[$outcome]++;
            }
            return $counts;
        }

        foreach ($eligible as $document) {
            $result = $results[$document['id']] ?? null;
            if (is_array($result) && ($result['success'] ?? false) === true) {
                if ($this->finish($claimByDocument[$document['id']], 'done', null, false, $document['content_sha256'])) {
                    $counts['indexed']++;
                } else {
                    // Lease was reclaimed while the remote write was in flight.
                    // Stable OpenSearch IDs make the next attempt safe to repeat.
                    $counts['retried']++;
                }
            } else {
                $message = is_array($result) ? (string)($result['error'] ?? 'OpenSearch rejected this document.') : 'OpenSearch omitted this document from the bulk response.';
                $outcome = $this->retry($claimByDocument[$document['id']], $message);
                $counts[$outcome]++;
            }
        }
        return $counts;
    }

    /** @return list<array{id:string,document_id:string,payload_sha256:string,lease_token:string,attempts:int}> */
    private function claim(string $workerId, int $limit): array
    {
        $now = gmdate('c');
        $leaseUntil = gmdate('c', time() + $this->leaseSeconds);
        $this->db->beginTransaction();
        try {
            $select = $this->db->prepare(
                "SELECT id,document_id,payload_sha256 FROM resilience_library_index_outbox
                 WHERE (status='pending' AND available_at<=:now)
                    OR (status='processing' AND lease_until<=:now)
                 ORDER BY available_at,created_at LIMIT :limit"
            );
            $select->bindValue(':now', $now);
            $select->bindValue(':limit', $limit, PDO::PARAM_INT);
            $select->execute();
            $rows = $select->fetchAll(PDO::FETCH_ASSOC);
            $claims = [];
            foreach ($rows as $row) {
                $token = bin2hex(random_bytes(24));
                $update = $this->db->prepare(
                    "UPDATE resilience_library_index_outbox
                     SET status='processing',lease_token=:token,lease_owner=:owner,
                         lease_until=:lease,attempts=attempts+1,updated_at=:updated
                     WHERE id=:id AND (
                         (status='pending' AND available_at<=:now)
                         OR (status='processing' AND lease_until<=:now)
                     )"
                );
                $update->execute([
                    'token'=>$token,'owner'=>$workerId,'lease'=>$leaseUntil,
                    'updated'=>$now,'id'=>$row['id'],'now'=>$now,
                ]);
                if ($update->rowCount() === 1) {
                    $claims[] = [
                        'id'=>(string)$row['id'],'document_id'=>(string)$row['document_id'],
                        'payload_sha256'=>(string)$row['payload_sha256'],'lease_token'=>$token,
                        'attempts'=>(int)$this->attempts((string)$row['id']),
                    ];
                }
            }
            $this->db->commit();
            return $claims;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            throw $e;
        }
    }

    private function attempts(string $id): int
    {
        $stmt = $this->db->prepare('SELECT attempts FROM resilience_library_index_outbox WHERE id=:id');
        $stmt->execute(['id'=>$id]);
        return (int)$stmt->fetchColumn();
    }

    private function loadDocument(string $documentId): array|false
    {
        $stmt = $this->db->prepare(
            "SELECT d.id,d.file_id,d.extractor_version,d.source_path,d.ordinal,d.text_content,
                    d.script_hint,d.content_sha256,d.index_status,
                    f.scan_status,f.media_type,f.sha256,i.status AS item_status
             FROM resilience_library_text_documents d
             INNER JOIN resilience_library_files f ON f.id=d.file_id
             INNER JOIN resilience_library_items i ON i.id=f.item_id
             WHERE d.id=:id"
        );
        $stmt->execute(['id'=>$documentId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** Complete only while this worker still owns an unexpired lease. */
    private function finish(array $claim, string $status, ?string $error, bool $terminal, ?string $indexedDigest = null): bool
    {
        $now = gmdate('c');
        $this->db->beginTransaction();
        try {
            $update = $this->db->prepare(
                "UPDATE resilience_library_index_outbox
                 SET status=:status,last_error=:error,lease_token=NULL,lease_owner=NULL,
                     lease_until=NULL,updated_at=:updated
                 WHERE id=:id AND status='processing' AND lease_token=:token AND lease_until>:now"
            );
            $update->execute([
                'status'=>$status,'error'=>$error === null ? null : mb_substr($error,0,1000,'UTF-8'),
                'updated'=>$now,'id'=>$claim['id'],'token'=>$claim['lease_token'],'now'=>$now,
            ]);
            if ($update->rowCount() !== 1) {
                $this->db->commit();
                return false;
            }
            if ($indexedDigest !== null) {
                $doc = $this->db->prepare("UPDATE resilience_library_text_documents SET index_status='indexed',updated_at=:updated WHERE id=:id AND content_sha256=:digest");
                $doc->execute(['updated'=>$now,'id'=>$claim['document_id'],'digest'=>$indexedDigest]);
            } elseif ($terminal) {
                $doc = $this->db->prepare("UPDATE resilience_library_text_documents SET index_status='failed',updated_at=:updated WHERE id=:id");
                $doc->execute(['updated'=>$now,'id'=>$claim['document_id']]);
            }
            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            throw $e;
        }
    }

    private function retry(array $claim, string $message): string
    {
        $terminal = (int)$claim['attempts'] >= $this->maxAttempts;
        $status = $terminal ? 'failed' : 'pending';
        $delay = min(3600, 15 * (2 ** min(8, max(0, (int)$claim['attempts'] - 1))));
        $now = gmdate('c');
        $available = gmdate('c', time() + $delay);
        $this->db->beginTransaction();
        try {
            $update = $this->db->prepare(
                "UPDATE resilience_library_index_outbox
                 SET status=:status,last_error=:error,available_at=:available,
                     lease_token=NULL,lease_owner=NULL,lease_until=NULL,updated_at=:updated
                 WHERE id=:id AND status='processing' AND lease_token=:token AND lease_until>:now"
            );
            $update->execute([
                'status'=>$status,'error'=>mb_substr($message,0,1000,'UTF-8'),
                'available'=>$available,'updated'=>$now,'id'=>$claim['id'],
                'token'=>$claim['lease_token'],'now'=>$now,
            ]);
            if ($update->rowCount() !== 1) {
                $this->db->commit();
                return 'retried';
            }
            if ($terminal) {
                $doc = $this->db->prepare("UPDATE resilience_library_text_documents SET index_status='failed',updated_at=:updated WHERE id=:id");
                $doc->execute(['updated'=>$now,'id'=>$claim['document_id']]);
            }
            $this->db->commit();
            return $terminal ? 'failed' : 'retried';
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            throw $e;
        }
    }


}
