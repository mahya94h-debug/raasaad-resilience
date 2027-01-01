<?php

declare(strict_types=1);

namespace Raasaad\\Resilience;

use InvalidArgumentException;

final class CdnProviderRegistry
{
    /** @var array<string,array{id:string,name:string,discovery:string,hosts:list<string>}> */
    private const PROVIDERS = [
        'cdnjs' => [
            'id'=>'cdnjs',
            'name'=>'cdnjs',
            'discovery'=>'official_catalog_api',
            'hosts'=>['api.cdnjs.com','cdnjs.cloudflare.com'],
        ],
        'npm' => [
            'id'=>'npm',
            'name'=>'npm Registry',
            'discovery'=>'official_registry_metadata',
            'hosts'=>['registry.npmjs.org'],
        ],
        'jsdelivr' => [
            'id'=>'jsdelivr',
            'name'=>'jsDelivr',
            'discovery'=>'official_package_metadata_api',
            'hosts'=>['data.jsdelivr.com','cdn.jsdelivr.net'],
        ],
        'unpkg' => [
            'id'=>'unpkg',
            'name'=>'unpkg',
            'discovery'=>'npm_compatibility_surface',
            'hosts'=>['unpkg.com'],
        ],
        'google-fonts' => [
            'id'=>'google-fonts',
            'name'=>'Google Fonts',
            'discovery'=>'official_fonts_catalog_and_css_api',
            'hosts'=>['fonts.googleapis.com','fonts.gstatic.com'],
        ],
        'github-releases' => [
            'id'=>'github-releases',
            'name'=>'GitHub Releases',
            'discovery'=>'official_github_api',
            'hosts'=>['api.github.com','github.com','raw.githubusercontent.com','objects.githubusercontent.com','release-assets.githubusercontent.com'],
        ],
    ];

    /** @return array{id:string,name:string,discovery:string,hosts:list<string>} */
    public function get(string $providerId): array
    {
        $id = strtolower(trim($providerId));
        if (!isset(self::PROVIDERS[$id])) {
            throw new InvalidArgumentException('Unknown CDN provider.');
        }
        return self::PROVIDERS[$id];
    }

    /** @return list<array{id:string,name:string,discovery:string,hosts:list<string>}> */
    public function all(): array
    {
        return array_values(self::PROVIDERS);
    }

    public function allowsSourceUri(string $providerId, string $uri): bool
    {
        try {
            $provider = $this->get($providerId);
        } catch (InvalidArgumentException) {
            return false;
        }
        if ($uri === '' || strlen($uri) > 2048 || trim($uri) !== $uri) {
            return false;
        }
        $parts = parse_url($uri);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' ||
            isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) ||
            isset($parts['query']) || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || !App::validHost($host) || !in_array($host, $provider['hosts'], true)) {
            return false;
        }
        $path = (string) ($parts['path'] ?? '');
        return $path !== '' && !str_contains($path, "\\\\") && !preg_match('/[\\x00-\\x20]/', $path);
    }
}
