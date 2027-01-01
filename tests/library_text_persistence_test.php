<?php

declare(strict_types=1);

use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\EpubArchiveValidator;
use Raasaad\Resilience\EpubTextExtractor;
use Raasaad\Resilience\LibraryTextPersistenceService;

function libraryTextPersistenceTests(PDO $pdo): void
{
    $item = $pdo->query("SELECT id FROM resilience_library_items WHERE status='approved' ORDER BY created_at LIMIT 1")->fetchColumn();
    if (!$item) { throw new RuntimeException('Text persistence test requires an approved catalog item.'); }
    $root = sys_get_temp_dir() . '/raasaad-library-text-' . bin2hex(random_bytes(5));
    if (!mkdir($root,0700,true)) { throw new RuntimeException('Cannot create text persistence test directory.'); }
    $archive = $root . '/fixture.epub';
    $zip = new ZipArchive();
    if ($zip->open($archive,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) { throw new RuntimeException('Cannot create text persistence EPUB.'); }
    $zip->addFromString('mimetype','application/epub+zip');
    $zip->setCompressionName('mimetype',ZipArchive::CM_STORE);
    $zip->addFromString('META-INF/container.xml','<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="OPS/package.opf"/></rootfiles></container>');
    $zip->addFromString('OPS/package.opf','<package><metadata/><manifest/><spine/></package>');
    $zip->addFromString('OPS/chapter-01.xhtml','<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><body><h1>کتابخانهٔ رصد</h1><p>متن فارسی همراه English search.</p><script>mustNotPersist()</script></body></html>');
    $zip->close();

    $store = new ContentAddressedFilesystemStore($root . '/objects');
    $input = fopen($archive,'rb');
    $stored = $store->putStream($input,1048576);
    fclose($input);
    $fileId = sprintf('%08x-%04x-%04x-%04x-%012x',random_int(1,0xffffffff),random_int(1,0xffff),random_int(1,0xffff),random_int(1,0xffff),random_int(1,0xffffffffffff));
    $insert = $pdo->prepare("INSERT INTO resilience_library_files (id,item_id,sha256,byte_size,media_type,original_filename,scan_status,scanner_engine,scanner_version,scanned_at,created_at) VALUES (:id,:item,:sha,:bytes,'application/epub+zip','text-fixture.epub','clean','test-av','1.0',:scanned,:created)");
    $now=gmdate('c');
    $insert->execute(['id'=>$fileId,'item'=>$item,'sha'=>$stored['sha256'],'bytes'=>$stored['bytes'],'scanned'=>$now,'created'=>$now]);

    $service = new LibraryTextPersistenceService($pdo,$store,new EpubTextExtractor(new EpubArchiveValidator()),$root . '/work',1048576);
    $first = $service->extractEpub($fileId);
    if ($first['documents']!==1 || $first['outbox_events']!==1 || $first['characters']<10) {
        throw new RuntimeException('EPUB extraction must persist one document and one indexing event.');
    }
    $row=$pdo->prepare('SELECT id,text_content,script_hint,index_status,content_sha256 FROM resilience_library_text_documents WHERE file_id=:file');
    $row->execute(['file'=>$fileId]);
    $document=$row->fetch(PDO::FETCH_ASSOC);
    if (!$document || !str_contains($document['text_content'],'کتابخانهٔ رصد') ||
        str_contains($document['text_content'],'mustNotPersist') || $document['script_hint']!=='mixed' ||
        $document['index_status']!=='pending' || !hash_equals(hash('sha256',$document['text_content']),$document['content_sha256'])) {
        throw new RuntimeException('Persisted text must retain provenance, script hint and verified digest without active content.');
    }
    $pdo->prepare("UPDATE resilience_library_text_documents SET index_status='indexed' WHERE id=:id")->execute(['id'=>$document['id']]);
    $pdo->prepare("UPDATE resilience_library_index_outbox SET status='done' WHERE document_id=:id")->execute(['id'=>$document['id']]);
    $second=$service->extractEpub($fileId);
    $count=(int)$pdo->query("SELECT COUNT(*) FROM resilience_library_text_documents WHERE file_id=".$pdo->quote($fileId))->fetchColumn();
    $events=(int)$pdo->query("SELECT COUNT(*) FROM resilience_library_index_outbox WHERE document_id=".$pdo->quote((string)$document['id']))->fetchColumn();
    $state=$pdo->prepare('SELECT index_status FROM resilience_library_text_documents WHERE id=:id');$state->execute(['id'=>$document['id']]);
    $eventState=$pdo->prepare('SELECT status FROM resilience_library_index_outbox WHERE document_id=:id');$eventState->execute(['id'=>$document['id']]);
    if ($second['outbox_events']!==0 || $count!==1 || $events!==1 ||
        $state->fetchColumn()!=='indexed' || $eventState->fetchColumn()!=='done') {
        throw new RuntimeException('Repeated extraction must preserve indexed state and not duplicate indexing events.');
    }

    $pdo->prepare("UPDATE resilience_library_files SET scan_status='infected' WHERE id=:id")->execute(['id'=>$fileId]);
    $pdo->prepare("UPDATE resilience_library_index_outbox SET status='failed',last_error='test fixture revoked scan status' WHERE document_id IN (SELECT id FROM resilience_library_text_documents WHERE file_id=:file)")->execute(['file'=>$fileId]);
    try { $service->extractEpub($fileId); throw new RuntimeException('Infected files must never be extracted.'); }
    catch (RuntimeException $e) { if ($e->getMessage()==='Infected files must never be extracted.') { throw $e; } }
}
