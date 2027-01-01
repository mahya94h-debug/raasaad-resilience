<?php

declare(strict_types=1);

use Raasaad\Resilience\LibraryIndexReconciler;

function libraryIndexReconciliationTests(PDO $pdo): void
{
    $approved=$pdo->query("SELECT id FROM resilience_library_items WHERE status='approved' ORDER BY created_at LIMIT 1")->fetchColumn();
    if(!$approved){throw new RuntimeException('Index reconciliation test requires an approved catalog item.');}
    $now=gmdate('c');
    $pendingItem='00000000-0000-4000-8000-000000000099';
    $pdo->prepare("INSERT INTO resilience_library_items
        (id,provider,external_id,title,creators_json,subjects_json,rights_basis,rights_evidence,source_url,metadata_sha256,status,created_at,updated_at)
        VALUES (:id,'test-provider','reconcile-pending','Pending reconciliation fixture','[]','[]','public_domain',
        'Rights review pending for reconciliation test.','https://example.org/reconcile',:digest,'pending_review',:now,:now)")
        ->execute(['id'=>$pendingItem,'digest'=>hash('sha256','pending-reconcile'),'now'=>$now]);

    $documents=[
        ['id'=>'00000000-0000-4000-8000-000000000001','item'=>$approved,'index'=>'indexed','digest'=>str_repeat('a',64),'event'=>'done'],
        ['id'=>'00000000-0000-4000-8000-000000000002','item'=>$approved,'index'=>'indexed','digest'=>str_repeat('b',64),'event'=>'done'],
        ['id'=>'00000000-0000-4000-8000-000000000003','item'=>$approved,'index'=>'pending','digest'=>str_repeat('c',64),'event'=>'done'],
        ['id'=>'00000000-0000-4000-8000-000000000004','item'=>$pendingItem,'index'=>'indexed','digest'=>str_repeat('d',64),'event'=>null],
    ];
    foreach($documents as $i=>$doc){
        $fileId=testLibraryUuid();$fileHash=hash('sha256','reconcile-file-'.$i);
        $pdo->prepare("INSERT INTO resilience_library_files
            (id,item_id,sha256,byte_size,media_type,original_filename,scan_status,scanner_engine,scanner_version,scanned_at,created_at)
            VALUES (:id,:item,:sha,100,'application/pdf','reconcile.pdf','clean','test-av','1.0',:now,:now)")
            ->execute(['id'=>$fileId,'item'=>$doc['item'],'sha'=>$fileHash,'now'=>$now]);
        $text='Reconciliation document '.$i;
        $pdo->prepare("INSERT INTO resilience_library_text_documents
            (id,file_id,extractor_version,source_path,ordinal,text_content,character_count,script_hint,content_sha256,index_status,created_at,updated_at)
            VALUES (:id,:file,'reconcile-test-v1','page:1',0,:text,:chars,'latin',:digest,:status,:now,:now)")
            ->execute(['id'=>$doc['id'],'file'=>$fileId,'text'=>$text,'chars'=>strlen($text),
                'digest'=>$doc['digest'],'status'=>$doc['index'],'now'=>$now]);
        if($doc['event']!==null){
            $pdo->prepare("INSERT INTO resilience_library_index_outbox
                (id,document_id,payload_sha256,status,attempts,available_at,created_at,updated_at)
                VALUES (:id,:document,:digest,'done',1,:now,:now,:now)")
                ->execute(['id'=>testLibraryUuid(),'document'=>$doc['id'],'digest'=>$doc['digest'],'now'=>$now]);
        }
    }

    $lookedUp=[];
    $lookup=static function(array $ids) use (&$lookedUp,$documents): array {
        $lookedUp=$ids;
        return [
            $documents[0]['id']=>null,
            $documents[1]['id']=>$documents[1]['digest'],
        ];
    };
    $worker=new LibraryIndexReconciler($pdo,$lookup,120);
    $first=$worker->runOnce('test-reconciler-1',2);
    if($first['busy'] || $first['processed']!==2 || $first['requeued']!==1 ||
        $first['purge_queued']!==0 || $first['complete'] || $first['next_after']!==$documents[1]['id'] ||
        $lookedUp!==[$documents[0]['id'],$documents[1]['id']]){
        throw new RuntimeException('Reconciliation must detect a missing indexed document and preserve a valid one.');
    }
    $state=$pdo->prepare('SELECT status FROM resilience_library_index_outbox WHERE document_id=:id AND payload_sha256=:digest');
    $state->execute(['id'=>$documents[0]['id'],'digest'=>$documents[0]['digest']]);
    if($state->fetchColumn()!=='pending'){throw new RuntimeException('Missing remote documents must be requeued.');}
    $docState=$pdo->prepare('SELECT index_status FROM resilience_library_text_documents WHERE id=:id');
    $docState->execute(['id'=>$documents[1]['id']]);
    if($docState->fetchColumn()!=='indexed'){throw new RuntimeException('Matching remote digests must remain indexed.');}

    $second=$worker->runOnce('test-reconciler-2',2);
    if($second['busy'] || $second['processed']!==2 || $second['requeued']!==1 ||
        $second['purge_queued']!==1 || $second['next_after']!==$documents[3]['id']){
        throw new RuntimeException('Reconciliation must repair completed outbox events and queue purge for revoked rights.');
    }
    $state->execute(['id'=>$documents[2]['id'],'digest'=>$documents[2]['digest']]);
    if($state->fetchColumn()!=='pending'){throw new RuntimeException('A completed outbox event with pending document state must be requeued.');}
    $purge=$pdo->prepare("SELECT COUNT(*) FROM resilience_library_index_purge_outbox WHERE document_id=:id AND status='pending'");
    $purge->execute(['id'=>$documents[3]['id']]);
    if((int)$purge->fetchColumn()!==1){throw new RuntimeException('Unapproved documents must receive a durable index purge tombstone.');}

    $pdo->prepare("UPDATE resilience_library_index_reconcile_state SET lease_until='2099-01-01T00:00:00+00:00' WHERE id=1")->execute();
    $busy=$worker->runOnce('test-reconciler-busy',2);
    if(!$busy['busy']){throw new RuntimeException('Concurrent reconciliation must respect the global lease.');}
    $pdo->prepare("UPDATE resilience_library_index_reconcile_state SET lease_until=NULL WHERE id=1")->execute();
}
