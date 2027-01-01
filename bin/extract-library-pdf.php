<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\LibraryPdfTextPersistenceService;
use Raasaad\Resilience\PdfTextExtractor;

try {
    $fileId=$argv[1] ?? '';
    $dsn=getenv('RESILIENCE_DB_DSN') ?: '';
    $dbUser=getenv('RESILIENCE_DB_USER') ?: null;
    $dbPassword=getenv('RESILIENCE_DB_PASSWORD') ?: null;
    $objectRoot=getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
    $workRoot=getenv('RESILIENCE_PDF_WORK_ROOT') ?: '';
    $pdftotext=getenv('RESILIENCE_PDFTOTEXT_BIN') ?: '/usr/bin/pdftotext';
    $prlimit=getenv('RESILIENCE_PRLIMIT_BIN') ?: '/usr/bin/prlimit';
    $timeout=filter_var(getenv('RESILIENCE_PDF_WALL_SECONDS') ?: '45',FILTER_VALIDATE_INT);
    $cpu=filter_var(getenv('RESILIENCE_PDF_CPU_SECONDS') ?: '30',FILTER_VALIDATE_INT);
    $memory=filter_var(getenv('RESILIENCE_PDF_MEMORY_BYTES') ?: '536870912',FILTER_VALIDATE_INT);
    $output=filter_var(getenv('RESILIENCE_PDF_MAX_OUTPUT_BYTES') ?: '20971520',FILTER_VALIDATE_INT);
    if(!preg_match('/^[0-9a-f-]{36}$/iD',$fileId) || $dsn==='' || $objectRoot==='' || $workRoot==='' ||
        $timeout===false || $cpu===false || $memory===false || $output===false){
        throw new RuntimeException('A valid file UUID and complete PDF extraction environment are required.');
    }
    // Migrations are always applied separately by the reviewed operator process.
    $db=new PDO($dsn,$dbUser,$dbPassword,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $store=new ContentAddressedFilesystemStore($objectRoot,true);
    $extractor=new PdfTextExtractor($pdftotext,$prlimit,$timeout,$cpu,$memory,$output);
    $service=new LibraryPdfTextPersistenceService($db,$store,$extractor,$workRoot);
    $result=$service->extractPdf($fileId);
    fwrite(STDOUT,json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL);
}catch(Throwable $e){
    error_log('RaaSaaD library PDF extraction: '.$e->getMessage());
    fwrite(STDERR,"PDF extraction failed closed; no public text was created.\n");
    exit(1);
}
