<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\\Resilience\\App;
use Raasaad\\Resilience\\NpmPackageMetadataConnector;
use Raasaad\\Resilience\\NpmPackageMetadataSyncService;
use Raasaad\\Resilience\\SafeHttpFetcher;

try {
    $limit = 10;
    foreach (array_slice($argv, 1) as $argument) {
        if (!str_starts_with($argument, '--limit=')) { throw new InvalidArgumentException('Unknown argument.'); }
        $value = filter_var(substr($argument, 8), FILTER_VALIDATE_INT);
        if ($value === false || $value < 1 || $value > 100) { throw new InvalidArgumentException('Limit must be between 1 and 100.'); }
        $limit = $value;
    }
    $app = App::connect();
    $service = new NpmPackageMetadataSyncService(
        $app->database(),
        new NpmPackageMetadataConnector(new SafeHttpFetcher())
    );
    fwrite(STDOUT, json_encode($service->syncBatch($limit), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL);
} catch (Throwable $e) {
    error_log('RaaSaaD npm metadata sync: ' . $e->getMessage());
    fwrite(STDERR, "npm metadata synchronization failed; package queue retained for retry.\n");
    exit(1);
}
