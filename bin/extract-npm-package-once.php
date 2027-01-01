<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\App;
use Raasaad\Resilience\ClamAvScanner;
use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\NpmPackageFileExtractionService;
use Raasaad\Resilience\NpmTarballValidator;

try {
    $artifactId=null;
    foreach(array_slice($argv,1) as $argument) {
        if(!str_starts_with($argument,'--artifact-id=')) throw new InvalidArgumentException('Only --artifact-id is supported.');
        if($artifactId!==null) throw new InvalidArgumentException('Duplicate artifact id.');
        $artifactId=substr($argument,14);
    }
    if(!is_string($artifactId) || !preg_match('/^[0-9a-f-]{36}$/iD',$artifactId)) {
        throw new InvalidArgumentException('A valid --artifact-id UUID is required.');
    }
    $objectRoot=getenv('RESILIENCE_OBJECT_STORE_ROOT')?:'';
    $quarantineRoot=getenv('RESILIENCE_NPM_QUARANTINE_ROOT')?:'';
    $scannerEndpoint=getenv('RESILIENCE_CLAMAV_ENDPOINT')?:'unix:///run/clamav/clamd.ctl';
    if($objectRoot==='' || $quarantineRoot==='') throw new RuntimeException('Private object and quarantine roots are required.');
    $db=App::connect()->database();
    $scanner=new ClamAvScanner($scannerEndpoint);
    $service=new NpmPackageFileExtractionService(
        $db,new ContentAddressedFilesystemStore($objectRoot),new NpmTarballValidator(),
        $quarantineRoot,static fn(string $path):array=>$scanner->scan($path)
    );
    fwrite(STDOUT,json_encode($service->extract($artifactId),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL);
} catch(Throwable $e) {
    error_log('RaaSaaD npm package file extraction: '.$e->getMessage());
    fwrite(STDERR,"npm package file extraction failed closed; extracted files remain private and are never published by this command.\n");
    exit(1);
}
