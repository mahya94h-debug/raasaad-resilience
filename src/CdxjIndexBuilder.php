<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

final class CdxjIndexBuilder
{
    private const MAX_RECORD_BYTES = 10485760 + 32768;

    public function __construct(
        private ContentAddressedFilesystemStore $store,
        private WarcResponseVerifier $verifier
    ) {}

    /** @return array{records:int,bytes:int,sha256:string,path:string} */
    public function rebuild(string $destination, int $chunkSize = 5000): array
    {
        if ($destination === '' || $chunkSize < 1 || $chunkSize > 50000) {
            throw new RuntimeException('Invalid CDXJ destination or sort chunk size.');
        }
        $directory = realpath(dirname($destination));
        $name = basename($destination);
        if ($directory === false || $name === '' || $name === '.' || $name === '..') {
            throw new RuntimeException('CDXJ destination directory must already exist.');
        }
        $target = $directory . DIRECTORY_SEPARATOR . $name;
        if (is_link($target) || (file_exists($target) && !is_file($target))) {
            throw new RuntimeException('CDXJ destination is not a regular file.');
        }

        $lockPath = $target . '.lock';
        if (is_link($lockPath)) {
            throw new RuntimeException('CDXJ lock path must not be a symlink.');
        }
        $lock = fopen($lockPath, 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) { fclose($lock); }
            throw new RuntimeException('Another CDXJ rebuild is already running.');
        }

