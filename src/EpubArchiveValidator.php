<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use RuntimeException;
use ZipArchive;

/**
 * Bounded EPUB container inspection. Never extracts archive members.
 * A valid result is structural validation only, not a malware or rights decision.
 */
final class EpubArchiveValidator
{
    private int $maxEntries;
    private int $maxExpandedBytes;
    private int $maxEntryBytes;
    private float $maxCompressionRatio;

    public function __construct(
        int $maxEntries = 5000,
        int $maxExpandedBytes = 209715200,
        int $maxEntryBytes = 52428800,
        float $maxCompressionRatio = 100.0
    ) {
        if ($maxEntries < 3 || $maxEntries > 20000 ||
            $maxExpandedBytes < 1024 || $maxExpandedBytes > 1073741824 ||
            $maxEntryBytes < 1024 || $maxEntryBytes > $maxExpandedBytes ||
            $maxCompressionRatio < 1 || $maxCompressionRatio > 1000) {
            throw new RuntimeException('Invalid EPUB validation limits.');
        }
        $this->maxEntries = $maxEntries;
        $this->maxExpandedBytes = $maxExpandedBytes;
        $this->maxEntryBytes = $maxEntryBytes;
        $this->maxCompressionRatio = $maxCompressionRatio;
    }

    /** @return array{status:string,entries:int,expanded_bytes:int,package_path:string} */
    public function validate(string $path): array
    {
        if (!class_exists(ZipArchive::class) || !is_file($path) || is_link($path) || !is_readable($path)) {
            throw new RuntimeException('EPUB archive or ZIP support is unavailable.');
        }
        $zip = new ZipArchive();
        $opened = $zip->open($path, ZipArchive::RDONLY);
        if ($opened !== true) {
            throw new RuntimeException('EPUB is not a readable ZIP archive.');
        }

        try {
            $count = $zip->numFiles;
            if ($count < 3 || $count > $this->maxEntries) {
                throw new RuntimeException('EPUB entry count is outside accepted bounds.');
            }
            $names = [];
            $expanded = 0;
            $containerIndex = null;
            $first = $zip->statIndex(0);
            if (!is_array($first) || ($first['name'] ?? null) !== 'mimetype' ||
                (int)($first['size'] ?? -1) !== 20 || (int)($first['comp_size'] ?? -1) !== 20 ||
                (int)($first['comp_method'] ?? -1) !== ZipArchive::CM_STORE ||
                $zip->getFromIndex(0, 64) !== 'application/epub+zip') {
                throw new RuntimeException('EPUB mimetype must be the first, uncompressed entry.');
            }

            for ($i = 0; $i < $count; $i++) {
                $stat = $zip->statIndex($i);
                if (!is_array($stat) || !isset($stat['name'], $stat['size'], $stat['comp_size'])) {
                    throw new RuntimeException('EPUB contains an unreadable directory entry.');
                }
                $name = (string)$stat['name'];
                $this->assertSafeName($name);
                $key = strtolower($name);
                if (isset($names[$key])) {
                    throw new RuntimeException('EPUB contains duplicate or case-colliding paths.');
                }
                $names[$key] = true;

                $size = (int)$stat['size'];
                $compressed = (int)$stat['comp_size'];
                if ($size < 0 || $compressed < 0 || $size > $this->maxEntryBytes) {
                    throw new RuntimeException('EPUB member exceeds the per-entry size limit.');
                }
                if ($size > 0 && ($compressed === 0 || $size / $compressed > $this->maxCompressionRatio)) {
                    throw new RuntimeException('EPUB member compression ratio exceeds the safety limit.');
                }
                $expanded += $size;
                if ($expanded > $this->maxExpandedBytes) {
                    throw new RuntimeException('EPUB expanded size exceeds the archive limit.');
                }

                $opsys = 0;
                $attributes = 0;
                if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) &&
                    $opsys === ZipArchive::OPSYS_UNIX) {
                    $mode = ($attributes >> 16) & 0170000;
                    if ($mode === 0120000) {
                        throw new RuntimeException('EPUB symbolic links are not accepted.');
                    }
                }
                if ($name === 'META-INF/container.xml') {
                    $containerIndex = $i;
                }
            }

            if ($containerIndex === null) {
                throw new RuntimeException('EPUB container.xml is missing.');
            }
            $container = $zip->getFromIndex($containerIndex, 65537);
            if (!is_string($container) || strlen($container) > 65536) {
                throw new RuntimeException('EPUB container.xml is invalid or too large.');
            }
            $packagePath = $this->parsePackagePath($container);
            if (!isset($names[strtolower($packagePath)])) {
                throw new RuntimeException('EPUB package document is missing.');
            }
            $packageIndex = $zip->locateName($packagePath, ZipArchive::FL_NOCASE);
            if ($packageIndex === false) {
                throw new RuntimeException('EPUB package document cannot be located.');
            }
            $package = $zip->getFromIndex($packageIndex, 1048577);
            if (!is_string($package) || strlen($package) > 1048576 ||
                !preg_match('/<package\b/i', $package) || !preg_match('/<metadata\b/i', $package) ||
                !preg_match('/<manifest\b/i', $package) || !preg_match('/<spine\b/i', $package)) {
                throw new RuntimeException('EPUB package document is structurally incomplete.');
            }

            return [
                'status' => 'container_validated',
                'entries' => $count,
                'expanded_bytes' => $expanded,
                'package_path' => $packagePath,
            ];
        } finally {
            $zip->close();
        }
    }

    private function assertSafeName(string $name): void
    {
        if ($name === '' || str_contains($name, "\0") || str_contains($name, '\\') ||
            str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name) ||
            preg_match('/%2e|%2f|%5c/i', $name)) {
            throw new RuntimeException('EPUB contains an unsafe member path.');
        }
        $trimmed = rtrim($name, '/');
        if ($trimmed === '') {
            throw new RuntimeException('EPUB contains an invalid root path.');
        }
        foreach (explode('/', $trimmed) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException('EPUB contains path traversal or ambiguous segments.');
            }
        }
    }

    private function parsePackagePath(string $xml): string
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            throw new RuntimeException('EPUB container declarations are not accepted.');
        }
        if (!class_exists(\DOMDocument::class)) {
            throw new RuntimeException('XML parser support is unavailable.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new \DOMDocument();
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS) || !$dom->documentElement ||
                $dom->documentElement->localName !== 'container') {
                throw new RuntimeException('EPUB container.xml is malformed.');
            }
            $nodes = $dom->getElementsByTagNameNS('*', 'rootfile');
            if ($nodes->length < 1) {
                throw new RuntimeException('EPUB rootfile declaration is missing.');
            }
            $path = trim((string)$nodes->item(0)->getAttribute('full-path'));
            $this->assertSafeName($path);
            if (str_ends_with($path, '/')) {
                throw new RuntimeException('EPUB package path must identify a file.');
            }
            return $path;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
