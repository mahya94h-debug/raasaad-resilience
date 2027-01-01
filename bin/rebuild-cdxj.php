<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\CdxjIndexBuilder;
use Raasaad\Resilience\WarcResponseVerifier;

try {
    $root = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
    $destination = getenv('RESILIENCE_CDXJ_INDEX_PATH') ?: '';
    if ($root === '' || $destination === '') {
        throw new RuntimeException('RESILIENCE_OBJECT_STORE_ROOT and RESILIENCE_CDXJ_INDEX_PATH are required.');
    }
    $chunkSize = 5000;
    foreach (array_slice($argv, 1) as $argument) {
        if (str_starts_with($argument, '--chunk-size=')) {
            $value = filter_var(substr($argument, 13), FILTER_VALIDATE_INT);
            if ($value === false || $value < 1 || $value > 50000) {
                throw new InvalidArgumentException('Chunk size must be between 1 and 50000.');
            }
            $chunkSize = $value;
        } else {
            throw new InvalidArgumentException('Unknown argument.');
        }
    }
    $store = new ContentAddressedFilesystemStore($root, true);
    $builder = new CdxjIndexBuilder($store, new WarcResponseVerifier());
    $result = $builder->rebuild($destination, $chunkSize);
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(0);
} catch (Throwable $e) {
    error_log('RaaSaaD CDXJ rebuild: ' . $e->getMessage());
    fwrite(STDERR, "CDXJ rebuild failed; the previous published index was preserved.\n");
    exit(1);
}
