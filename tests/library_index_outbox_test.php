<?php

declare(strict_types=1);

use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\LibraryIndexOutboxWorker;

function libraryIndexOutboxTests(PDO $pdo): void
{
    $item = $pdo->query("SELECT id FROM resilience_library_items WHERE status='approved' ORDER BY created_at LIMIT 1")->fetchColumn();
    if (!$item) { throw new RuntimeException('Index outbox test requires an approved catalog item.'); }
    $root = sys_get_temp_dir() . '/raasaad-library-index-' . bin2hex(random_bytes(5));
    if (!mkdir($root,0700,true)) { throw new RuntimeException('Cannot create index outbox test workspace.'); }
    $store = new ContentAddressedFilesystemStore($root . '/objects');
    $source = fopen('php://temp','w+b'); fwrite($source,'verified epub source object'); rewind($source);
    $object = $store->putStream($source,1024); fclose($source);
    $now = gmdate('c');
    $fileId = testLibraryUuid();
    $pdo->prepare("INSERT INTO resilience_library_files (id,item_id,sha256,byte_size,media_type,original_filename,scan_status,scanner_engine,scanner_version,scanned_at,created_at) VALUES (:id,:item,:sha,:bytes,'application/epub+zip','index-test.epub','clean','test-av','1.0',:now,:now)")
        ->execute(['id'=>$fileId,'item'=>$item,'sha'=>$object['sha256'],'bytes'=>$object['bytes'],'now'=>$now]);

    $makeEvent = static function(string $text) use ($pdo,$fileId,$now): array {
        $documentId=testLibraryUuid(); $digest=hash('sha256',$text); $eventId=testLibraryUuid();
        $pdo->prepare("INSERT INTO resilience_library_text_documents (id,file_id,extractor_version,source_path,ordinal,text_content,character_count,script_hint,content_sha256,index_status,created_at,updated_at) VALUES (:id,:file,'epub-xhtml-v1',:path,0,:text,:chars,'latin',:digest,'pending',:now,:now)")
            ->execute(['id'=>$documentId,'file'=>$fileId,'path'=>'OPS/'.$documentId.'.xhtml','text'=>$text,'chars'=>strlen($text),'digest'=>$digest,'now'=>$now]);
        $pdo->prepare("INSERT INTO resilience_library_index_outbox (id,document_id,payload_sha256,status,attempts,available_at,created_at,updated_at) VALUES (:id,:document,:digest,'pending',0,:available,:created,:updated)")
            ->execute(['id'=>$eventId,'document'=>$documentId,'digest'=>$digest,'available'=>'2000-01-01T00:00:00+00:00','created'=>$now,'updated'=>$now]);
        return ['document_id'=>$documentId,'event_id'=>$eventId,'digest'=>$digest];
    };

    $success = $makeEvent('Searchable Persian کتابخانه text.');
    $worker = new LibraryIndexOutboxWorker($pdo,$store,static function(array $documents): array {
        $result=[];
        foreach($documents as $document){ $result[$document['id']]=['success'=>true]; }
        return $result;
    },30,3);
    $done=$worker->runOnce('test-indexer-1',10);
    if($done['claimed']!==1 || $done['indexed']!==1){throw new RuntimeException('A valid clean approved document must be bulk-indexed.');}
    $state=$pdo->prepare('SELECT status FROM resilience_library_index_outbox WHERE id=:id');$state->execute(['id'=>$success['event_id']]);
    $doc=$pdo->prepare('SELECT index_status FROM resilience_library_text_documents WHERE id=:id');$doc->execute(['id'=>$success['document_id']]);
    if($state->fetchColumn()!=='done' || $doc->fetchColumn()!=='indexed'){throw new RuntimeException('Outbox completion and document state must commit together.');}

    $retry=$makeEvent('Retry me.');
    $retryWorker=new LibraryIndexOutboxWorker($pdo,$store,static function(array $documents): array {
        $result=[];foreach($documents as $document){$result[$document['id']]=['success'=>false,'error'=>'simulated temporary rejection'];}return $result;
    },30,2);
    $first=$retryWorker->runOnce('test-indexer-2',10);
    $state=$pdo->prepare('SELECT status,attempts FROM resilience_library_index_outbox WHERE id=:id');$state->execute(['id'=>$retry['event_id']]);$retryState=$state->fetch(PDO::FETCH_ASSOC);
    if($first['retried']!==1 || $retryState['status']!=='pending' || (int)$retryState['attempts']!==1){throw new RuntimeException('Transient indexing failures must be retried with durable attempt state.');}
    $pdo->prepare("UPDATE resilience_library_index_outbox SET available_at='2000-01-01T00:00:00+00:00' WHERE id=:id")->execute(['id'=>$retry['event_id']]);
    $terminalWorker=new LibraryIndexOutboxWorker($pdo,$store,static function(array $documents): array { throw new RuntimeException('second temporary rejection'); },30,2);
    $second=$terminalWorker->runOnce('test-indexer-3',10);
    $state->execute(['id'=>$retry['event_id']]);$terminalState=$state->fetch(PDO::FETCH_ASSOC);
    if($second['failed']!==1 || $terminalState['status']!=='failed'){throw new RuntimeException('Retry ceiling must move permanently failing events to failed.');}

    $race=$makeEvent('Lease race must be safe.');
    $raceWorker=new LibraryIndexOutboxWorker($pdo,$store,static function(array $documents) use ($pdo,$race): array {
        $pdo->prepare("UPDATE resilience_library_index_outbox SET lease_token='replacement-worker-token',lease_until='2099-01-01T00:00:00+00:00' WHERE id=:id")->execute(['id'=>$race['event_id']]);
        $result=[];foreach($documents as $document){$result[$document['id']]=['success'=>true];}return $result;
    },30,3);
    $raced=$raceWorker->runOnce('test-indexer-race',10);
    $raceState=$pdo->prepare('SELECT status,lease_token FROM resilience_library_index_outbox WHERE id=:id');$raceState->execute(['id'=>$race['event_id']]);$raceRow=$raceState->fetch(PDO::FETCH_ASSOC);
    if($raced['retried']!==1 || $raceRow['status']!=='processing' || $raceRow['lease_token']!=='replacement-worker-token'){
        throw new RuntimeException('A stale worker must not acknowledge an event after its lease was replaced.');
    }

    $rights=$makeEvent('Rights gate must block me.');
    $pdo->prepare("UPDATE resilience_library_items SET status='rejected' WHERE id=:id")->execute(['id'=>$item]);
    $called=false;
    $blockedWorker=new LibraryIndexOutboxWorker($pdo,$store,static function(array $documents) use (&$called): array {$called=true;return [];},30,3);
    $blocked=$blockedWorker->runOnce('test-indexer-4',10);
    $state->execute(['id'=>$rights['event_id']]);
    if($blocked['failed']!==1 || $state->fetchColumn()!=='failed' || $called){throw new RuntimeException('Revoked rights must block outbound indexing before OpenSearch is called.');}
    $pdo->prepare("UPDATE resilience_library_items SET status='approved' WHERE id=:id")->execute(['id'=>$item]);
}

function testLibraryUuid(): string
{
    $bytes=random_bytes(16);$bytes[6]=chr((ord($bytes[6])&0x0f)|0x40);$bytes[8]=chr((ord($bytes[8])&0x3f)|0x80);$hex=bin2hex($bytes);
    return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
}
