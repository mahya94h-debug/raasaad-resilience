<?php

declare(strict_types=1);

use Raasaad\Resilience\CaptureWorker;
use Raasaad\Resilience\ContentAddressedFilesystemStore;

function captureWorkerTests(): void
{
    $root = sys_get_temp_dir() . '/raasaad-worker-test-' . bin2hex(random_bytes(6));
    $store = new ContentAddressedFilesystemStore($root);
    $claimCalls = 0;
    $completed = [];
    $failed = [];
    $worker = new CaptureWorker(
        static function () use (&$claimCalls): array {
            $claimCalls++;
            return ['status'=>200,'body'=>[
                'id'=>'11111111-1111-4111-8111-111111111111',
                'host'=>'example.org','path'=>'/public','leaseToken'=>str_repeat('a',64),
            ]];
        },
        static fn (string $host, string $path): array => [
            'status'=>200,'headers'=>['content-type'=>'text/html'],'body'=>'<html>ok</html>','finalUrl'=>'https://example.org/public',
        ],
        static function (string $id, string $token, string $sha) use (&$completed): array {
            $completed[] = [$id,$token,$sha];
            return ['status'=>200,'body'=>['status'=>'stored']];
        },
        static function (string $id, string $token, string $error) use (&$failed): array {
            $failed[] = [$id,$token,$error];
            return ['status'=>200,'body'=>['status'=>'failed']];
        },
        $store
    );
    $result = $worker->runOnce();
    $storedSha = $completed[0][2] ?? '';
    $storedStream = $store->open($storedSha);
    $storedBytes = stream_get_contents($storedStream);
    fclose($storedStream);
    if ($result['status'] !== 'stored' || $result['sha256'] !== $storedSha ||
        $result['bytes'] !== strlen($storedBytes) || count($completed) !== 1 ||
        !$store->verify($storedSha) || !str_starts_with($storedBytes, "WARC/1.1\\r\\n") ||
        !str_contains($storedBytes, '<html>ok</html>') || $failed !== []) {
        throw new RuntimeException('worker must fetch, content-address, and acknowledge a successful WARC capture');
    }

    $failureWorker = new CaptureWorker(
        static fn (): array => ['status'=>200,'body'=>[
            'id'=>'22222222-2222-4222-8222-222222222222',
            'host'=>'example.org','path'=>'/private','leaseToken'=>str_repeat('b',64),
        ]],
        static function (): array { throw new RuntimeException('network failure'); },
        static fn (): array => ['status'=>200,'body'=>[]],
        static function (string $id, string $token, string $error) use (&$failed): array {
            $failed[] = [$id,$token,$error];
            return ['status'=>200,'body'=>['status'=>'queued']];
        },
        $store
    );
    $failure = $failureWorker->runOnce();
    if ($failure['status'] !== 'failed' || count($failed) !== 1 || $failed[0][2] !== 'fetch_failed') {
        throw new RuntimeException('worker must report fetch failures through the lease failure endpoint');
    }

    $emptyWorker = new CaptureWorker(
        static fn (): array => ['status'=>204,'body'=>[]],
        static fn (): array => throw new RuntimeException('fetch must not run'),
        static fn (): array => ['status'=>200,'body'=>[]],
        static fn (): array => ['status'=>200,'body'=>[]],
        $store
    );
    if ($emptyWorker->runOnce()['status'] !== 'empty' || $claimCalls !== 1) {
        throw new RuntimeException('worker must exit cleanly when no capture lease is available');
    }

    $objects = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($objects as $object) {
        $object->isDir() ? rmdir($object->getPathname()) : unlink($object->getPathname());
    }
    rmdir($root);
}
