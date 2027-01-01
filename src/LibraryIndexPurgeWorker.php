<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Processes rights-revocation tombstones. This is a separate queue from indexing:
 * a failed deletion must never be treated as a successful index publication.
 */
final class LibraryIndexPurgeWorker
{
    private $deleteDocument;

    public function __construct(
        private PDO $db,
        callable $deleteDocument,
        private int $leaseSeconds = 120,
        private int $maxAttempts = 12
    ) {
        $this->deleteDocument = $deleteDocument;
        if ($leaseSeconds < 15 || $leaseSeconds > 3600 || $maxAttempts < 1 || $maxAttempts > 30) {
            throw new RuntimeException('Invalid purge worker lease or retry configuration.');
        }
    }

    /** @return array{claimed:int,deleted:int,cancelled:int,retried:int,failed:int} */
    public function runOnce(string $workerId, int $limit = 50): array
    {
        if (!preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $workerId) || $limit < 1 || $limit > 250) {
            throw new RuntimeException('Invalid purge worker identity or batch limit.');
        }
        $claims = $this->claim($workerId, $limit);
        $counts = ['claimed'=>count($claims),'deleted'=>0,'cancelled'=>0,'retried'=>0,'failed'=>0];
        foreach ($claims as $claim) {
            try {
                $status = $this->itemStatus($claim['item_id']);
                if ($status === 'approved') {
                    if ($this->finish($claim, 'cancelled')) { $counts['cancelled']++; }
                    else { $counts['retried']++; }
                    continue;
                }
                ($this->deleteDocument)($claim['document_id']);
                // If approval changed while the remote delete was in flight, requeue
                // the canonical text document so the index converges back to approved state.
                $this->requeueIfApproved($claim);
                if ($this->finish($claim, 'done')) { $counts['deleted']++; }
                else { $counts['retried']++; }
            } catch (Throwable $e) {
                $outcome = $this->retry($claim, $e->getMessage());
                $counts[$outcome]++;
            }
        }
        return $counts;
    }

    private function claim(string $workerId, int $limit): array
    {
        $now = gmdate('c');
        $lease = gmdate('c', time() + $this->leaseSeconds);
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "SELECT id,item_id,document_id FROM resilience_library_index_purge_outbox
                 WHERE (status='pending' AND available_at<=:now)
                    OR (status='processing' AND lease_until<=:now)
                 ORDER BY available_at,created_at LIMIT :limit"
            );
            $stmt->bindValue(':now',$now);
            $stmt->bindValue(':limit',$limit,PDO::PARAM_INT);
            $stmt->execute();
            $claims=[];
            foreach($stmt->fetchAll(PDO::FETCH_ASSOC) as $row){
                $token=bin2hex(random_bytes(24));
                $update=$this->db->prepare(
                    "UPDATE resilience_library_index_purge_outbox
                     SET status='processing',lease_token=:token,lease_owner=:owner,
                         lease_until=:lease,attempts=attempts+1,updated_at=:updated
                     WHERE id=:id AND ((status='pending' AND available_at<=:now)
                        OR (status='processing' AND lease_until<=:now))"
                );
                $update->execute(['token'=>$token,'owner'=>$workerId,'lease'=>$lease,'updated'=>$now,'id'=>$row['id'],'now'=>$now]);
                if($update->rowCount()===1){
                    $claims[]=['id'=>(string)$row['id'],'item_id'=>(string)$row['item_id'],
                        'document_id'=>(string)$row['document_id'],'lease_token'=>$token,
                        'attempts'=>$this->attempts((string)$row['id'])];
                }
            }
            $this->db->commit();
            return $claims;
        }catch(Throwable $e){if($this->db->inTransaction()){$this->db->rollBack();}throw $e;}
    }

    private function attempts(string $id): int
    {
        $stmt=$this->db->prepare('SELECT attempts FROM resilience_library_index_purge_outbox WHERE id=:id');
        $stmt->execute(['id'=>$id]);return (int)$stmt->fetchColumn();
    }

    private function requeueIfApproved(array $claim): void
    {
        $this->db->beginTransaction();
        try {
            $status=$this->db->prepare('SELECT status FROM resilience_library_items WHERE id=:id');
            $status->execute(['id'=>$claim['item_id']]);
            if($status->fetchColumn()!=='approved'){
                $this->db->commit();
                return;
            }
            $digest=$this->db->prepare('SELECT content_sha256 FROM resilience_library_text_documents WHERE id=:id');
            $digest->execute(['id'=>$claim['document_id']]);
            $hash=$digest->fetchColumn();
            if(!is_string($hash)){
                $this->db->commit();
                return;
            }
            $now=gmdate('c');
            $insert=$this->db->prepare(
                "INSERT INTO resilience_library_index_outbox
                 (id,document_id,payload_sha256,status,attempts,available_at,created_at,updated_at)
                 VALUES (:id,:document,:digest,'pending',0,:available,:created,:updated)
                 ON CONFLICT(document_id,payload_sha256) DO UPDATE SET
                    status='pending',attempts=0,available_at=excluded.available_at,
                    lease_until=NULL,lease_token=NULL,lease_owner=NULL,last_error=NULL,
                    updated_at=excluded.updated_at"
            );
            $insert->execute(['id'=>self::uuid(),'document'=>$claim['document_id'],'digest'=>$hash,
                'available'=>$now,'created'=>$now,'updated'=>$now]);
            $mark=$this->db->prepare("UPDATE resilience_library_text_documents SET index_status='pending',updated_at=:updated WHERE id=:id");
            $mark->execute(['updated'=>$now,'id'=>$claim['document_id']]);
            $this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction()){$this->db->rollBack();}throw $e;}
    }

    private static function uuid(): string
    {
        $bytes=random_bytes(16);$bytes[6]=chr((ord($bytes[6])&0x0f)|0x40);$bytes[8]=chr((ord($bytes[8])&0x3f)|0x80);
        $hex=bin2hex($bytes);
        return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
    }

    private function itemStatus(string $itemId): string
    {
        $stmt=$this->db->prepare('SELECT status FROM resilience_library_items WHERE id=:id');
        $stmt->execute(['id'=>$itemId]);$status=$stmt->fetchColumn();
        if(!is_string($status)){throw new RuntimeException('Purge event references a missing catalog item.');}
        return $status;
    }

    private function finish(array $claim,string $status): bool
    {
        $stmt=$this->db->prepare(
            "UPDATE resilience_library_index_purge_outbox
             SET status=:status,lease_token=NULL,lease_owner=NULL,lease_until=NULL,
                 last_error=NULL,updated_at=:updated
             WHERE id=:id AND status='processing' AND lease_token=:token AND lease_until>:now"
        );
        $now=gmdate('c');
        $stmt->execute(['status'=>$status,'updated'=>$now,'id'=>$claim['id'],'token'=>$claim['lease_token'],'now'=>$now]);
        return $stmt->rowCount()===1;
    }

    private function retry(array $claim,string $message): string
    {
        $terminal=(int)$claim['attempts'] >= $this->maxAttempts;
        $status=$terminal?'failed':'pending';
        $delay=min(3600,15*(2**min(8,max(0,(int)$claim['attempts']-1))));
        $now=gmdate('c');
        $stmt=$this->db->prepare(
            "UPDATE resilience_library_index_purge_outbox
             SET status=:status,last_error=:error,available_at=:available,
                 lease_token=NULL,lease_owner=NULL,lease_until=NULL,updated_at=:updated
             WHERE id=:id AND status='processing' AND lease_token=:token AND lease_until>:now"
        );
        $stmt->execute(['status'=>$status,'error'=>mb_substr($message,0,1000,'UTF-8'),
            'available'=>gmdate('c',time()+$delay),'updated'=>$now,'id'=>$claim['id'],
            'token'=>$claim['lease_token'],'now'=>$now]);
        return $stmt->rowCount()===1 ? ($terminal?'failed':'retried') : 'retried';
    }
}
