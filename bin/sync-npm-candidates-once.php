<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\\Resilience\\App;
use Raasaad\\Resilience\\NpmTarballCandidateService;

try {
    $limit=10;
    foreach (array_slice($argv,1) as $argument) {
        if (!str_starts_with($argument,'--limit=')) { throw new InvalidArgumentException('Unknown argument.'); }
        $value=filter_var(substr($argument,8),FILTER_VALIDATE_INT);
        if ($value===false || $value<1 || $value>100) { throw new InvalidArgumentException('Limit must be between 1 and 100.'); }
        $limit=$value;
    }
    $app=App::connect();
    $service=new NpmTarballCandidateService($app->database());
    fwrite(STDOUT,json_encode($service->syncBatch($limit),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL);
} catch (Throwable $e) {
    error_log('RaaSaaD npm candidate sync: '.$e->getMessage());
    fwrite(STDERR,"npm candidate synchronization failed; metadata snapshots were retained.\n");
    exit(1);
}
