<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use RuntimeException;

final class SafeHttpFetcher
{
    private const MAX_REDIRECTS = 5;
    private const CONNECT_TIMEOUT_SECONDS = 5;
    private const TOTAL_TIMEOUT_SECONDS = 20;
    private const MAX_RESPONSE_BYTES = 10485760;

    /** @var callable(string):list<string> */
    private $resolver;

    /** @var callable(string,string,string,int,list<string>):array{status:int,headers:array<string,string>,body:string} */
    private $transport;

    public function __construct(?callable $resolver = null, ?callable $transport = null)
    {
        $this->resolver = $resolver ?? self::resolvePublicAddresses(...);
        $this->transport = $transport ?? $this->curlRequest(...);
    }

    /**
     * Fetch only HTTPS paths on the registered source host.
     *
     * @return array{status:int,headers:array<string,string>,body:string,finalUrl:string,redirects:int}
     */
    public function fetch(string $sourceHost, string $relativePath, int $maxBytes = self::MAX_RESPONSE_BYTES, bool $allowEncodedSlash = false, array $requestHeaders = []): array
    {
        $host = strtolower(trim($sourceHost));
        if (!App::validHost($host) || !self::validFetcherPath($relativePath, $allowEncodedSlash) ||
            $maxBytes < 1 || $maxBytes > self::MAX_RESPONSE_BYTES || count($requestHeaders) > 4) {
            throw new RuntimeException('Invalid source host, path or response limit.');
        }

        foreach ($requestHeaders as $header) {
            $validAccept = is_string($header) && strlen($header) <= 1024 &&
                (bool) preg_match('/^Accept: [A-Za-z0-9._+*;,= \/-]+$/D', $header);
            $validUserAgent = is_string($header) && strlen($header) <= 256 &&
                (bool) preg_match('/^User-Agent: [A-Za-z0-9._+()\/:; +\\-]+$/D', $header);
            if (!$validAccept && !$validUserAgent) {
                throw new RuntimeException('Unsafe outbound request header.');
            }
        }

        $path = $relativePath;
        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            $addresses = ($this->resolver)($host);
            if (!is_array($addresses) || !PublicAddressPolicy::allPublic($addresses)) {
                throw new RuntimeException('Source DNS answer is empty, oversized or contains a non-public address.');
            }
            $ip = $addresses[0];
            $response = ($this->transport)($host, $path, $ip, $maxBytes, $requestHeaders);
            if (!is_array($response) || !isset($response['status'], $response['headers'], $response['body']) ||
                !is_int($response['status']) || !is_array($response['headers']) || !is_string($response['body'])) {
                throw new RuntimeException('HTTP transport returned an invalid response.');
            }
            if (strlen($response['body']) > $maxBytes) {
                throw new RuntimeException('HTTP response exceeded the configured byte limit.');
            }

            if (!in_array($response['status'], [301, 302, 303, 307, 308], true)) {
                return [
                    'status'=>$response['status'],
                    'headers'=>$response['headers'],
                    'body'=>$response['body'],
                    'finalUrl'=>'https://' . $host . $path,
                    'redirects'=>$redirects,
                ];
            }
            if ($redirects === self::MAX_REDIRECTS) {
                throw new RuntimeException('HTTP redirect limit exceeded.');
            }
            $location = $response['headers']['location'] ?? '';
            if (!is_string($location) || $location === '') {
                throw new RuntimeException('Redirect response did not include a location.');
            }
            $path = self::safeRedirectPath($host, $path, $location, $allowEncodedSlash);
        }
        throw new RuntimeException('HTTP redirect processing failed.');
    }

    /** @return list<string> */
    private static function resolvePublicAddresses(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (!is_array($records)) {
            return [];
        }
        $addresses = [];
        foreach ($records as $record) {
            if (isset($record['ip']) && is_string($record['ip'])) {
                $addresses[] = $record['ip'];
            }
            if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }
        return array_values(array_unique($addresses));
    }

    private function curlRequest(string $host, string $path, string $ip, int $maxBytes, array $requestHeaders = []): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The cURL extension is required by the safe HTTP transport.');
        }
        $url = 'https://' . $host . $path;
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('Cannot initialize HTTP transport.');
        }
        $body = '';
        $headers = [];
        $status = 0;
        $overflow = false;
        $headerBytes = 0;
        $pinnedAddress = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        $resolve = $host . ':443:' . $pinnedAddress;
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_RESOLVE => [$resolve],
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::TOTAL_TIMEOUT_SECONDS,
            CURLOPT_LOW_SPEED_LIMIT => 128,
            CURLOPT_LOW_SPEED_TIME => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_HTTPGET => true,
            CURLOPT_USERAGENT => 'RaaSaaD-Crawler/1.0',
            CURLOPT_HTTPHEADER => array_merge($requestHeaders !== [] ? $requestHeaders : ['Accept: text/html,application/xhtml+xml,text/plain;q=0.9,*/*;q=0.1'], ['Connection: close']),
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers, &$status, &$headerBytes): int {
                $length = strlen($line);
                $headerBytes += $length;
                if ($headerBytes > 32768) { return 0; }
                if (preg_match('~^HTTP/\S+\s+(\d{3})~i', trim($line), $match)) {
                    $status = (int) $match[1];
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }
                return $length;
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$overflow, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $overflow = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($curl);
        $error = curl_error($curl);
        $code = curl_errno($curl);
        if ($status === 0) {
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        }
        curl_close($curl);
        if ($overflow) {
            throw new RuntimeException('HTTP response exceeded the configured byte limit.');
        }
        if ($ok === false || $code !== CURLE_OK) {
            throw new RuntimeException('Pinned HTTPS request failed: ' . ($error !== '' ? $error : 'transport error'));
        }
        return ['status'=>$status, 'headers'=>$headers, 'body'=>$body];
    }

    private static function validFetcherPath(string $path, bool $allowEncodedSlash): bool
    {
        if (!$allowEncodedSlash) {
            return App::validRelativePath($path);
        }
        // Scoped npm package identifiers require exactly this one encoded separator.
        if (preg_match('/%(?!2f)/i', $path)) {
            return false;
        }
        return App::validRelativePath(str_ireplace('%2f', '/', $path));
    }

    private static function safeRedirectPath(string $host, string $currentPath, string $location, bool $allowEncodedSlash = false): string
    {
        if ($location === '' || strlen($location) > 4096 ||
            preg_match('/[\x00-\x20\x7F]/', $location) || str_contains($location, '#') ||
            str_starts_with($location, '//')) {
            throw new RuntimeException('Unsafe redirect location.');
        }
        if (str_starts_with($location, 'https://')) {
            $parts = parse_url($location);
            if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' ||
                strtolower((string) ($parts['host'] ?? '')) !== $host ||
                (isset($parts['port']) && $parts['port'] !== 443) ||
                isset($parts['user']) || isset($parts['pass'])) {
                throw new RuntimeException('Cross-origin or non-HTTPS redirects are forbidden.');
            }
            $path = (string) ($parts['path'] ?? '/');
            if (isset($parts['query'])) {
                $path .= '?' . $parts['query'];
            }
        } elseif (str_starts_with($location, '/')) {
            $path = $location;
        } elseif (str_starts_with($location, '?')) {
            $basePath = (string) (parse_url($currentPath, PHP_URL_PATH) ?: '/');
            $path = $basePath . $location;
        } else {
            throw new RuntimeException('Only absolute-path or same-origin HTTPS redirects are supported.');
        }
        if (!self::validFetcherPath($path, $allowEncodedSlash)) {
            throw new RuntimeException('Redirect path failed path validation.');
        }
        return $path;
    }
}
