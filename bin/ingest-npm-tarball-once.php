<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\\Resilience\\App;
use Raasaad\\Resilience\\ClamAvScanner;
use Raasaad\\Resilience\\ContentAddressedFilesystemStore;
use Raasaad\\Resilience\\NpmTarballIngestionService;
use Raasaad\\Resilience\\NpmTarballValidator;
use Raasaad\\Resilience\\SafeHttpStreamFetcher;

try {
    $artifactId = '';
    foreach (array_slice($argv, 1) as $argument) {
        if (!str_starts_with($argument, '--artifact-id=')) {
            throw new InvalidArgumentException('Only --artifact-id is supported.');
        }
        $artifactId = substr($argument, 14);
    }
    $objectRoot = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
    $quarantineRoot = getenv('RESILIENCE_NPM_QUARANTINE_ROOT') ?: '';
    $scannerEndpoint = getenv('RESILIENCE_CLAMAV_ENDPOINT') ?: 'unix:///run/clamav/clamd.ctl';
    $maxBytes = filter_var(getenv('RESILIENCE_NPM_MAX_TARBALL_BYTES') ?: '104857600', FILTER_VALIDATE_INT);
    if (!preg_match('/^[0-9a-f-]{36}$/iD', $artifactId) || $objectRoot === '' ||
        $quarantineRoot === '' || $maxBytes === false || $maxBytes < 1024 || $maxBytes > 104857600) {
        throw new RuntimeException('A valid approved artifact ID, private roots and a maximum 100 MiB limit are required.');
    }

    $db = App::connect()->database();
    $scanner = new ClamAvScanner($scannerEndpoint);
    $service = new NpmTarballIngestionService(
        $db,
        new SafeHttpStreamFetcher(),
        new NpmTarballValidator(),
        new ContentAddressedFilesystemStore($objectRoot),
        $quarantineRoot,
        static fn (string $path): array => $scanner->scan($path),
        $maxBytes
    );
    $result = $service->ingest($artifactId);
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL);
} catch (Throwable $e) {
    error_log('RaaSaaD npm tarball ingestion: ' . $e->getMessage());
    fwrite(STDERR, "npm tarball ingestion failed closed; no public delivery was performed.\n");
    exit(1);
}
