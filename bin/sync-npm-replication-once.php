<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\\Resilience\\App;
use Raasaad\\Resilience\\NpmReplicationConnector;
use Raasaad\\Resilience\\NpmReplicationSyncService;
use Raasaad\\Resilience\\SafeHttpFetcher;

try {
    $limit = 1000;
    foreach (array_slice($argv, 1) as $argument) {
        if (!str_starts_with($argument, '--limit=')) {
            throw new InvalidArgumentException('Unknown argument.');
        }
        $value = filter_var(substr($argument, 8), FILTER_VALIDATE_INT);
        if ($value === false || $value < 1 || $value > 10000) {
            throw new InvalidArgumentException('Limit must be between 1 and 10000.');
        }
        $limit = $value;
    }

    $app = App::connect();
    $service = new NpmReplicationSyncService(
        $app->database(),
        new NpmReplicationConnector(new SafeHttpFetcher())
    );
    $result = $service->syncBatch($limit);
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(0);
} catch (Throwable $e) {
    error_log('RaaSaaD npm replication sync: ' . $e->getMessage());
    fwrite(STDERR, "npm replication synchronization failed; checkpoint retained.\n");
    exit(1);
}
