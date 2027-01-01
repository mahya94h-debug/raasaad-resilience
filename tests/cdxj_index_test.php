<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\CdxjIndexBuilder;
use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\WarcResponseVerifier;
use Raasaad\Resilience\WarcResponseWriter;

function cdxCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$root = sys_get_temp_dir() . '/raasaad-cdx-store-' . bin2hex(random_bytes(8));
$indexDir = sys_get_temp_dir() . '/raasaad-cdx-index-' . bin2hex(random_bytes(8));
mkdir($indexDir, 0700);
$store = new ContentAddressedFilesystemStore($root);
try {
    $writer = new WarcResponseWriter();
    foreach ([
        'https://b.example/zeta' => '<b>second</b>',
        'https://a.example/alpha?x=1' => '<b>first</b>',
    ] as $url => $body) {
        $record = $writer->encode($url, 200, ['content-type'=>'text/html'], $body);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $record);
        rewind($stream);
        $store->putStream($stream, strlen($record));
        fclose($stream);
    }

    $indexPath = $indexDir . '/captures.cdxj';
    $builder = new CdxjIndexBuilder(new ContentAddressedFilesystemStore($root, true), new WarcResponseVerifier());
    $result = $builder->rebuild($indexPath, 1);
    cdxCheck($result['records'] === 2, 'index must contain every verified WARC object');
    cdxCheck(is_file($indexPath) && hash_file('sha256', $indexPath) === $result['sha256'], 'published index digest must match');
    $lines = file($indexPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    cdxCheck(is_array($lines) && count($lines) === 2, 'index must have one line per WARC response');
    cdxCheck(str_starts_with($lines[0], 'example,a)') && str_starts_with($lines[1], 'example,b)'), 'CDXJ records must be sorted by SURT URL key');
    $entry = json_decode(substr($lines[0], strpos($lines[0], ' ', strpos($lines[0], ' ') + 1) + 1), true, 16, JSON_THROW_ON_ERROR);
    cdxCheck($entry['offset'] === 0 && $entry['status'] === '200' && isset($entry['filename'], $entry['recordId']), 'CDXJ entry must include WARC locator and response metadata');

    $priorIndex = file_get_contents($indexPath);
    $digests = iterator_to_array((new ContentAddressedFilesystemStore($root, true))->digests(), false);
    $corruptPath = $root . '/' . substr($digests[0], 0, 2) . '/' . $digests[0];
    file_put_contents($corruptPath, 'corrupt');
    try {
        $builder->rebuild($indexPath, 1);
        throw new RuntimeException('corrupt WARC object must abort index rebuild');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'corrupt WARC object must abort index rebuild') {
            throw $e;
        }
    }
    cdxCheck(file_get_contents($indexPath) === $priorIndex, 'failed rebuild must preserve previously published index');
    echo "CDXJ index tests passed.\n";
} finally {
    if (is_dir($root)) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($root);
    }
    if (is_dir($indexDir)) {
        foreach (glob($indexDir . '/*') ?: [] as $file) { @unlink($file); }
        foreach (glob($indexDir . '/.*') ?: [] as $file) {
            if (is_file($file)) { @unlink($file); }
            elseif (is_dir($file)) { @rmdir($file); }
        }
        rmdir($indexDir);
    }
}
