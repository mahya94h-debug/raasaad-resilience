<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

final class WarcResponseVerifier
{
    private const MAX_HEADER_BYTES = 32768;
    private const MAX_RECORD_BYTES = 10485760 + 32768;

    /** @return array{recordId:string,date:string,targetUri:string,status:int,mime:?string,payloadBytes:int,blockDigest:string,payloadDigest:string} */
    public function verify(string $record): array
    {
        if (strlen($record) > self::MAX_RECORD_BYTES) {
            throw new RuntimeException('WARC record exceeds the supported size.');
        }
        $separator = strpos($record, "\r\n\r\n");
        if ($separator === false || $separator > self::MAX_HEADER_BYTES) {
            throw new RuntimeException('Invalid or oversized WARC header block.');
        }
        $lines = explode("\r\n", substr($record, 0, $separator));
        if (array_shift($lines) !== 'WARC/1.1') {
            throw new RuntimeException('Unsupported WARC version.');
        }
        $fields = [];
        foreach ($lines as $line) {
            if (!preg_match('/^([A-Za-z][A-Za-z0-9-]*): ([\x20-\x7E]*)$/D', $line, $match)) {
                throw new RuntimeException('Malformed WARC header field.');
            }
            $name = strtolower($match[1]);
            if (array_key_exists($name, $fields)) {
                throw new RuntimeException('Duplicate WARC header field.');
            }
            $fields[$name] = $match[2];
        }

        foreach (['warc-type','warc-record-id','warc-date','warc-target-uri','warc-block-digest','warc-payload-digest','content-type','content-length'] as $required) {
            if (!isset($fields[$required])) {
                throw new RuntimeException('Required WARC header field is missing.');
            }
        }
        if ($fields['warc-type'] !== 'response' || $fields['content-type'] !== 'application/http; msgtype=response') {
            throw new RuntimeException('WARC record is not an HTTP response.');
        }
        if (!preg_match('/^<urn:uuid:[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}>$/iD', $fields['warc-record-id'])) {
            throw new RuntimeException('Invalid WARC record identifier.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $fields['warc-date'], new DateTimeZone('UTC'));
        $dateErrors = DateTimeImmutable::getLastErrors();
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $fields['warc-date']) ||
            $date === false || $date->format('Y-m-d\TH:i:s\Z') !== $fields['warc-date'] ||
            ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
            throw new RuntimeException('Invalid WARC timestamp.');
        }
        $target = $fields['warc-target-uri'];
        $parts = parse_url($target);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https' ||
            !App::validHost(strtolower((string)($parts['host'] ?? ''))) ||
            (isset($parts['port']) && $parts['port'] !== 443) ||
            isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) ||
            preg_match('/[\x00-\x20\x7F]/', $target)) {
            throw new RuntimeException('Invalid WARC target URI.');
        }
        if (!preg_match('/^\d{1,8}$/D', $fields['content-length']) ||
            !preg_match('/^sha256:([A-Z2-7]{52})$/D', $fields['warc-block-digest'], $blockMatch) ||
            !preg_match('/^sha256:([A-Z2-7]{52})$/D', $fields['warc-payload-digest'], $payloadMatch)) {
            throw new RuntimeException('Invalid WARC length or digest field.');
        }

        $blockLength = (int)$fields['content-length'];
        $blockOffset = $separator + 4;
        if ($blockLength < 1 || strlen($record) !== $blockOffset + $blockLength + 4 ||
            substr($record, -4) !== "\r\n\r\n") {
            throw new RuntimeException('WARC block length or record terminator mismatch.');
        }
        $block = substr($record, $blockOffset, $blockLength);
        if (!hash_equals($blockMatch[1], self::base32(hash('sha256', $block, true)))) {
            throw new RuntimeException('WARC block digest mismatch.');
        }

        $httpSeparator = strpos($block, "\r\n\r\n");
        if ($httpSeparator === false || $httpSeparator > self::MAX_HEADER_BYTES) {
            throw new RuntimeException('Malformed embedded HTTP response.');
        }
        $httpLines = explode("\r\n", substr($block, 0, $httpSeparator));
        $statusLine = array_shift($httpLines);
        if (!is_string($statusLine) || !preg_match('/^HTTP\/1\.[01] ([1-5][0-9]{2})(?: [\x20-\x7E]*)?$/D', $statusLine, $statusMatch)) {
            throw new RuntimeException('Invalid embedded HTTP status line.');
        }
        $httpFields = [];
        foreach ($httpLines as $line) {
            if (!preg_match('/^([!#$%&\'*+.^_|~0-9A-Za-z-]+):[ \t]*([\x20-\x7E\x80-\xFF\t]*)$/D', $line, $match)) {
                throw new RuntimeException('Malformed embedded HTTP header.');
            }
            $httpFields[strtolower($match[1])][] = trim($match[2]);
        }
        if (isset($httpFields['transfer-encoding']) ||
            !isset($httpFields['content-length']) || count($httpFields['content-length']) !== 1 ||
            !preg_match('/^\d{1,8}$/D', $httpFields['content-length'][0])) {
            throw new RuntimeException('Ambiguous embedded HTTP body length.');
        }
        $payload = substr($block, $httpSeparator + 4);
        if ((int)$httpFields['content-length'][0] !== strlen($payload)) {
            throw new RuntimeException('Embedded HTTP content length mismatch.');
        }
        if (!hash_equals($payloadMatch[1], self::base32(hash('sha256', $payload, true)))) {
            throw new RuntimeException('WARC payload digest mismatch.');
        }

        return [
            'recordId'=>substr($fields['warc-record-id'], 1, -1),
            'date'=>$fields['warc-date'],
            'targetUri'=>$target,
            'status'=>(int)$statusMatch[1],
            'mime'=>$httpFields['content-type'][0] ?? null,
            'payloadBytes'=>strlen($payload),
            'blockDigest'=>$fields['warc-block-digest'],
            'payloadDigest'=>$fields['warc-payload-digest'],
        ];
    }


    public function extractPayload(string $record): string
    {
        $this->verify($record);
        $separator = strpos($record, "\r\n\r\n");
        if ($separator === false) {
            throw new RuntimeException('WARC header separator is missing.');
        }
        $header = substr($record, 0, $separator);
        if (!preg_match('/(?:^|\r\n)Content-Length: (\d+)(?:\r\n|$)/i', $header, $match)) {
            throw new RuntimeException('WARC block length is missing.');
        }
        $blockOffset = $separator + 4;
        $block = substr($record, $blockOffset, (int)$match[1]);
        $httpSeparator = strpos($block, "\r\n\r\n");
        if ($httpSeparator === false) {
            throw new RuntimeException('Embedded HTTP header separator is missing.');
        }
        return substr($block, $httpSeparator + 4);
    }

    private static function base32(string $bytes): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $buffer = 0;
        $bits = 0;
        $encoded = '';
        foreach (unpack('C*', $bytes) as $byte) {
            $buffer = ($buffer << 8) | $byte;
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $encoded .= $alphabet[($buffer >> $bits) & 31];
            }
            $buffer &= (1 << $bits) - 1;
        }
        if ($bits > 0) {
            $encoded .= $alphabet[($buffer << (5 - $bits)) & 31];
        }
        return $encoded;
    }
}
