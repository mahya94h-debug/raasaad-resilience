<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use RuntimeException;

final class WarcResponseRestorer
{
    private const MAX_RECORD_BYTES = 10485760 + 32768;

    public function __construct(
        private ContentAddressedFilesystemStore $store,
        private WarcResponseVerifier $verifier
    ) {}

    /** @return array{objectSha256:string,payloadSha256:string,payloadBytes:int,manifestSha256:string,path:string} */
    public function restore(string $objectDigest, string $destinationRoot): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $objectDigest)) {
            throw new RuntimeException('Invalid WARC object digest.');
        }
        if ($destinationRoot === '' || is_link($destinationRoot)) {
            throw new RuntimeException('Restore staging directory is invalid.');
        }
        $root = realpath($destinationRoot);
        if ($root === false || !is_dir($root) || !is_writable($root)) {
            throw new RuntimeException('Restore staging directory must exist and be writable.');
        }

        $stream = $this->store->open($objectDigest);
        try {
            $record = stream_get_contents($stream, self::MAX_RECORD_BYTES + 1);
        } finally {
            fclose($stream);
        }
        if (!is_string($record) || strlen($record) > self::MAX_RECORD_BYTES) {
            throw new RuntimeException('WARC object exceeds the supported restore size.');
        }
        $metadata = $this->verifier->verify($record);
        $payload = $this->verifier->extractPayload($record);
        if (strlen($payload) !== $metadata['payloadBytes']) {
            throw new RuntimeException('Verified response payload length changed during extraction.');
        }

        $suffix = bin2hex(random_bytes(8));
        $temporaryDirectory = $root . DIRECTORY_SEPARATOR . '.restore-tmp-' . $suffix;
        $publishedDirectory = $root . DIRECTORY_SEPARATOR . 'restore-' . $objectDigest . '-' . $suffix;
        if (!mkdir($temporaryDirectory, 0700)) {
            throw new RuntimeException('Cannot create private restore staging directory.');
        }
        try {
            $payloadPath = $temporaryDirectory . DIRECTORY_SEPARATOR . 'payload.bin';
            $manifestPath = $temporaryDirectory . DIRECTORY_SEPARATOR . 'manifest.json';
            self::writePrivateFile($payloadPath, $payload);

            $manifest = [
                'format'=>'raasaad-restore-bundle-v1',
                'objectSha256'=>$objectDigest,
                'recordId'=>$metadata['recordId'],
                'warcDate'=>$metadata['date'],
                'targetUri'=>$metadata['targetUri'],
                'httpStatus'=>$metadata['status'],
                'mime'=>$metadata['mime'],
                'payloadBytes'=>strlen($payload),
                'payloadSha256'=>hash('sha256', $payload),
                'warcBlockDigest'=>$metadata['blockDigest'],
                'warcPayloadDigest'=>$metadata['payloadDigest'],
                'restoredAt'=>gmdate('Y-m-d\TH:i:s\Z'),
                'payloadFile'=>'payload.bin',
            ];
            $manifestBytes = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
            self::writePrivateFile($manifestPath, $manifestBytes);

            $payloadDigest = $manifest['payloadSha256'];
            $manifestDigest = hash('sha256', $manifestBytes);
            if (!rename($temporaryDirectory, $publishedDirectory)) {
                throw new RuntimeException('Atomic restore bundle publication failed.');
            }
            return [
                'objectSha256'=>$objectDigest,
                'payloadSha256'=>$payloadDigest,
                'payloadBytes'=>strlen($payload),
                'manifestSha256'=>$manifestDigest,
                'path'=>$publishedDirectory,
            ];
        } finally {
            if (is_dir($temporaryDirectory)) {
                foreach (glob($temporaryDirectory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                    if (is_file($file) && !is_link($file)) {
                        @unlink($file);
                    }
                }
                @rmdir($temporaryDirectory);
            }
        }
    }

    private static function writePrivateFile(string $path, string $content): void
    {
        $stream = fopen($path, 'xb');
        if ($stream === false) {
            throw new RuntimeException('Cannot create private restore bundle file.');
        }
        try {
            $offset = 0;
            $length = strlen($content);
            while ($offset < $length) {
                $written = fwrite($stream, substr($content, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Restore bundle write failed.');
                }
                $offset += $written;
            }
            if (!fflush($stream) || (function_exists('fsync') && !fsync($stream))) {
                throw new RuntimeException('Restore bundle synchronization failed.');
            }
        } finally {
            fclose($stream);
        }
        if (!chmod($path, 0600)) {
            @unlink($path);
            throw new RuntimeException('Cannot set private restore bundle permissions.');
        }
    }
}
