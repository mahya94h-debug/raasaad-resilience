<?php

declare(strict_types=1);

use Raasaad\Resilience\EpubArchiveValidator;
use Raasaad\Resilience\EpubTextExtractor;

function epubTextExtractorTests(): void
{
    if (!class_exists(ZipArchive::class) || !function_exists('mb_strlen')) {
        throw new RuntimeException('ZIP and mbstring extensions are required for EPUB extraction tests.');
    }
    $root = sys_get_temp_dir() . '/raasaad-epub-text-' . bin2hex(random_bytes(5));
    if (!mkdir($root, 0700, true)) { throw new RuntimeException('Cannot create EPUB text test directory.'); }
    $file = $root . '/text.epub';
    $zip = new ZipArchive();
    if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { throw new RuntimeException('Cannot create EPUB text fixture.'); }
    $zip->addFromString('mimetype','application/epub+zip');
    $zip->setCompressionName('mimetype',ZipArchive::CM_STORE);
    $zip->addFromString('META-INF/container.xml','<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="OPS/package.opf"/></rootfiles></container>');
    $zip->addFromString('OPS/package.opf','<package><metadata/><manifest/><spine/></package>');
    $zip->addFromString('OPS/chapter.xhtml','<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><body><h1>فصل اول</h1><p>Hello <strong>library</strong>.</p><p>'.str_repeat('longtext ',150).'</p><script>doNotIndex()</script><style>.secret{}</style></body></html>');
    $zip->close();

    $extractor = new EpubTextExtractor(new EpubArchiveValidator());
    $result = $extractor->extract($file);
    $text = $result['documents'][0]['text'] ?? '';
    if ($result['total_characters'] !== mb_strlen($text,'UTF-8') ||
        !str_contains($text,'فصل اول') || !str_contains($text,'Hello library.') ||
        str_contains($text,'doNotIndex') || str_contains($text,'.secret')) {
        throw new RuntimeException('EPUB XHTML must yield bounded plain text without active element content.');
    }
    $limited = new EpubTextExtractor(new EpubArchiveValidator(),10,2097152,1024);
    try { $limited->extract($file); throw new RuntimeException('EPUB extracted-text character ceiling must be enforced.'); }
    catch (RuntimeException $e) { if ($e->getMessage() === 'EPUB extracted-text character ceiling must be enforced.') { throw $e; } }
}
