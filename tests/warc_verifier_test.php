<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\WarcResponseVerifier;
use Raasaad\Resilience\WarcResponseWriter;

function warcVerifierCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$writer = new WarcResponseWriter();
$verifier = new WarcResponseVerifier();
$body = "verified archive\n";
$record = $writer->encode('https://example.org/archive/item?version=1', 200, [
    'content-type'=>'text/plain; charset=utf-8',
    'x-archive-source'=>'test',
], $body);
$metadata = $verifier->verify($record);
warcVerifierCheck($metadata['status'] === 200, 'verified status must be parsed');
warcVerifierCheck($metadata['targetUri'] === 'https://example.org/archive/item?version=1', 'verified target URI must be preserved');
warcVerifierCheck($metadata['payloadBytes'] === strlen($body), 'verified payload length must be exact');
warcVerifierCheck($metadata['mime'] === 'text/plain; charset=utf-8', 'verified MIME type must be exposed');

$badPayloadDigest = preg_replace(
    '/WARC-Payload-Digest: sha256:[A-Z2-7]{52}/',
    'WARC-Payload-Digest: sha256:' . str_repeat('A', 52),
    $record,
    1
);
foreach ([
    [$badPayloadDigest, 'payload digest mismatch must be rejected'],
    [preg_replace('/WARC-Date: [^\\r\\n]+/', 'WARC-Date: 2027-02-30T00:00:00Z', $record, 1), 'invalid date must be rejected'],
    [$record . 'trailing', 'trailing bytes must be rejected'],
    [preg_replace('/Content-Length: \\d+/', 'Content-Length: 1', $record, 1), 'invalid block length must be rejected'],
] as [$invalid, $message]) {
    try {
        $verifier->verify((string)$invalid);
        throw new RuntimeException($message);
    } catch (RuntimeException $e) {
        if ($e->getMessage() === $message) {
            throw $e;
        }
    }
}

echo "WARC verifier tests passed.\n";