        $workDirectory = $directory . DIRECTORY_SEPARATOR . '.cdxj-work-' . bin2hex(random_bytes(8));
        $temporaryOutput = $directory . DIRECTORY_SEPARATOR . '.' . $name . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $chunks = [];
        $output = null;
        $records = 0;
        $buffer = [];
        try {
            if (!mkdir($workDirectory, 0700)) {
                throw new RuntimeException('Cannot create private CDXJ work directory.');
            }
            $chunkNumber = 0;
            foreach ($this->store->digests() as $digest) {
                $stream = $this->store->open($digest);
                try {
                    $record = stream_get_contents($stream, self::MAX_RECORD_BYTES + 1);
                } finally {
                    fclose($stream);
                }
                if (!is_string($record) || strlen($record) > self::MAX_RECORD_BYTES) {
                    throw new RuntimeException('WARC object exceeds the supported record size.');
                }
                $metadata = $this->verifier->verify($record);
                $parts = parse_url($metadata['targetUri']);
                if (!is_array($parts)) {
                    throw new RuntimeException('Verified WARC target URI cannot be indexed.');
                }
                $host = strtolower((string)$parts['host']);
                $urlKey = implode(',', array_reverse(explode('.', $host))) . ')'
                    . (($parts['path'] ?? '') !== '' ? $parts['path'] : '/')
                    . (isset($parts['query']) ? '?' . $parts['query'] : '');
                $date = DateTimeImmutable::createFromFormat(
                    '!Y-m-d\TH:i:s\Z',
                    $metadata['date'],
                    new DateTimeZone('UTC')
                );
                if ($date === false) {
                    throw new RuntimeException('Verified WARC timestamp cannot be indexed.');
                }
                $entry = [
                    'url'=>$metadata['targetUri'],
                    'status'=>(string)$metadata['status'],
                    'digest'=>$metadata['payloadDigest'],
                    'blockDigest'=>$metadata['blockDigest'],
                    'filename'=>$digest,
                    'offset'=>0,
                    'length'=>strlen($record),
                    'recordId'=>$metadata['recordId'],
                ];
                if ($metadata['mime'] !== null) {
                    $entry['mime'] = $metadata['mime'];
                }
                $line = $urlKey . ' ' . $date->format('YmdHis') . ' '
                    . json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                $buffer[] = $line;
                $records++;
                if (count($buffer) >= $chunkSize) {
                    $chunks[] = $this->writeChunk($workDirectory, ++$chunkNumber, $buffer);
                    $buffer = [];
                }
            }
            if ($buffer !== []) {
                $chunks[] = $this->writeChunk($workDirectory, ++$chunkNumber, $buffer);
            }

            $output = fopen($temporaryOutput, 'xb');
            if ($output === false) {
                throw new RuntimeException('Cannot create temporary CDXJ index.');
            }
            $this->mergeChunks($chunks, $output);
            if (!fflush($output)) {
                throw new RuntimeException('Cannot flush temporary CDXJ index.');
            }
            if (function_exists('fsync') && !fsync($output)) {
                throw new RuntimeException('Cannot synchronize temporary CDXJ index.');
            }
            fclose($output);
            $output = null;
            if (!chmod($temporaryOutput, 0640)) {
                throw new RuntimeException('Cannot set private CDXJ index permissions.');
            }
            clearstatcache(true, $temporaryOutput);
            $size = filesize($temporaryOutput);
            $sha256 = hash_file('sha256', $temporaryOutput);
            if (!is_int($size) || !is_string($sha256)) {
                throw new RuntimeException('Temporary CDXJ index could not be verified.');
            }
            if (!rename($temporaryOutput, $target)) {
                throw new RuntimeException('Atomic CDXJ index publication failed.');
            }
            return ['records'=>$records,'bytes'=>$size,'sha256'=>$sha256,'path'=>$target];
        } catch (Throwable $e) {
            throw $e;
        } finally {
            if (is_resource($output)) {
                fclose($output);
            }
            if (is_file($temporaryOutput)) {
                @unlink($temporaryOutput);
            }
            foreach ($chunks as $chunk) {
                @unlink($chunk);
            }
            if (is_dir($workDirectory)) {
                foreach (glob($workDirectory . DIRECTORY_SEPARATOR . '*') ?: [] as $temporaryChunk) {
                    if (is_file($temporaryChunk) && !is_link($temporaryChunk)) { @unlink($temporaryChunk); }
                }
                @rmdir($workDirectory);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param list<string> $lines */
    private function writeChunk(string $directory, int $number, array $lines): string
    {
        sort($lines, SORT_STRING);
        $path = $directory . DIRECTORY_SEPARATOR . sprintf('chunk-%08d.cdxj', $number);
        $stream = fopen($path, 'xb');
        if ($stream === false) {
            throw new RuntimeException('Cannot create CDXJ sort chunk.');
        }
        try {
            foreach ($lines as $line) {
                self::writeAll($stream, $line . "\n");
            }
            if (!fflush($stream)) {
                throw new RuntimeException('Cannot flush CDXJ sort chunk.');
            }
        } finally {
            fclose($stream);
        }
        return $path;
    }

    /** @param list<string> $chunks */
    private function mergeChunks(array $chunks, $output): void
    {
        $streams = [];
        $heap = [];
        try {
            foreach ($chunks as $index => $path) {
                $stream = fopen($path, 'rb');
                if ($stream === false) {
                    throw new RuntimeException('Cannot read CDXJ sort chunk.');
                }
                $streams[$index] = $stream;
                $line = fgets($stream);
                if ($line !== false) {
                    self::heapPush($heap, ['line'=>rtrim($line, "\n"), 'index'=>$index]);
                }
            }
            while ($heap !== []) {
                $item = self::heapPop($heap);
                self::writeAll($output, $item['line'] . "\n");
                $next = fgets($streams[$item['index']]);
                if ($next !== false) {
                    self::heapPush($heap, ['line'=>rtrim($next, "\n"), 'index'=>$item['index']]);
                }
            }
        } finally {
            foreach ($streams as $stream) {
                fclose($stream);
            }
        }
    }

    /** @param resource $stream */
    private static function writeAll($stream, string $value): void
    {
        $offset = 0;
        $length = strlen($value);
        while ($offset < $length) {
            $written = fwrite($stream, substr($value, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('CDXJ index write failed.');
            }
            $offset += $written;
        }
    }

    /** @param list<array{line:string,index:int}> $heap @param array{line:string,index:int} $item */
    private static function heapPush(array &$heap, array $item): void
    {
        $heap[] = $item;
        $index = count($heap) - 1;
        while ($index > 0) {
            $parent = intdiv($index - 1, 2);
            if (strcmp($heap[$parent]['line'], $heap[$index]['line']) <= 0) {
                break;
            }
            [$heap[$parent], $heap[$index]] = [$heap[$index], $heap[$parent]];
            $index = $parent;
        }
    }

    /** @param list<array{line:string,index:int}> $heap @return array{line:string,index:int} */
    private static function heapPop(array &$heap): array
    {
        $minimum = $heap[0];
        $last = array_pop($heap);
        if ($heap !== []) {
            $heap[0] = $last;
            $index = 0;
            $count = count($heap);
            while (true) {
                $left = $index * 2 + 1;
                $right = $left + 1;
                $smallest = $index;
                if ($left < $count && strcmp($heap[$left]['line'], $heap[$smallest]['line']) < 0) {
                    $smallest = $left;
                }
                if ($right < $count && strcmp($heap[$right]['line'], $heap[$smallest]['line']) < 0) {
                    $smallest = $right;
                }
                if ($smallest === $index) {
                    break;
                }
                [$heap[$index], $heap[$smallest]] = [$heap[$smallest], $heap[$index]];
                $index = $smallest;
            }
        }
        return $minimum;
    }
}
