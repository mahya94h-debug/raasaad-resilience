<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Bounded, resumable consistency check between canonical library text rows
 * and the private OpenSearch index. It never exposes reader search results.
 */
final class LibraryIndexReconciler
{
    private PDO $db;
    private $lookupBatch;
    private int $leaseSeconds;

    public function __construct(PDO $db, callable $lookupBatch, int $leaseSeconds=120)
    {
        if($leaseSeconds<30 || $leaseSeconds>1800){throw new RuntimeException('Invalid reconciliation lease duration.');}
        $this->db=$db;$this->lookupBatch=$lookupBatch;$this->leaseSeconds=$leaseSeconds;
    }

    /** @return array{busy:bool,processed:int,requeued:int,purge_queued:int,failed:int,complete:bool,next_after:?string} */
    public function runOnce(string $workerId,int $limit=100): array
    {
        if(!preg_match('/^[A-Za-z0-9._-]{1,100}$/D',$workerId) || $limit<1 || $limit>250){
            throw new RuntimeException('Invalid reconciliation worker identity or batch limit.');
        }
        $claim=$this->claim($workerId);
        if($claim===null){
            return ['busy'=>true,'processed'=>0,'requeued'=>0,'purge_queued'=>0,'failed'=>0,'complete'=>false,'next_after'=>null];
        }
        try{
            $rows=$this->loadBatch($claim['cursor'],$limit+1);
            $hasMore=count($rows)>$limit;
            if($hasMore){$rows=array_slice($rows,0,$limit);}
            $remoteIds=[];
            foreach($rows as $row){
                if($row['item_status']==='approved' && $row['scan_status']==='clean' &&
                    in_array($row['media_type'],['application/pdf','application/epub+zip'],true) &&
                    $row['index_status']==='indexed'){
                    $remoteIds[]=(string)$row['id'];
                }
            }
            $remote=$remoteIds===[]?[]:($this->lookupBatch)($remoteIds);
            if(!is_array($remote)){throw new RuntimeException('OpenSearch reconciliation lookup returned an invalid result.');}
            foreach($remoteIds as $id){
                if(!array_key_exists($id,$remote) || ($remote[$id]!==null &&
                    (!is_string($remote[$id]) || !preg_match('/^[a-f0-9]{64}$/D',$remote[$id])))){
                    throw new RuntimeException('OpenSearch reconciliation lookup omitted or corrupted a document digest.');
                }
            }

            $requeued=0;$purgeQueued=0;$failed=0;
            $this->db->beginTransaction();
            try{
                foreach($rows as $row){
                    $eligible=$row['item_status']==='approved' && $row['scan_status']==='clean' &&
                        in_array($row['media_type'],['application/pdf','application/epub+zip'],true);
                    if(!$eligible){
                        if($this->queuePurge((string)$row['item_id'],(string)$row['id'])){$purgeQueued++;}
                        continue;
                    }
                    $shouldRequeue=false;
                    if($row['index_status']==='indexed'){
                        $remoteDigest=$remote[(string)$row['id']] ?? null;
                        $shouldRequeue=$remoteDigest===null || !hash_equals((string)$row['content_sha256'],$remoteDigest);
                    }elseif($row['index_status']==='pending'){
                        $shouldRequeue=$row['outbox_status']===null || $row['outbox_status']==='done';
                        if($row['outbox_status']==='failed'){$failed++;}
                    }elseif($row['index_status']==='failed'){
                        $failed++;
                    }
                    if($shouldRequeue && $this->queueReindex((string)$row['id'],(string)$row['content_sha256'])){
                        $requeued++;
                    }
                }
                $next=$hasMore && $rows!==[]?(string)$rows[count($rows)-1]['id']:null;
                $complete=!$hasMore;
                $this->finish($claim['token'],$next);
                $this->db->commit();
                return ['busy'=>false,'processed'=>count($rows),'requeued'=>$requeued,
                    'purge_queued'=>$purgeQueued,'failed'=>$failed,'complete'=>$complete,'next_after'=>$next];
            }catch(Throwable $e){
                if($this->db->inTransaction()){$this->db->rollBack();}
                throw $e;
            }
        }catch(Throwable $e){
            $this->release($claim['token']);
            throw $e;
        }
    }

