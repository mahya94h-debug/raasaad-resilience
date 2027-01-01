<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\WarcResponseRestorer;
use Raasaad\Resilience\WarcResponseVerifier;

try {
    $root = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
    $staging = getenv('RESILIENCE_RESTORE_STAGING_ROOT') ?: '';
    if ($root === '' || $staging === '' || count($argv) !== 2) {
        throw new RuntimeException('Object-store root, restore staging root and one object digest are required.');
    }
    $restorer = new WarcResponseRestorer(
        new ContentAddressedFilesystemStore($root, true),
        new WarcResponseVerifier()
    );
    $result = $restorer->restore($argv[1], $staging);
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(0);
} catch (Throwable $e) {
    error_log('RaaSaaD WARC restore: ' . $e->getMessage());
    fwrite(STDERR, "WARC restore failed; no public content was created.\n");
    exit(1);
}
