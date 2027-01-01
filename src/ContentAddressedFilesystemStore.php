<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use RuntimeException;

/**
 * Private, immutable SHA-256 object store.
 *
 * The root must be outside every web-served document root. Callers remain
 * responsible for malware scanning and authorization before serving objects.
 */
final class ContentAddressedFilesystemStore
{
    private string $root;

    public function __construct(string $root, bool $readOnly = false)
    {
        if ($root === '' || str_contains($root, "\0")) {
            throw new RuntimeException('Invalid object-store root.');
        }
        $this->root = rtrim($root, DIRECTORY_SEPARATOR);
        if ($readOnly) {
            if (!is_dir($this->root) || is_link($this->root) || !is_readable($this->root)) {
                throw new RuntimeException('Object-store root is missing, unsafe or unreadable.');
            }
            return;
        }
        if (!is_dir($this->root) && !mkdir($this->root, 0700, true) && !is_dir($this->root)) {
            throw new RuntimeException('Object-store root cannot be created.');
        }
        if (is_link($this->root) || !is_writable($this->root)) {
            throw new RuntimeException('Object-store root is unsafe or not writable.');
        }
    }

    /** @param resource $input @return array{sha256:string,bytes:int,created:bool} */
    public function putStream($input, int $maxBytes): array
    {
        if (!is_resource($input) || get_resource_type($input) !== 'stream' || $maxBytes < 1) {
            throw new RuntimeException('Invalid input stream or size limit.');
        }

        $temporary = tempnam($this->root, '.incoming-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot allocate temporary object.');
        }
        @chmod($temporary, 0600);
        $output = fopen($temporary, 'wb');
        if ($output === false) {
            @unlink($temporary);
            throw new RuntimeException('Cannot open temporary object.');
        }

        $hash = hash_init('sha256');
        $bytes = 0;
        try {
            while (!feof($input)) {
                $chunk = fread($input, 1024 * 1024);
                if ($chunk === false) {
                    throw new RuntimeException('Input stream read failed.');
                }
                if ($chunk === '') {
                    if (!feof($input)) {
                        throw new RuntimeException('Input stream made no progress.');
                    }
                    break;
                }
                $bytes += strlen($chunk);
                if ($bytes > $maxBytes) {
                    throw new RuntimeException('Object exceeds configured size limit.');
                }
                hash_update($hash, $chunk);
                $written = 0;
                $length = strlen($chunk);
                while ($written < $length) {
                    $count = fwrite($output, substr($chunk, $written));
                    if ($count === false || $count === 0) {
                        throw new RuntimeException('Temporary object write failed.');
                    }
                    $written += $count;
                }
            }
            if (!fflush($output)) {
                throw new RuntimeException('Temporary object flush failed.');
            }
        } catch (\Throwable $e) {
            fclose($output);
            @unlink($temporary);
            throw $e;
        }
        fclose($output);

