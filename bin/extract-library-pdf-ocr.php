<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\LibraryPdfTextPersistenceService;
use Raasaad\Resilience\PdfOcrExtractor;

try {
    $fileId=$argv[1] ?? '';
    $dsn=getenv('RESILIENCE_DB_DSN') ?: '';
    $dbUser=getenv('RESILIENCE_DB_USER') ?: null;
    $dbPassword=getenv('RESILIENCE_DB_PASSWORD') ?: null;
    $objectRoot=getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
    $workRoot=getenv('RESILIENCE_PDF_WORK_ROOT') ?: '';
    $pdfinfo=getenv('RESILIENCE_PDFINFO_BIN') ?: '/usr/bin/pdfinfo';
    $pdftoppm=getenv('RESILIENCE_PDFTOPPM_BIN') ?: '/usr/bin/pdftoppm';
    $tesseract=getenv('RESILIENCE_TESSERACT_BIN') ?: '/usr/bin/tesseract';
    $pdftotext=getenv('RESILIENCE_PDFTOTEXT_BIN') ?: '/usr/bin/pdftotext';
    $prlimit=getenv('RESILIENCE_PRLIMIT_BIN') ?: '/usr/bin/prlimit';
    $languages=getenv('RESILIENCE_PDF_OCR_LANGUAGES') ?: 'fas+eng';
    $maxPages=filter_var(getenv('RESILIENCE_PDF_OCR_MAX_PAGES') ?: '50',FILTER_VALIDATE_INT);
    $totalWall=filter_var(getenv('RESILIENCE_PDF_OCR_TOTAL_WALL_SECONDS') ?: '3600',FILTER_VALIDATE_INT);
    if(!preg_match('/^[0-9a-f-]{36}$/iD',$fileId) || $dsn==='' || $objectRoot==='' || $workRoot==='' ||
        $maxPages===false || $totalWall===false){
        throw new RuntimeException('A valid file UUID and complete OCR environment are required.');
    }
    // Migrations are applied separately. Language packs must already be installed and verified.
    $db=new PDO($dsn,$dbUser,$dbPassword,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $store=new ContentAddressedFilesystemStore($objectRoot,true);
    $extractor=new PdfOcrExtractor($pdfinfo,$pdftoppm,$tesseract,$pdftotext,$prlimit,$languages,$maxPages,
        4000000,20971520,200000,10000000,$totalWall);
    $service=new LibraryPdfTextPersistenceService($db,$store,$extractor,$workRoot);
    $result=$service->extractPdf($fileId);
    fwrite(STDOUT,json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL);
}catch(Throwable $e){
    error_log('RaaSaaD library PDF OCR: '.$e->getMessage());
    fwrite(STDERR,"PDF OCR failed closed; no public text was created. Verify installed language packs and retry after review.\n");
    exit(1);
}
