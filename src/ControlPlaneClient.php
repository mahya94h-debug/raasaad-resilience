<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use RuntimeException;

final class ControlPlaneClient
{
    private string $baseUrl;
    private string $token;

    public function __construct(string $baseUrl, string $token)
    {
        $parts = parse_url($baseUrl);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https' ||
            !App::validHost(strtolower((string)($parts['host'] ?? ''))) ||
            (isset($parts['port']) && $parts['port'] !== 443) ||
            isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) ||
            !in_array($parts['path'] ?? '', ['', '/'], true) ||
            !preg_match('/^[A-Za-z0-9._~+\/-]{32,512}$/D', $token)) {
            throw new RuntimeException('Invalid control-plane endpoint or worker credential.');
        }
        $this->baseUrl = 'https://' . strtolower($parts['host']);
        $this->token = $token;
    }

    public function claim(): array
    {
        return $this->post('/v1/worker/captures/claim', []);
    }

    public function complete(string $captureId, string $leaseToken, string $sha256): array
    {
        return $this->post('/v1/worker/captures/' . $captureId . '/complete', [
            'leaseToken'=>$leaseToken, 'sha256'=>$sha256,
        ]);
    }

    public function fail(string $captureId, string $leaseToken, string $errorCode): array
    {
        return $this->post('/v1/worker/captures/' . $captureId . '/fail', [
            'leaseToken'=>$leaseToken, 'errorCode'=>$errorCode,
        ]);
    }

    private function post(string $path, array $payload): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The cURL extension is required for control-plane communication.');
        }
        $body = json_encode((object)$payload, JSON_THROW_ON_ERROR);
        $responseBody = '';
        $overflow = false;
        $headerBytes = 0;
        $curl = curl_init($this->baseUrl . $path);
        if ($curl === false) {
            throw new RuntimeException('Cannot initialize control-plane request.');
        }
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headerBytes): int {
                $headerBytes += strlen($line);
                return $headerBytes <= 16384 ? strlen($line) : 0;
            },
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->token,
                'Content-Type: application/json',
                'Accept: application/json',
                'Connection: close',
            ],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$responseBody, &$overflow): int {
                if (strlen($responseBody) + strlen($chunk) > 32768) {
                    $overflow = true;
                    return 0;
                }
                $responseBody .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($curl);
        $error = curl_error($curl);
        $code = curl_errno($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($overflow || $ok === false || $code !== CURLE_OK) {
            throw new RuntimeException('Control-plane request failed: ' . ($error !== '' ? $error : 'response limit exceeded'));
        }
        if ($status === 204) {
            return ['status'=>204, 'body'=>[]];
        }
        try {
            $decoded = json_decode($responseBody, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('Control plane returned invalid JSON.');
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('Control plane returned an invalid response.');
        }
        return ['status'=>$status, 'body'=>$decoded];
    }
}
