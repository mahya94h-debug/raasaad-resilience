<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use RuntimeException;

final class WarcResponseWriter
{
    private const HOP_BY_HOP_HEADERS = [
        'connection', 'keep-alive', 'proxy-authenticate', 'proxy-authorization',
        'te', 'trailer', 'transfer-encoding', 'upgrade', 'content-length',
    ];

    public function encode(string $targetUri, int $status, array $headers, string $body): string
    {
        $parts = parse_url($targetUri);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https' ||
            !App::validHost(strtolower((string)($parts['host'] ?? ''))) ||
            (isset($parts['port']) && $parts['port'] !== 443) ||
            isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) ||
            preg_match('/[\x00-\x20\x7F]/', $targetUri) ||
            $status < 100 || $status > 599) {
            throw new RuntimeException('Invalid WARC target URI or HTTP status.');
        }

        $reason = self::reasonPhrase($status);
        $http = 'HTTP/1.1 ' . $status . ' ' . $reason . "\r\n";
        foreach ($headers as $name => $value) {
            if (!is_string($name) || !is_string($value) ||
                !preg_match('/^[!#$%&\'*+.^_|~0-9A-Za-z-]+$/D', $name) ||
                preg_match('/[\r\n\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) ||
                in_array(strtolower($name), self::HOP_BY_HOP_HEADERS, true)) {
                continue;
            }
            $http .= $name . ': ' . $value . "\r\n";
        }
        $http .= 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body;

        $recordId = self::uuid();
        $date = gmdate('Y-m-d\TH:i:s\Z');
        $blockDigest = self::base32(hash('sha256', $http, true));
        $payloadDigest = self::base32(hash('sha256', $body, true));
        $warcHeader = "WARC/1.1\r\n"
            . "WARC-Type: response\r\n"
            . "WARC-Record-ID: <urn:uuid:" . $recordId . ">\r\n"
            . "WARC-Date: " . $date . "\r\n"
            . "WARC-Target-URI: " . $targetUri . "\r\n"
            . "WARC-Block-Digest: sha256:" . $blockDigest . "\r\n"
            . "WARC-Payload-Digest: sha256:" . $payloadDigest . "\r\n"
            . "Content-Type: application/http; msgtype=response\r\n"
            . "Content-Length: " . strlen($http) . "\r\n\r\n";
        return $warcHeader . $http . "\r\n\r\n";
    }

    private static function reasonPhrase(int $status): string
    {
        return match ($status) {
            200 => 'OK', 201 => 'Created', 202 => 'Accepted', 204 => 'No Content',
            301 => 'Moved Permanently', 302 => 'Found', 303 => 'See Other',
            304 => 'Not Modified', 307 => 'Temporary Redirect', 308 => 'Permanent Redirect',
            400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden',
            404 => 'Not Found', 408 => 'Request Timeout', 410 => 'Gone',
            429 => 'Too Many Requests', 500 => 'Internal Server Error',
            502 => 'Bad Gateway', 503 => 'Service Unavailable', 504 => 'Gateway Timeout',
            default => 'Response',
        };
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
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
