<?php

declare(strict_types=1);

use Raasaad\Resilience\EpubArchiveValidator;
use ZipArchive;

function epubArchiveValidatorTests(): void
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('ZIP extension is required for EPUB validation tests.');
    }
    $root = sys_get_temp_dir() . '/raasaad-epub-' . bin2hex(random_bytes(5));
    if (!mkdir($root, 0700, true)) {
        throw new RuntimeException('Cannot create EPUB test directory.');
    }
    $make = static function (string $file, array $entries, bool $compressMime = false): string {
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create EPUB fixture.');
        }
        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
            if ($name === 'mimetype' && !$compressMime) {
                $zip->setCompressionName($name, ZipArchive::CM_STORE);
            }
        }
        $zip->close();
        return $file;
    };
    $container = '<?xml version="1.0"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="OPS/package.opf" media-type="application/oebps-package+xml"/></rootfiles></container>';
    $opf = '<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf" version="3.0"><metadata/><manifest/><spine/></package>';
    $valid = $make($root . '/valid.epub', [
        'mimetype'=>'application/epub+zip',
        'META-INF/container.xml'=>$container,
        'OPS/package.opf'=>$opf,
        'OPS/chapter.xhtml'=>'<html/>',
    ]);
    $validator = new EpubArchiveValidator();
    $result = $validator->validate($valid);
    if ($result['status'] !== 'container_validated' || $result['package_path'] !== 'OPS/package.opf' || $result['entries'] !== 4) {
        throw new RuntimeException('Valid EPUB container must pass bounded structural validation.');
    }

    $traversal = $make($root . '/traversal.epub', [
        'mimetype'=>'application/epub+zip',
        'META-INF/container.xml'=>$container,
        'OPS/package.opf'=>$opf,
        '../outside.txt'=>'no',
    ]);
    try { $validator->validate($traversal); throw new RuntimeException('EPUB path traversal must be rejected.'); }
    catch (RuntimeException $e) { if ($e->getMessage() === 'EPUB path traversal must be rejected.') { throw $e; } }

    $badContainer = $make($root . '/bad-container.epub', [
        'mimetype'=>'application/epub+zip',
        'META-INF/container.xml'=>'<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><container/>',
        'OPS/package.opf'=>$opf,
    ]);
    try { $validator->validate($badContainer); throw new RuntimeException('EPUB XML external entity declarations must be rejected.'); }
    catch (RuntimeException $e) { if ($e->getMessage() === 'EPUB XML external entity declarations must be rejected.') { throw $e; } }

    $missingPackage = $make($root . '/missing-package.epub', [
        'mimetype'=>'application/epub+zip',
        'META-INF/container.xml'=>$container,
    ]);
    try { $validator->validate($missingPackage); throw new RuntimeException('Missing EPUB package must be rejected.'); }
    catch (RuntimeException $e) { if ($e->getMessage() === 'Missing EPUB package must be rejected.') { throw $e; } }

    $compressedMime = $make($root . '/compressed-mimetype.epub', [
        'mimetype'=>'application/epub+zip',
        'META-INF/container.xml'=>$container,
        'OPS/package.opf'=>$opf,
    ], true);
    // ZipArchive may store tiny mimetype data despite DEFLATE selection; explicitly verify the resulting method.
    $zip = new ZipArchive(); $zip->open($compressedMime);
    $method = (int)$zip->statName('mimetype')['comp_method']; $zip->close();
    if ($method !== ZipArchive::CM_STORE) {
        try { $validator->validate($compressedMime); throw new RuntimeException('Compressed EPUB mimetype must be rejected.'); }
        catch (RuntimeException $e) { if ($e->getMessage() === 'Compressed EPUB mimetype must be rejected.') { throw $e; } }
    }

    $limited = new EpubArchiveValidator(3, 4096, 2048, 10.0);
    try { $limited->validate($valid); throw new RuntimeException('EPUB entry count limit must be enforced.'); }
    catch (RuntimeException $e) { if ($e->getMessage() === 'EPUB entry count limit must be enforced.') { throw $e; } }
}