    private function claim(string $workerId): ?array
    {
        $now=gmdate('c');$until=gmdate('c',time()+$this->leaseSeconds);
        $this->db->beginTransaction();
        try{
            $stmt=$this->db->query('SELECT last_document_id,lease_until FROM resilience_library_index_reconcile_state WHERE id=1');
            $state=$stmt->fetch(PDO::FETCH_ASSOC);
            if(!$state){throw new RuntimeException('Library reconciliation state row is missing; apply migrations first.');}
            if(is_string($state['lease_until']) && $state['lease_until']>$now){
                $this->db->rollBack();return null;
            }
            $token=bin2hex(random_bytes(24));
            $update=$this->db->prepare(
                'UPDATE resilience_library_index_reconcile_state
                 SET lease_token=:token,lease_owner=:owner,lease_until=:until,updated_at=:updated
                 WHERE id=1 AND (lease_until IS NULL OR lease_until<=:now)'
            );
            $update->execute(['token'=>$token,'owner'=>$workerId,'until'=>$until,'updated'=>$now,'now'=>$now]);
            if($update->rowCount()!==1){$this->db->rollBack();return null;}
            $this->db->commit();
            return ['token'=>$token,'cursor'=>$state['last_document_id']===null?null:(string)$state['last_document_id']];
        }catch(Throwable $e){if($this->db->inTransaction()){$this->db->rollBack();}throw $e;}
    }

    private function loadBatch(?string $cursor,int $limit): array
    {
        $sql="SELECT d.id,d.content_sha256,d.index_status,f.item_id,f.scan_status,f.media_type,
                     i.status AS item_status,
                     (SELECT o.status FROM resilience_library_index_outbox o
                      WHERE o.document_id=d.id AND o.payload_sha256=d.content_sha256 LIMIT 1) AS outbox_status
              FROM resilience_library_text_documents d
              INNER JOIN resilience_library_files f ON f.id=d.file_id
              INNER JOIN resilience_library_items i ON i.id=f.item_id";
        if($cursor!==null){$sql.=' WHERE d.id>:cursor';}
        $sql.=' ORDER BY d.id LIMIT :limit';
        $stmt=$this->db->prepare($sql);
        if($cursor!==null){$stmt->bindValue(':cursor',$cursor);}
        $stmt->bindValue(':limit',$limit,PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function queueReindex(string $documentId,string $digest): bool
    {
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
        $insert->execute(['id'=>self::uuid(),'document'=>$documentId,'digest'=>$digest,
            'available'=>$now,'created'=>$now,'updated'=>$now]);
        $mark=$this->db->prepare(
            "UPDATE resilience_library_text_documents SET index_status='pending',updated_at=:updated WHERE id=:id"
        );
        $mark->execute(['updated'=>$now,'id'=>$documentId]);
        return $insert->rowCount()===1;
    }

    private function queuePurge(string $itemId,string $documentId): bool
    {
        $exists=$this->db->prepare(
            "SELECT 1 FROM resilience_library_index_purge_outbox
             WHERE document_id=:document AND status IN ('pending','processing') LIMIT 1"
        );
        $exists->execute(['document'=>$documentId]);
        if($exists->fetchColumn()){return false;}
        $now=gmdate('c');
        $insert=$this->db->prepare(
            "INSERT INTO resilience_library_index_purge_outbox
             (id,item_id,document_id,status,attempts,available_at,created_at,updated_at)
             VALUES (:id,:item,:document,'pending',0,:available,:created,:updated)"
        );
        $insert->execute(['id'=>self::uuid(),'item'=>$itemId,'document'=>$documentId,
            'available'=>$now,'created'=>$now,'updated'=>$now]);
        return $insert->rowCount()===1;
    }

    private function finish(string $token,?string $cursor): void
    {
        $now=gmdate('c');
        $stmt=$this->db->prepare(
            'UPDATE resilience_library_index_reconcile_state
             SET last_document_id=:cursor,lease_token=NULL,lease_owner=NULL,lease_until=NULL,updated_at=:updated
             WHERE id=1 AND lease_token=:token AND lease_until>:now'
        );
        $stmt->execute(['cursor'=>$cursor,'updated'=>$now,'token'=>$token,'now'=>$now]);
        if($stmt->rowCount()!==1){throw new RuntimeException('Reconciliation lease expired or was replaced before checkpoint commit.');}
    }

    private function release(string $token): void
    {
        $stmt=$this->db->prepare(
            'UPDATE resilience_library_index_reconcile_state
             SET lease_token=NULL,lease_owner=NULL,lease_until=NULL,updated_at=:updated
             WHERE id=1 AND lease_token=:token'
        );
        $stmt->execute(['updated'=>gmdate('c'),'token'=>$token]);
    }

    private static function uuid(): string
    {
        $bytes=random_bytes(16);$bytes[6]=chr((ord($bytes[6])&0x0f)|0x40);$bytes[8]=chr((ord($bytes[8])&0x3f)|0x80);
        $hex=bin2hex($bytes);
        return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
    }
}
