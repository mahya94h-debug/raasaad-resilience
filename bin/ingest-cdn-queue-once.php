<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\App;
use Raasaad\Resilience\CdnArtifactIngestionQueueService;
use Raasaad\Resilience\CdnArtifactIngestionService;
use Raasaad\Resilience\CdnArtifactIngestionWorker;
use Raasaad\Resilience\ClamAvScanner;
use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\SafeHttpFetcher;

try {
    $limit = 2;
    foreach (array_slice($argv, 1) as $argument) {
        if (!str_starts_with($argument, '--limit=')) {
            throw new InvalidArgumentException('Only --limit is supported.');
        }
        $value = filter_var(substr($argument, 8), FILTER_VALIDATE_INT);
        if ($value === false || $value < 1 || $value > 10) {
            throw new InvalidArgumentException('Limit must be between 1 and 10.');
        }
        $limit = $value;
    }
    $objectRoot = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
    $quarantineRoot = getenv('RESILIENCE_CDN_QUARANTINE_ROOT') ?: '';
    $scannerEndpoint = getenv('RESILIENCE_CLAMAV_ENDPOINT') ?: 'unix:///run/clamav/clamd.ctl';
    $owner = getenv('RESILIENCE_CDN_WORKER_ID') ?: 'cdn-ingest-' . gethostname();
    if ($objectRoot === '' || $quarantineRoot === '') {
        throw new RuntimeException('Private object and quarantine roots are required.');
    }
    $db = App::connect()->database();
    $scanner = new ClamAvScanner($scannerEndpoint);
    $ingestion = new CdnArtifactIngestionService(
        $db,new SafeHttpFetcher(),new ContentAddressedFilesystemStore($objectRoot),
        $quarantineRoot,static fn (string $path): array => $scanner->scan($path)
    );
    $worker = new CdnArtifactIngestionWorker(
        new CdnArtifactIngestionQueueService($db),
        static fn (string $artifactId): array => $ingestion->ingest($artifactId),
        $owner
    );
    $results = [];
    $failed = false;
    for ($i=0; $i<$limit; $i++) {
        $result = $worker->runOnce();
        $results[] = $result;
        if ($result['status'] === 'empty') { break; }
        if ($result['status'] !== 'stored') { $failed = true; }
    }
    fwrite(STDOUT,json_encode(['processed'=>count(array_filter($results,static fn(array $r):bool=>$r['status']!=='empty')),'results'=>$results],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL);
    exit($failed ? 1 : 0);
} catch (Throwable $e) {
    error_log('RaaSaaD CDN queue worker: ' . $e->getMessage());
    fwrite(STDERR,"CDN ingestion queue worker failed closed.\n");
    exit(1);
}
