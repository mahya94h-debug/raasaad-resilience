<?php

declare(strict_types=1);

use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\LibraryPdfTextPersistenceService;
use Raasaad\Resilience\PdfTextExtractor;

function libraryPdfTextExtractionTests(PDO $pdo): void
{
    $item=$pdo->query("SELECT id FROM resilience_library_items WHERE status='approved' ORDER BY created_at LIMIT 1")->fetchColumn();
    if(!$item){throw new RuntimeException('PDF extraction test requires an approved catalog item.');}
    $root=sys_get_temp_dir().'/raasaad-pdf-text-'.bin2hex(random_bytes(5));
    if(!mkdir($root,0700,true)){throw new RuntimeException('Cannot create PDF extraction test workspace.');}
    $store=new ContentAddressedFilesystemStore($root.'/objects');
    $pdf="%PDF-1.7\n% bounded PDF fixture\n%%EOF";
    $stream=fopen('php://temp','w+b');fwrite($stream,$pdf);rewind($stream);
    $object=$store->putStream($stream,1048576);fclose($stream);
    $fileId=testLibraryUuid();$now=gmdate('c');
    $pdo->prepare("INSERT INTO resilience_library_files (id,item_id,sha256,byte_size,media_type,original_filename,scan_status,scanner_engine,scanner_version,scanned_at,created_at) VALUES (:id,:item,:sha,:bytes,'application/pdf','fixture.pdf','clean','test-av','1.0',:now,:now)")
        ->execute(['id'=>$fileId,'item'=>$item,'sha'=>$object['sha256'],'bytes'=>$object['bytes'],'now'=>$now]);

    $runner=static function(string $path,string $work,array $limits): array {
        if(!is_file($path) || !str_starts_with($path,$work.DIRECTORY_SEPARATOR) ||
            $limits['wall_seconds']!==45 || $limits['max_output_bytes']!==20971520){
            throw new RuntimeException('PDF parser must receive a private path and bounded process limits.');
        }
        return ['stdout'=>"کتابخانه رصد صفحه اول\fSecond page searchable text\f",'stderr'=>'','exit_code'=>0];
    };
    $extractor=new PdfTextExtractor(processRunner:$runner);
    $service=new LibraryPdfTextPersistenceService($pdo,$store,$extractor,$root.'/work');
    $result=$service->extractPdf($fileId);
    if($result['pages']!==2 || $result['documents']!==2 || $result['outbox_events']!==2 || $result['extractor_version']!=='poppler-layout-v1'){
        throw new RuntimeException('PDF pages must be persisted as provenance-aware text documents and outbox events.');
    }
    $docs=$pdo->prepare('SELECT source_path,text_content,script_hint FROM resilience_library_text_documents WHERE file_id=:id ORDER BY ordinal');
    $docs->execute(['id'=>$fileId]);$rows=$docs->fetchAll(PDO::FETCH_ASSOC);
    if(count($rows)!==2 || $rows[0]['source_path']!=='page:1' || $rows[1]['source_path']!=='page:2' ||
        $rows[0]['script_hint']!=='arabic' || $rows[1]['script_hint']!=='latin'){
        throw new RuntimeException('PDF extraction must retain page provenance and script hints.');
    }
    $pdo->prepare("UPDATE resilience_library_text_documents SET index_status='indexed' WHERE file_id=:id")->execute(['id'=>$fileId]);
    $pdo->prepare("UPDATE resilience_library_index_outbox SET status='done' WHERE document_id IN (SELECT id FROM resilience_library_text_documents WHERE file_id=:id)")->execute(['id'=>$fileId]);
    $again=$service->extractPdf($fileId);
    $indexStates=$pdo->prepare("SELECT COUNT(*) FROM resilience_library_text_documents WHERE file_id=:id AND index_status='indexed'");
    $indexStates->execute(['id'=>$fileId]);
    $eventStates=$pdo->prepare("SELECT COUNT(*) FROM resilience_library_index_outbox WHERE document_id IN (SELECT id FROM resilience_library_text_documents WHERE file_id=:id) AND status='done'");
    $eventStates->execute(['id'=>$fileId]);
    if($again['documents']!==2 || $again['outbox_events']!==0 ||
        (int)$indexStates->fetchColumn()!==2 || (int)$eventStates->fetchColumn()!==2){
        throw new RuntimeException('Repeated identical PDF extraction must preserve already indexed state and remain idempotent.');
    }

    $unapprovedCalled=false;
    $unapprovedExtractor=new PdfTextExtractor(processRunner:static function() use (&$unapprovedCalled): array {$unapprovedCalled=true;return ['stdout'=>'text','stderr'=>'','exit_code'=>0];});
    $unapprovedService=new LibraryPdfTextPersistenceService($pdo,$store,$unapprovedExtractor,$root.'/unapproved-work');
    $pdo->prepare("UPDATE resilience_library_items SET status='pending_review' WHERE id=:id")->execute(['id'=>$item]);
    $blocked=false;
    try{$unapprovedService->extractPdf($fileId);}catch(RuntimeException){$blocked=true;}
    if(!$blocked || $unapprovedCalled){throw new RuntimeException('Unapproved catalog items must be rejected before PDF parsing.');}
    $pdo->prepare("UPDATE resilience_library_items SET status='approved' WHERE id=:id")->execute(['id'=>$item]);

    $revokingRunner=static function() use ($pdo,$item): array {
        $pdo->prepare("UPDATE resilience_library_items SET status='rejected' WHERE id=:id")->execute(['id'=>$item]);
        return ['stdout'=>'This must not persist.','stderr'=>'','exit_code'=>0];
    };
    $revokingService=new LibraryPdfTextPersistenceService($pdo,$store,new PdfTextExtractor(processRunner:$revokingRunner),$root.'/revocation-work');
    $blockedDuring=false;
    try{$revokingService->extractPdf($fileId);}catch(RuntimeException){$blockedDuring=true;}
    $pdo->prepare("UPDATE resilience_library_items SET status='approved' WHERE id=:id")->execute(['id'=>$item]);
    $count=$pdo->prepare('SELECT COUNT(*) FROM resilience_library_text_documents WHERE file_id=:id');
    $count->execute(['id'=>$fileId]);
    if(!$blockedDuring || (int)$count->fetchColumn()!==2){
        throw new RuntimeException('Rights revoked during PDF parsing must prevent extracted text persistence.');
    }

    $oversizedPdf=$root.'/work/oversized.pdf';
    file_put_contents($oversizedPdf,"%PDF-1.7\\n%%EOF");
    $oversized=new PdfTextExtractor(maxPageCharacters:128,processRunner:static function(): array {
        return ['stdout'=>str_repeat('x',129),'stderr'=>'','exit_code'=>0];
    });
    $limitBlocked=false;
    try{$oversized->extract($oversizedPdf,$root.'/work');}
    catch(Throwable){$limitBlocked=true;}
    if(!$limitBlocked){throw new RuntimeException('PDF per-page character ceiling must be enforced.');}
}
