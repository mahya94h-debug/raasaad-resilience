<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\App;
use Raasaad\Resilience\CdnjsCatalogConnector;
use Raasaad\Resilience\CdnjsCatalogSyncService;
use Raasaad\Resilience\SafeHttpFetcher;

try {
    $library=null;$version=null;
    foreach(array_slice($argv,1) as $argument) {
        if(str_starts_with($argument,'--library=')) {$library=substr($argument,10);continue;}
        if(str_starts_with($argument,'--version=')) {$version=substr($argument,10);continue;}
        throw new InvalidArgumentException('Unknown argument.');
    }
    if(!is_string($library)||!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,199}$/D',$library)||
        !is_string($version)||!preg_match('/^[0-9][A-Za-z0-9.+_-]{0,159}$/D',$version)) {
        throw new InvalidArgumentException(
            'Usage: php bin/sync-cdnjs-version-once.php --library=jquery --version=1.12.4'
        );
    }
    $app=App::connect();
    $service=new CdnjsCatalogSyncService($app->database(),new CdnjsCatalogConnector(new SafeHttpFetcher()));
    $result=$service->syncLibrary($library,1,$version);
    fwrite(STDOUT,json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL);
    exit(0);
} catch(Throwable $e) {
    error_log('RaaSaaD exact cdnjs version discovery: '.$e->getMessage());
    fwrite(STDERR,"Exact cdnjs version discovery failed; no artifact was approved or downloaded.\n");
    exit(1);
}
