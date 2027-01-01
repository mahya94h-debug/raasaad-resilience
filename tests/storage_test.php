<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\ContentAddressedFilesystemStore;

function storageCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$root = sys_get_temp_dir() . '/raasaad-resilience-store-' . bin2hex(random_bytes(8));
$store = new ContentAddressedFilesystemStore($root);
try {
    $payload = str_repeat("RaaSaaD resilience archive\n", 4096);
    $input = fopen('php://temp', 'w+b');
    fwrite($input, $payload);
    rewind($input);
    $first = $store->putStream($input, strlen($payload));
    fclose($input);

    storageCheck($first['sha256'] === hash('sha256', $payload), 'stored digest must match SHA-256');
    storageCheck($first['bytes'] === strlen($payload), 'stored byte count must be exact');
    storageCheck($first['created'] === true, 'first write must create an immutable object');
    storageCheck($store->verify($first['sha256']), 'new object must pass integrity verification');
    $objectPath = $root . '/' . substr($first['sha256'], 0, 2) . '/' . $first['sha256'];
    storageCheck((fileperms($objectPath) & 0777) === 0640, 'published objects must be group-readable but not world-readable');
    storageCheck((fileperms(dirname($objectPath)) & 0777) === 0750, 'object shards must be traversable by the read-only auditor only');

    $again = fopen('php://temp', 'w+b');
    fwrite($again, $payload);
    rewind($again);
    $second = $store->putStream($again, strlen($payload));
    fclose($again);
    storageCheck($second['created'] === false && $second['sha256'] === $first['sha256'], 'duplicate content must deduplicate');

    $read = $store->open($first['sha256']);
    $roundTrip = stream_get_contents($read);
    fclose($read);
    storageCheck($roundTrip === $payload, 'read-back content must match original bytes');

    $healthyAudit = $store->audit();
    storageCheck($healthyAudit['objects'] === 1 && $healthyAudit['verified'] === 1 &&
        $healthyAudit['corrupt'] === 0 && $healthyAudit['unexpected'] === 0,
        'healthy object store audit must verify every object');

    $tooLarge = fopen('php://temp', 'w+b');
    fwrite($tooLarge, '12345');
    rewind($tooLarge);
    try {
        $store->putStream($tooLarge, 4);
        throw new RuntimeException('oversized input should be rejected');
    } catch (RuntimeException $e) {
        storageCheck(str_contains($e->getMessage(), 'size limit'), 'oversize rejection must be explicit');
    } finally {
        fclose($tooLarge);
    }

    $objectPath = $root . '/' . substr($first['sha256'], 0, 2) . '/' . $first['sha256'];
    file_put_contents($objectPath, 'tampered');
    storageCheck(!$store->verify($first['sha256']), 'tampered object must fail direct verification');
    file_put_contents($root . '/unexpected.txt', 'unexpected');
    $badAudit = $store->audit();
    storageCheck($badAudit['corrupt'] === 1 && $badAudit['unexpected'] === 1,
        'audit must report corrupted objects and unexpected root entries without deleting them');

    foreach (['../escape', str_repeat('a', 64), strtoupper(str_repeat('a', 64))] as $invalid) {
        storageCheck(!$store->verify($invalid), 'invalid digest must not resolve to an object path');
    }

    echo "Content-addressed storage tests passed.\n";
} finally {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($root);
}
