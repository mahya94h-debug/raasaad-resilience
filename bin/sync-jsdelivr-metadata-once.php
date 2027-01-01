<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\App;
use Raasaad\Resilience\JsDelivrDataConnector;
use Raasaad\Resilience\JsDelivrMetadataSyncService;
use Raasaad\Resilience\SafeHttpFetcher;

try {
    $limit=5;
    foreach(array_slice($argv,1) as $argument) {
        if(!str_starts_with($argument,'--limit=')) throw new InvalidArgumentException('Only --limit is supported.');
        $value=filter_var(substr($argument,8),FILTER_VALIDATE_INT);
        if($value===false || $value<1 || $value>20) throw new InvalidArgumentException('Limit must be between 1 and 20.');
        $limit=$value;
    }
    $db=App::connect()->database();
    $service=new JsDelivrMetadataSyncService($db,new JsDelivrDataConnector(new SafeHttpFetcher()));
    fwrite(STDOUT,json_encode($service->syncBatch($limit),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL);
} catch(Throwable $e) {
    error_log('RaaSaaD jsDelivr metadata sync: '.$e->getMessage());
    fwrite(STDERR,"jsDelivr metadata synchronization failed closed; no package bytes were downloaded.\n");
    exit(1);
}
