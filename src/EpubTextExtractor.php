<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use DOMDocument;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * Extracts bounded plain text from EPUB XHTML without writing archive members
 * to disk or resolving external resources. It is not a sanitizer or renderer.
 */
final class EpubTextExtractor
{
    private EpubArchiveValidator $validator;
    private int $maxDocuments;
    private int $maxDocumentBytes;
    private int $maxTotalCharacters;

    public function __construct(EpubArchiveValidator $validator, int $maxDocuments = 2000, int $maxDocumentBytes = 2097152, int $maxTotalCharacters = 20000000)
    {
        if ($maxDocuments < 1 || $maxDocuments > 10000 ||
            $maxDocumentBytes < 1024 || $maxDocumentBytes > 10485760 ||
            $maxTotalCharacters < 1024 || $maxTotalCharacters > 100000000) {
            throw new RuntimeException('Invalid EPUB text extraction limits.');
        }
        $this->validator = $validator;
        $this->maxDocuments = $maxDocuments;
        $this->maxDocumentBytes = $maxDocumentBytes;
        $this->maxTotalCharacters = $maxTotalCharacters;
    }

    /** @return array{documents:array<int,array{path:string,text:string,characters:int}>,total_characters:int} */
    public function extract(string $path): array
    {
        $this->validator->validate($path);
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Validated EPUB could not be reopened.');
        }
        $documents = [];
        $totalCharacters = 0;
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (!is_array($stat) || !isset($stat['name'], $stat['size'])) {
                    throw new RuntimeException('EPUB member metadata became unreadable.');
                }
                $member = (string)$stat['name'];
                if (!preg_match('/\.xhtml$/iD', $member)) {
                    continue;
                }
                if (count($documents) >= $this->maxDocuments || (int)$stat['size'] > $this->maxDocumentBytes) {
                    throw new RuntimeException('EPUB text document count or size limit exceeded.');
                }
                $xml = $zip->getFromIndex($i, $this->maxDocumentBytes + 1);
                if (!is_string($xml) || strlen($xml) > $this->maxDocumentBytes ||
                    preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
                    throw new RuntimeException('EPUB XHTML is invalid or exceeds extraction limits.');
                }
                $text = $this->bodyText($xml);
                if ($text === '') {
                    continue;
                }
                $characters = mb_strlen($text, 'UTF-8');
                $totalCharacters += $characters;
                if ($totalCharacters > $this->maxTotalCharacters) {
                    throw new RuntimeException('EPUB extracted text exceeds configured character limit.');
                }
                $documents[] = ['path'=>$member,'text'=>$text,'characters'=>$characters];
            }
        } finally {
            $zip->close();
        }
        if ($documents === []) {
            throw new RuntimeException('EPUB contains no extractable XHTML body text.');
        }
        return ['documents'=>$documents,'total_characters'=>$totalCharacters];
    }

    private function bodyText(string $xml): string
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument();
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS)) {
                throw new RuntimeException('EPUB XHTML is not well-formed XML.');
            }
            $xpath = new DOMXPath($dom);
            foreach (['script','style','svg','iframe','object','embed','form','audio','video','canvas'] as $tag) {
                $nodes = $xpath->query('//*[translate(local-name(), "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz")="' . $tag . '"]');
                if ($nodes !== false) {
                    $remove = [];
                    foreach ($nodes as $node) { $remove[] = $node; }
                    foreach ($remove as $node) { $node->parentNode?->removeChild($node); }
                }
            }
            $bodies = $xpath->query('//*[translate(local-name(), "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz")="body"]');
            if ($bodies === false || $bodies->length !== 1) {
                throw new RuntimeException('EPUB XHTML must contain exactly one body element.');
            }
            $text = html_entity_decode($bodies->item(0)->textContent ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = preg_replace('/[\p{Z}\s]+/u', ' ', $text);
            if (!is_string($text)) {
                throw new RuntimeException('EPUB text normalization failed.');
            }
            return trim($text);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
