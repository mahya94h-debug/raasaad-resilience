<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\App;
use Raasaad\Resilience\JsdelivrCatalogConnector;
use Raasaad\Resilience\JsdelivrCatalogSyncService;
use Raasaad\Resilience\SafeHttpFetcher;

try {
    $package='';
    $maxVersions=3;
    $maxFiles=50;
    foreach(array_slice($argv,1) as $argument) {
        if(str_starts_with($argument,'--package=')) {
            $package=substr($argument,10);
        } elseif(str_starts_with($argument,'--max-versions=')) {
            $value=filter_var(substr($argument,15),FILTER_VALIDATE_INT);
            if($value===false) { throw new InvalidArgumentException('Invalid --max-versions value.'); }
            $maxVersions=$value;
        } elseif(str_starts_with($argument,'--max-files=')) {
            $value=filter_var(substr($argument,12),FILTER_VALIDATE_INT);
            if($value===false) { throw new InvalidArgumentException('Invalid --max-files value.'); }
            $maxFiles=$value;
        } else {
            throw new InvalidArgumentException('Only --package, --max-versions and --max-files are supported.');
        }
    }
    if($package==='') { throw new InvalidArgumentException('--package is required.'); }
    $db=App::connect()->database();
    $connector=new JsdelivrCatalogConnector(new SafeHttpFetcher());
    $service=new JsdelivrCatalogSyncService($db,$connector);
    $result=$service->syncPackage($package,$maxVersions,$maxFiles);
    fwrite(STDOUT,json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL);
} catch(Throwable $e) {
    error_log('RaaSaaD jsDelivr catalog sync: '.$e->getMessage());
    fwrite(STDERR,'jsDelivr package discovery failed closed. '.$e->getMessage().PHP_EOL);
    exit(1);
}
