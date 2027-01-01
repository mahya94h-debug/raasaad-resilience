<?php

declare(strict_types=1);

use Raasaad\Resilience\WarcResponseWriter;

function warcWriterTests(): void
{
    $writer = new WarcResponseWriter();
    $body = '<html>ok</html>';
    $record = $writer->encode('https://example.org/article?id=7', 200, [
        'content-type'=>'text/html; charset=utf-8',
        'transfer-encoding'=>'chunked',
        'x-injected'=>"safe\r\nWARC-Type: request",
    ], $body);
    if (!str_starts_with($record, "WARC/1.1\r\n") ||
        !str_contains($record, 'WARC-Type: response') ||
        !str_contains($record, 'WARC-Target-URI: https://example.org/article?id=7') ||
        !str_contains($record, 'WARC-Payload-Digest: sha256:') ||
        !str_contains($record, 'WARC-Block-Digest: sha256:') ||
        !str_contains($record, 'content-type: text/html; charset=utf-8') ||
        !str_contains($record, $body)) {
        throw new RuntimeException('WARC response record must include valid response metadata and payload');
    }
    if (str_contains(strtolower($record), 'transfer-encoding:') || str_contains($record, 'WARC-Type: request')) {
        throw new RuntimeException('WARC writer must omit hop-by-hop and injected response headers');
    }
    if (preg_match('/WARC-(?:Block|Payload)-Digest: sha256:[A-Z2-7]{52}/', $record) !== 1) {
        throw new RuntimeException('WARC SHA-256 digests must use unpadded base32 encoding');
    }
    try {
        $writer->encode('http://example.org/private', 200, [], $body);
        throw new RuntimeException('WARC target must require HTTPS');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'WARC target must require HTTPS') { throw $e; }
    }
}
