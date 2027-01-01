<?php

declare(strict_types=1);

namespace Raasaad\\Resilience;

use JsonException;
use RuntimeException;

final class NpmPackageMetadataConnector
{
    private const HOST = 'registry.npmjs.org';
    private const MAX_BYTES = 10485760;
    private const ACCEPT = 'application/vnd.npm.install-v1+json; q=1.0, application/json; q=0.8, */*';

    public function __construct(private SafeHttpFetcher $fetcher) {}

    /** @return array{name:string,modified:?string,latest_version:?string,version_count:int,metadata_json:string,payload_sha256:string} */
    public function getPackage(string $packageName): array
    {
        if (!$this->validPackageName($packageName)) {
            throw new RuntimeException('Invalid npm package identifier.');
        }

        // npm requires the slash in scoped package names to be percent-encoded.
        $path = str_starts_with($packageName, '@')
            ? '/@' . rawurlencode(substr($packageName, 1, strpos($packageName, '/') - 1)) . '%2F' . rawurlencode(substr($packageName, strpos($packageName, '/') + 1))
            : '/' . rawurlencode($packageName);
        $response = $this->fetcher->fetch(self::HOST, $path, self::MAX_BYTES, true, [
            'Accept: ' . self::ACCEPT,
        ]);
        if ($response['status'] !== 200) {
            throw new RuntimeException('npm package metadata returned a non-success status.');
        }
        $contentType = strtolower(trim(explode(';', (string) ($response['headers']['content-type'] ?? ''), 2)[0]));
        if (!in_array($contentType, ['application/json', 'application/vnd.npm.install-v1+json'], true)) {
            throw new RuntimeException('npm package metadata returned an unexpected content type.');
        }
        try {
            $data = json_decode($response['body'], true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('npm package metadata returned invalid JSON.');
        }
        if (!is_array($data) || array_is_list($data) ||
            !isset($data['name'], $data['versions']) || !is_string($data['name']) ||
            !hash_equals($packageName, $data['name']) || !is_array($data['versions']) ||
            array_is_list($data['versions']) || count($data['versions']) < 1 || count($data['versions']) > 20000) {
            throw new RuntimeException('npm package metadata has an invalid or mismatched shape.');
        }

        $tags = $data['dist-tags'] ?? [];
        if (!is_array($tags) || (isset($tags['latest']) && (!is_string($tags['latest']) ||
            !array_key_exists($tags['latest'], $data['versions'])))) {
            throw new RuntimeException('npm package metadata has invalid distribution tags.');
        }
        foreach ($data['versions'] as $version => $manifest) {
            if (!is_string($version) || $version === '' || strlen($version) > 160 ||
                !is_array($manifest) || ($manifest['name'] ?? null) !== $packageName ||
                ($manifest['version'] ?? null) !== $version) {
                throw new RuntimeException('npm package metadata contains an invalid version manifest.');
            }
            $dist = $manifest['dist'] ?? null;
            if (!is_array($dist) || !isset($dist['tarball']) || !is_string($dist['tarball']) ||
                !$this->validTarballUri($dist['tarball'])) {
                throw new RuntimeException('npm package metadata contains an untrusted tarball URI.');
            }
            if (isset($dist['integrity']) && (!is_string($dist['integrity']) ||
                !preg_match('/^(sha1|sha256|sha384|sha512)-[A-Za-z0-9+\/=]+(?:\?[^\s]+)?$/D', $dist['integrity']))) {
                throw new RuntimeException('npm package metadata contains an invalid integrity value.');
            }
            if (isset($manifest['license']) && ((!is_string($manifest['license']) && !is_array($manifest['license'])) ||
                (is_string($manifest['license']) && strlen($manifest['license']) > 120) ||
                (is_array($manifest['license']) && count($manifest['license']) > 10))) {
                throw new RuntimeException('npm package metadata contains an invalid license field.');
            }
            foreach (['dependencies','optionalDependencies','peerDependencies'] as $field) {
                if (!isset($manifest[$field])) { continue; }
                if (!is_array($manifest[$field]) || count($manifest[$field]) > 2000) {
                    throw new RuntimeException('npm package metadata contains an oversized dependency map.');
                }
                foreach ($manifest[$field] as $dependency => $range) {
                    if (!is_string($dependency) || !$this->validPackageName($dependency) ||
                        !is_string($range) || $range === '' || strlen($range) > 500) {
                        throw new RuntimeException('npm package metadata contains an invalid dependency entry.');
                    }
                }
            }
        }

        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        return [
            'name'=>$packageName,
            'modified'=>isset($data['modified']) && is_string($data['modified']) ? substr($data['modified'], 0, 40) : null,
            'latest_version'=>isset($tags['latest']) ? substr($tags['latest'], 0, 160) : null,
            'version_count'=>count($data['versions']),
            'metadata_json'=>$json,
            'payload_sha256'=>hash('sha256', $json),
        ];
    }

    private function validTarballUri(string $uri): bool
    {
        if (strlen($uri) > 2048 || trim($uri) !== $uri) { return false; }
        $parts = parse_url($uri);
        return is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https' &&
            strtolower((string) ($parts['host'] ?? '')) === self::HOST &&
            (!isset($parts['port']) || $parts['port'] === 443) &&
            !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment']) &&
            isset($parts['path']) && str_starts_with((string) $parts['path'], '/') &&
            App::validRelativePath(str_ireplace('%2f', '/', (string) $parts['path']));
    }

    private function validPackageName(string $name): bool
    {
        if (strlen($name) < 1 || strlen($name) > 214) { return false; }
        $segment = '[A-Za-z0-9][A-Za-z0-9._~-]*';
        return (bool) (preg_match('/^' . $segment . '$/D', $name) ||
            preg_match('/^@[a-z0-9][a-z0-9._~-]*\/' . $segment . '$/D', $name));
    }
}
