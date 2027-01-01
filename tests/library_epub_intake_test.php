<?php

declare(strict_types=1);

use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\EpubArchiveValidator;
use Raasaad\Resilience\LibraryEpubIntakeService;
use ZipArchive;

function libraryEpubIntakeTests(PDO $pdo): void
{
    $item = $pdo->query("SELECT id FROM resilience_library_items WHERE status='approved' ORDER BY created_at LIMIT 1")->fetchColumn();
    if (!$item) {
        throw new RuntimeException('EPUB intake fixture requires an approved catalog item.');
    }
    $root = sys_get_temp_dir() . '/raasaad-epub-intake-' . bin2hex(random_bytes(5));
    if (!mkdir($root, 0700, true)) {
        throw new RuntimeException('Cannot create EPUB intake fixture directory.');
    }
    $archive = $root . '/valid.epub';
    $zip = new ZipArchive();
    if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create EPUB intake fixture.');
    }
    $zip->addFromString('mimetype','application/epub+zip');
    $zip->setCompressionName('mimetype',ZipArchive::CM_STORE);
    $zip->addFromString('META-INF/container.xml','<?xml version="1.0"?><container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="OPS/package.opf"/></rootfiles></container>');
    $zip->addFromString('OPS/package.opf','<package><metadata/><manifest/><spine/></package>');
    $zip->close();

    $store = new ContentAddressedFilesystemStore($root . '/objects');
    $validator = new EpubArchiveValidator();
    $calls = 0;
    $clean = new LibraryEpubIntakeService($pdo,$store,$validator,$root . '/quarantine',static function(string $path) use (&$calls): array {
        $calls++;
        if (!is_file($path) || is_link($path)) { throw new RuntimeException('Scanner must receive a quarantined regular file.'); }
        return ['status'=>'clean','engine'=>'test-av','version'=>'1.0'];
    },1048576);
    $input = fopen($archive,'rb');
    $stored = $clean->ingest((string)$item,$input,'book.epub','application/epub+zip');
    fclose($input);
    if ($stored['status'] !== 'scanned_clean_private' || $stored['package_path'] !== 'OPS/package.opf' || $calls !== 1) {
        throw new RuntimeException('Validated and clean EPUB must be stored privately after malware scan.');
    }
    $row = $pdo->prepare('SELECT scan_status,media_type,scanner_engine FROM resilience_library_files WHERE id=:id');
    $row->execute(['id'=>$stored['id']]);
    $record = $row->fetch(PDO::FETCH_ASSOC);
    if (!$record || $record['scan_status'] !== 'clean' || $record['media_type'] !== 'application/epub+zip' || $record['scanner_engine'] !== 'test-av') {
        throw new RuntimeException('EPUB file scan evidence must be persisted.');
    }

    $infected = new LibraryEpubIntakeService($pdo,$store,$validator,$root . '/quarantine',static fn(string $path): array => ['status'=>'infected','engine'=>'test-av','version'=>'1.0'],1048576);
    $input = fopen($archive,'rb');
    try { $infected->ingest((string)$item,$input,'infected.epub','application/epub+zip'); throw new RuntimeException('Infected EPUB must be rejected.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'malware scanning')) { throw $e; } }
    finally { fclose($input); }
    $status = $pdo->query("SELECT scan_status FROM resilience_library_files WHERE original_filename='infected.epub' ORDER BY created_at DESC LIMIT 1")->fetchColumn();
    if ($status !== 'infected') { throw new RuntimeException('Infected EPUB must remain quarantined and be auditable.'); }

    foreach ([['../bad.epub','application/epub+zip'],['bad.zip','application/epub+zip'],['bad.epub','application/octet-stream']] as [$name,$mime]) {
        $input = fopen($archive,'rb');
        try { $clean->ingest((string)$item,$input,$name,$mime); throw new RuntimeException('Unsafe EPUB declaration must be rejected.'); }
        catch (RuntimeException $e) { if ($e->getMessage() === 'Unsafe EPUB declaration must be rejected.') { throw $e; } }
        finally { fclose($input); }
    }
}
