<?php

declare(strict_types=1);

namespace Raasaad\\Resilience;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Processes rights-revocation tombstones. This is a separate queue from indexing:
 * a failed deletion must never be treated as a successful index publication.
 */
final class LibraryIndexPurgeWorker
{
    public function __construct(
        private PDO $db,
        private $deleteDocument,
        private int $leaseSeconds = 120,
        private int $maxAttempts = 12
    ) {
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
