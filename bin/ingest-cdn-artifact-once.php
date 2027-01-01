<?php

declare(strict_types=1);

use Raasaad\Resilience\App;
use Raasaad\Resilience\ClamAvScanner;
use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\CdnArtifactIngestionService;
use Raasaad\Resilience\SafeHttpFetcher;

require dirname(__DIR__) . '/bootstrap.php';


use Raasaad\Resilience\App;
use Raasaad\Resilience\ClamAvScanner;
use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\CdnArtifactIngestionService;
use Raasaad\Resilience\SafeHttpFetcher;

try {
    $artifactId = getenv('RESILIENCE_CDN_ARTIFACT_ID') ?: '';
    $objectRoot = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
    $quarantineRoot = getenv('RESILIENCE_CDN_QUARANTINE_ROOT') ?: '';
    $scannerEndpoint = getenv('RESILIENCE_CLAMAV_ENDPOINT') ?: 'unix:///run/clamav/clamd.ctl';
    $maxBytes = filter_var(getenv('RESILIENCE_CDN_MAX_ARTIFACT_BYTES') ?: '10485760',FILTER_VALIDATE_INT);
    if ($artifactId === '' || $objectRoot === '' || $quarantineRoot === '' ||
        $maxBytes === false || $maxBytes < 1024 || $maxBytes > 10485760) {
        throw new RuntimeException('Artifact ID, private object/quarantine roots and valid byte limit are required.');
    }
    $db = App::connect()->database();
    $scanner = new ClamAvScanner($scannerEndpoint);
    $service = new CdnArtifactIngestionService(
        $db,
        new SafeHttpFetcher(),
        new ContentAddressedFilesystemStore($objectRoot),
        $quarantineRoot,
        static fn (string $path): array => $scanner->scan($path),
        $maxBytes
    );
    $result = $service->ingest($artifactId);
    fwrite(STDOUT,json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL);
} catch (Throwable $e) {
    error_log('RaaSaaD CDN artifact ingestion: '.$e->getMessage());
    fwrite(STDERR,"CDN artifact ingestion failed; no public delivery was performed.\n");
    exit(1);
}
