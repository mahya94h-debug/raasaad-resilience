<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\CaptureWorker;
use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\ControlPlaneClient;
use Raasaad\Resilience\SafeHttpFetcher;

try {
    $baseUrl = getenv('RESILIENCE_CONTROL_PLANE_URL') ?: '';
    $workerToken = getenv('RESILIENCE_WORKER_TOKEN') ?: '';
    $objectRoot = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
    if ($baseUrl === '' || $workerToken === '' || $objectRoot === '') {
        throw new RuntimeException('RESILIENCE_CONTROL_PLANE_URL, RESILIENCE_WORKER_TOKEN and RESILIENCE_OBJECT_STORE_ROOT are required.');
    }

    $client = new ControlPlaneClient($baseUrl, $workerToken);
    $fetcher = new SafeHttpFetcher();
    $store = new ContentAddressedFilesystemStore($objectRoot);
    $worker = new CaptureWorker(
        static fn (): array => $client->claim(),
        static fn (string $host, string $path): array => $fetcher->fetch($host, $path),
        static fn (string $id, string $token, string $sha): array => $client->complete($id, $token, $sha),
        static fn (string $id, string $token, string $error): array => $client->fail($id, $token, $error),
        $store
    );
    $result = $worker->runOnce();
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(in_array($result['status'], ['stored','empty','failed'], true) ? 0 : 1);
} catch (Throwable $e) {
    error_log('RaaSaaD capture worker: ' . $e->getMessage());
    fwrite(STDERR, "Capture worker execution failed.\n");
    exit(1);
}
