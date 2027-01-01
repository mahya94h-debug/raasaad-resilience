<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\WarcResponseRestorer;
use Raasaad\Resilience\WarcResponseVerifier;
use Raasaad\Resilience\WarcResponseWriter;

function restoreCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$storeRoot = sys_get_temp_dir() . '/raasaad-restore-store-' . bin2hex(random_bytes(8));
$stagingRoot = sys_get_temp_dir() . '/raasaad-restore-stage-' . bin2hex(random_bytes(8));
mkdir($stagingRoot, 0700);
$store = new ContentAddressedFilesystemStore($storeRoot);
try {
    $payload = "\x00private restore payload\n\xff";
    $record = (new WarcResponseWriter())->encode(
        'https://example.org/archive/restore-test',
        200,
        ['content-type'=>'application/octet-stream'],
        $payload
    );
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, $record);
    rewind($stream);
    $object = $store->putStream($stream, strlen($record));
    fclose($stream);

    $restorer = new WarcResponseRestorer(
        new ContentAddressedFilesystemStore($storeRoot, true),
        new WarcResponseVerifier()
    );
    $result = $restorer->restore($object['sha256'], $stagingRoot);
    $payloadPath = $result['path'] . '/payload.bin';
    $manifestPath = $result['path'] . '/manifest.json';
    restoreCheck(file_get_contents($payloadPath) === $payload, 'restored payload must be byte-identical');
    restoreCheck((fileperms($payloadPath) & 0777) === 0600, 'restored payload must be private');
    restoreCheck((fileperms($manifestPath) & 0777) === 0600, 'restore manifest must be private');
    $manifest = json_decode((string)file_get_contents($manifestPath), true, 16, JSON_THROW_ON_ERROR);
    restoreCheck($manifest['objectSha256'] === $object['sha256'], 'manifest must bind to the WARC object');
    restoreCheck($manifest['payloadSha256'] === hash('sha256', $payload), 'manifest must verify restored payload');
    restoreCheck($manifest['targetUri'] === 'https://example.org/archive/restore-test', 'manifest must preserve source provenance');

    try {
        $restorer->restore('../invalid', $stagingRoot);
        throw new RuntimeException('invalid object digest must be rejected');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'invalid object digest must be rejected') {
            throw $e;
        }
    }

    $invalidStream = fopen('php://temp', 'w+b');
    fwrite($invalidStream, 'not a WARC record');
    rewind($invalidStream);
    $invalidObject = $store->putStream($invalidStream, 128);
    fclose($invalidStream);
    $before = glob($stagingRoot . '/restore-*') ?: [];
    try {
        $restorer->restore($invalidObject['sha256'], $stagingRoot);
        throw new RuntimeException('invalid WARC object must not be restored');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'invalid WARC object must not be restored') {
            throw $e;
        }
    }
    $after = glob($stagingRoot . '/restore-*') ?: [];
    restoreCheck(count($after) === count($before), 'failed restore must not publish a partial bundle');
    echo "WARC restore tests passed.\n";
} finally {
    if (is_dir($storeRoot)) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($storeRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($storeRoot);
    }
    if (is_dir($stagingRoot)) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stagingRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($stagingRoot);
    }
}