        $digest = hash_final($hash);
        $directory = $this->root . DIRECTORY_SEPARATOR . substr($digest, 0, 2);
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            @unlink($temporary);
            throw new RuntimeException('Object shard cannot be created.');
        }
        $destination = $directory . DIRECTORY_SEPARATOR . $digest;

        if (is_file($destination)) {
            if (!$this->verify($digest)) {
                @unlink($temporary);
                throw new RuntimeException('Existing object failed integrity verification.');
            }
            @unlink($temporary);
            return ['sha256' => $digest, 'bytes' => $bytes, 'created' => false];
        }
        if (!rename($temporary, $destination)) {
            @unlink($temporary);
            if (is_file($destination) && $this->verify($digest)) {
                return ['sha256' => $digest, 'bytes' => $bytes, 'created' => false];
            }
            throw new RuntimeException('Atomic object publication failed.');
        }
        @chmod($destination, 0640);

        return ['sha256' => $digest, 'bytes' => $bytes, 'created' => true];
    }

    /** @return resource */
        public function isPresent(string $sha256,int $expectedBytes): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/D',$sha256) || $expectedBytes<1) {
            return false;
        }
        $shard=$this->root.DIRECTORY_SEPARATOR.substr($sha256,0,2);
        $path=$shard.DIRECTORY_SEPARATOR.$sha256;
        return is_dir($shard) && !is_link($shard) && is_file($path) && !is_link($path) &&
            filesize($path)===$expectedBytes;
    }

    public function relativePathFor(string $sha256): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D',$sha256)) {
            throw new RuntimeException('Invalid object digest.');
        }
        return substr($sha256,0,2).'/'.$sha256;
    }

    public function open(string $sha256)
    {
        $path = $this->pathFor($sha256);
        if (!is_file($path) || !$this->verify($sha256)) {
            throw new RuntimeException('Object is missing or failed integrity verification.');
        }
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Object cannot be opened.');
        }
        return $stream;
    }

    public function verify(string $sha256): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $sha256)) {
            return false;
        }
        $path = $this->pathFor($sha256);
        return is_file($path) && !is_link($path) && hash_equals($sha256, (string) hash_file('sha256', $path));
    }



    /**
     * Enumerate object names without materializing the full store in memory.
     * Unexpected entries fail closed so an index cannot silently omit data.
     *
     * @return \Generator<int,string>
     */
    public function digests(): \Generator
    {
        if (!is_dir($this->root) || is_link($this->root) || !is_readable($this->root)) {
            throw new RuntimeException('Object-store root is missing, unsafe or unreadable.');
        }
        foreach (new \DirectoryIterator($this->root) as $shard) {
            if ($shard->isDot()) {
                continue;
            }
            $shardName = $shard->getFilename();
            if ($shard->isLink() || !$shard->isDir() || !preg_match('/^[a-f0-9]{2}$/D', $shardName)) {
                throw new RuntimeException('Object store contains an unexpected root entry.');
            }
            foreach (new \DirectoryIterator($shard->getPathname()) as $object) {
                if ($object->isDot()) {
                    continue;
                }
                $name = $object->getFilename();
                if ($object->isLink() || !$object->isFile() ||
                    !preg_match('/^[a-f0-9]{64}$/D', $name) || !str_starts_with($name, $shardName)) {
                    throw new RuntimeException('Object store contains an unexpected shard entry.');
                }
                yield $name;
            }
        }
    }

    /**
     * Read-only integrity audit. No object is deleted or repaired.
     *
     * @return array{objects:int,verified:int,corrupt:int,unexpected:int,bytes:int,anomalies:list<string>}
     */
    public function audit(): array
    {
        if (!is_dir($this->root) || is_link($this->root)) {
            throw new RuntimeException('Object-store root is missing or is a symlink.');
        }
        $objects = 0;
        $verified = 0;
        $corrupt = 0;
        $unexpected = 0;
        $bytes = 0;
        $anomalies = [];
        $record = static function (string $message) use (&$anomalies): void {
            if (count($anomalies) < 100) {
                $anomalies[] = $message;
            }
        };

        foreach (new \DirectoryIterator($this->root) as $shard) {
            if ($shard->isDot()) {
                continue;
            }
            $shardName = $shard->getFilename();
            if ($shard->isLink() || !$shard->isDir() || !preg_match('/^[a-f0-9]{2}$/D', $shardName)) {
                $unexpected++;
                $record('unexpected-root-entry:' . $shardName);
                continue;
            }
            foreach (new \DirectoryIterator($shard->getPathname()) as $object) {
                if ($object->isDot()) {
                    continue;
                }
                $name = $object->getFilename();
                if ($object->isLink() || !$object->isFile() ||
                    !preg_match('/^[a-f0-9]{64}$/D', $name) || !str_starts_with($name, $shardName)) {
                    $unexpected++;
                    $record('unexpected-shard-entry:' . $shardName . '/' . $name);
                    continue;
                }
                $objects++;
                $size = $object->getSize();
                $bytes += $size;
                $actual = @hash_file('sha256', $object->getPathname());
                if (!is_string($actual) || !hash_equals($name, $actual)) {
                    $corrupt++;
                    $record('digest-mismatch:' . $name);
                } else {
                    $verified++;
                }
            }
        }
        return [
            'objects'=>$objects, 'verified'=>$verified, 'corrupt'=>$corrupt,
            'unexpected'=>$unexpected, 'bytes'=>$bytes, 'anomalies'=>$anomalies,
        ];
    }

    private function pathFor(string $sha256): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $sha256)) {
            throw new RuntimeException('Invalid object digest.');
        }
        return $this->root . DIRECTORY_SEPARATOR . substr($sha256, 0, 2) . DIRECTORY_SEPARATOR . $sha256;
    }
}
