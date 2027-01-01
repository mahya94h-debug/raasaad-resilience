<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\ContentAddressedFilesystemStore;

try {
    $root = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
    if ($root === '') {
        throw new RuntimeException('RESILIENCE_OBJECT_STORE_ROOT is required.');
    }
    $audit = (new ContentAddressedFilesystemStore($root, true))->audit();
    fwrite(STDOUT, json_encode($audit, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(($audit['corrupt'] === 0 && $audit['unexpected'] === 0) ? 0 : 2);
} catch (Throwable $e) {
    error_log('RaaSaaD object-store audit: ' . $e->getMessage());
    fwrite(STDERR, "Object-store audit failed.\n");
    exit(1);
}
