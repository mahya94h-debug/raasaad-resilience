<?php

declare(strict_types=1);

use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\LibraryPdfTextPersistenceService;
use Raasaad\Resilience\PdfOcrExtractor;
use Raasaad\Resilience\SandboxedProcessRunner;

function libraryPdfOcrTests(PDO $pdo): void
{
    $item=$pdo->query("SELECT id FROM resilience_library_items WHERE status='approved' ORDER BY created_at LIMIT 1")->fetchColumn();
    if(!$item){throw new RuntimeException('PDF OCR test requires an approved catalog item.');}
    $root=sys_get_temp_dir().'/raasaad-pdf-ocr-'.bin2hex(random_bytes(5));
    $work=$root.'/work';
    if(!mkdir($work,0700,true)){throw new RuntimeException('Cannot create OCR workspace.');}
    $chunk=static function(string $type,string $data): string {
        return pack('N',strlen($data)).$type.$data.pack('N',crc32($type.$data));
    };
    $png="\x89PNG\r\n\x1a\n"
        .$chunk('IHDR',pack('NNC5',1,1,8,2,0,0,0))
        .$chunk('IDAT',gzcompress("\x00\x00\x00\x00"))
        .$chunk('IEND','');

    $page=0;
    $runner=static function(array $command,string $directory,array $limits) use (&$page,$png): array {
        $binary=basename($command[0]);
        if($binary==='pdftotext'){return ['stdout'=>'','stderr'=>'','exit_code'=>0];}
        if($binary==='pdfinfo'){
            return ['stdout'=>"Title: OCR fixture\nPages: 2\n",'stderr'=>'','exit_code'=>0];
        }
        if($binary==='pdftoppm'){
            if($limits['max_file_bytes']>20971520){throw new RuntimeException('Raster output limit was not applied.');}
            $prefix=(string)end($command);
            file_put_contents($prefix.'.png',$png);
            return ['stdout'=>'','stderr'=>'','exit_code'=>0];
        }
        if($binary==='tesseract'){
            $page++;
            if($limits['max_output_bytes']!==2097152){throw new RuntimeException('OCR output ceiling was not applied.');}
            return ['stdout'=>$page===1?'متن فارسی اسکن‌شده':'English scanned page','stderr'=>'','exit_code'=>0];
        }
        throw new RuntimeException('Unexpected executable in OCR pipeline.');
    };
    $extractor=new PdfOcrExtractor(languages:'fas+eng',maxPages:2,maxTotalWallSeconds:60,commandRunner:$runner);
    $pdf=$work.'/source.pdf';
    file_put_contents($pdf,"%PDF-1.7\n%%EOF");
    $result=$extractor->extract($pdf,$work);
    if($result['pages']!==2 || $result['total_characters']<10 || count($result['documents'])!==2 ||
        !str_starts_with($extractor->version(),'tesseract-ocr-v1-')){
        throw new RuntimeException('OCR must return bounded, page-provenanced text and a configuration-specific version.');
    }
    if($result['documents'][0]['path']!=='page:1' || $result['documents'][1]['path']!=='page:2'){
        throw new RuntimeException('OCR page provenance must be stable and ordered.');
    }
    $images=glob($work.'/ocr-*.png') ?: [];
    if($images!==[]){throw new RuntimeException('Temporary raster pages must be removed after OCR.');}

    $store=new ContentAddressedFilesystemStore($root.'/objects');
    $stream=fopen('php://temp','w+b');fwrite($stream,"%PDF-1.7\nOCR persistence fixture\n%%EOF");rewind($stream);
    $object=$store->putStream($stream,1048576);fclose($stream);
    $fileId=testLibraryUuid();$now=gmdate('c');
    $pdo->prepare("INSERT INTO resilience_library_files (id,item_id,sha256,byte_size,media_type,original_filename,scan_status,scanner_engine,scanner_version,scanned_at,created_at) VALUES (:id,:item,:sha,:bytes,'application/pdf','ocr-fixture.pdf','clean','test-av','1.0',:now,:now)")
        ->execute(['id'=>$fileId,'item'=>$item,'sha'=>$object['sha256'],'bytes'=>$object['bytes'],'now'=>$now]);
    $persistRunner=static function(array $command,string $directory,array $limits) use ($png): array {
        $binary=basename($command[0]);
        if($binary==='pdftotext'){return ['stdout'=>'','stderr'=>'','exit_code'=>0];}
        if($binary==='pdfinfo'){return ['stdout'=>"Pages: 2\n",'stderr'=>'','exit_code'=>0];}
        if($binary==='pdftoppm'){file_put_contents((string)end($command).'.png',$png);return ['stdout'=>'','stderr'=>'','exit_code'=>0];}
        if($binary==='tesseract'){return ['stdout'=>'OCR persisted text','stderr'=>'','exit_code'=>0];}
        throw new RuntimeException('Unexpected persistence OCR command.');
    };
    $persistExtractor=new PdfOcrExtractor(languages:'fas+eng',maxPages:2,maxTotalWallSeconds:60,commandRunner:$persistRunner);
    $service=new LibraryPdfTextPersistenceService($pdo,$store,$persistExtractor,$root.'/persist-work');
    $persisted=$service->extractPdf($fileId);
    if($persisted['documents']!==2 || $persisted['outbox_events']!==2 ||
        $persisted['extractor_version']!==$persistExtractor->version()){
        throw new RuntimeException('OCR output must use the shared rights-gated text persistence and index outbox.');
    }

    $renderCalled=false;
    $tooMany=new PdfOcrExtractor(maxPages:1,maxTotalWallSeconds:60,commandRunner:static function(array $command) use (&$renderCalled): array {
        if(basename($command[0])==='pdftotext'){return ['stdout'=>'','stderr'=>'','exit_code'=>0];}
        if(basename($command[0])==='pdfinfo'){return ['stdout'=>"Pages: 2\n",'stderr'=>'','exit_code'=>0];}
        $renderCalled=true;return ['stdout'=>'','stderr'=>'','exit_code'=>0];
    });
    $blocked=false;
    try{$tooMany->extract($pdf,$work);}catch(RuntimeException){$blocked=true;}
    if(!$blocked || $renderCalled){throw new RuntimeException('OCR page-count ceiling must be enforced before rasterization.');}

    $rasterCalled=false;
    $textLayerGuard=new PdfOcrExtractor(commandRunner:static function(array $command) use (&$rasterCalled): array {
        if(basename($command[0])==='pdftotext'){return ['stdout'=>'Existing searchable PDF text','stderr'=>'','exit_code'=>0];}
        $rasterCalled=true;return ['stdout'=>"Pages: 1\n",'stderr'=>'','exit_code'=>0];
    });
    $textLayerBlocked=false;
    try{$textLayerGuard->extract($pdf,$work);}catch(RuntimeException){$textLayerBlocked=true;}
    if(!$textLayerBlocked || $rasterCalled){
        throw new RuntimeException('OCR fallback must refuse PDFs that already contain a searchable text layer.');
    }

    // Exercise the real process wrapper: shell metacharacters must remain literal.
    $processRunner=new SandboxedProcessRunner('/usr/bin/prlimit');
    $marker=$root.'/shell-command-must-not-run';
    $literal=';touch '.$marker;
    $processResult=$processRunner->run(['/usr/bin/printf',$literal],$work,[
        'wall_seconds'=>3,'cpu_seconds'=>2,'memory_bytes'=>134217728,
        'max_output_bytes'=>1024,'max_file_bytes'=>1024,
    ]);
    if($processResult['exit_code']!==0 || $processResult['stdout']!==$literal || file_exists($marker)){
        throw new RuntimeException('Sandboxed process runner must never interpret arguments through a shell.');
    }
    $timeoutBlocked=false;
    try{
        $processRunner->run(['/usr/bin/sleep','2'],$work,[
            'wall_seconds'=>1,'cpu_seconds'=>1,'memory_bytes'=>134217728,
            'max_output_bytes'=>1024,'max_file_bytes'=>1024,
        ]);
    }catch(RuntimeException){$timeoutBlocked=true;}
    if(!$timeoutBlocked){throw new RuntimeException('Sandboxed process runner must enforce wall-clock timeouts.');}
}
