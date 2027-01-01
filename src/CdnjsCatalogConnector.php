<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use JsonException;
use RuntimeException;

final class CdnjsCatalogConnector
{
    private const API_HOST = 'api.cdnjs.com';
    private const MAX_RESPONSE_BYTES = 2097152;
    private const MAX_CATALOG_RESPONSE_BYTES = 10485760;

    public function __construct(private SafeHttpFetcher $fetcher) {}

    /** @return array{total:int,available:int,names:list<string>} */
    public function listLibraries(): array
    {
        // The official endpoint documents a complete browse response, not offset pagination.
        // Fetch one bounded catalog snapshot and checkpoint our deterministic local traversal.
        $data = $this->fetchJson('/libraries?fields=name', self::MAX_CATALOG_RESPONSE_BYTES);
        if (!isset($data['results']) || !is_array($data['results']) || !array_is_list($data['results'])) {
            throw new RuntimeException('cdnjs catalog response has an invalid results collection.');
        }
        $names = [];
        foreach ($data['results'] as $entry) {
            if (!is_array($entry) || !isset($entry['name']) || !is_string($entry['name']) ||
                !$this->validLibraryName($entry['name'])) {
                throw new RuntimeException('cdnjs catalog contains an invalid library entry.');
            }
            $names[$entry['name']] = true;
        }
        $names = array_keys($names);
        sort($names, SORT_STRING);
        $total = $data['total'] ?? count($names);
        $available = $data['available'] ?? $total;
        if (!is_int($total) || !is_int($available) || $total !== count($names) || $available !== $total) {
            throw new RuntimeException('cdnjs catalog response is incomplete or has inconsistent result counts.');
        }
        return ['total'=>$total,'available'=>$available,'names'=>$names];
    }

    /** @return array{total:int,available:int,results:list<array{name:string,latest_url:?string,version:?string,description:?string}>} */
    public function searchLibraries(string $query, int $limit = 50): array
    {
        $query = trim($query);
        if ($query === '' || strlen($query) > 120 || preg_match('/[\x00-\x1F\x7F]/', $query) ||
            $limit < 1 || $limit > 100) {
            throw new RuntimeException('Invalid cdnjs search query or limit.');
        }
        $fields = 'name,version,description';
        $path = '/libraries?' . http_build_query(
            ['search'=>$query,'limit'=>$limit,'fields'=>$fields],
            '',
            '&',
            PHP_QUERY_RFC3986
        );
        $data = $this->fetchJson($path);
        if (!isset($data['results']) || !is_array($data['results']) || !array_is_list($data['results'])) {
            throw new RuntimeException('cdnjs search response has an invalid results collection.');
        }
        $results = [];
        $registry = new CdnProviderRegistry();
        foreach ($data['results'] as $entry) {
            if (!is_array($entry) || !isset($entry['name']) || !is_string($entry['name']) ||
                !$this->validLibraryName($entry['name'])) {
                throw new RuntimeException('cdnjs search response contains an invalid library entry.');
            }
            $results[] = [
                'name'=>$entry['name'],
                'latest_url'=>isset($entry['latest']) && is_string($entry['latest']) && $registry->allowsSourceUri('cdnjs', $entry['latest']) ? $entry['latest'] : null,
                'version'=>isset($entry['version']) && is_string($entry['version']) ? $entry['version'] : null,
                'description'=>isset($entry['description']) && is_string($entry['description']) ? $entry['description'] : null,
            ];
        }
        $total = $data['total'] ?? count($results);
        $available = $data['available'] ?? $total;
        if (!is_int($total) || !is_int($available) || $total < count($results) || $available < $total) {
            throw new RuntimeException('cdnjs search response has invalid result counts.');
        }
        return ['total'=>$total,'available'=>$available,'results'=>$results];
    }

    /** @return array{name:string,version:?string,versions:list<string>,license:mixed,description:?string,homepage:?string,repository:mixed} */
    public function getLibrary(string $name): array
    {
        if (!$this->validLibraryName($name)) {
            throw new RuntimeException('Invalid cdnjs library name.');
        }
        $fields = 'name,version,versions,license,description,homepage,repository';
        $data = $this->fetchJson('/libraries/' . rawurlencode($name) . '?fields=' . rawurlencode($fields));
        if (!isset($data['name']) || $data['name'] !== $name ||
            !isset($data['versions']) || !is_array($data['versions']) || !array_is_list($data['versions'])) {
            throw new RuntimeException('cdnjs library response is incomplete or mismatched.');
        }
        $versions = [];
        foreach ($data['versions'] as $version) {
            if (!is_string($version) || !$this->validExactVersion($version)) {
                throw new RuntimeException('cdnjs library response contains an invalid version.');
            }
            $versions[] = $version;
        }
        return [
            'name'=>$name,
            'version'=>isset($data['version']) && is_string($data['version']) && $this->validExactVersion($data['version']) ? $data['version'] : null,
            'versions'=>array_values(array_unique($versions)),
            'license'=>$data['license'] ?? null,
            'description'=>isset($data['description']) && is_string($data['description']) ? $data['description'] : null,
            'homepage'=>isset($data['homepage']) && is_string($data['homepage']) ? $data['homepage'] : null,
            'repository'=>$data['repository'] ?? null,
        ];
    }

    /** @return array{name:string,version:string,files:list<array{path:string,sri:?string}>,license:mixed} */
    public function getVersionFiles(string $name, string $version): array
    {
        if (!$this->validLibraryName($name) || !$this->validExactVersion($version)) {
            throw new RuntimeException('A library name and exact immutable version are required.');
        }
        $fields = 'name,version,files,sri,license';
        $data = $this->fetchJson(
            '/libraries/' . rawurlencode($name) . '/' . rawurlencode($version) . '?fields=' . rawurlencode($fields)
        );
        if (($data['name'] ?? null) !== $name || ($data['version'] ?? null) !== $version ||
            !isset($data['files']) || !is_array($data['files']) || !array_is_list($data['files'])) {
            throw new RuntimeException('cdnjs version response is incomplete or mismatched.');
        }
        $sriMap = $data['sri'] ?? [];
        if (!is_array($sriMap)) {
            throw new RuntimeException('cdnjs version SRI metadata is invalid.');
        }
        $files = [];
        $seenFiles = [];
        foreach ($data['files'] as $file) {
            if (!is_string($file) || $file === '' || strlen($file) > 1024 ||
                str_starts_with($file, '/') || isset($seenFiles[$file]) ||
                str_contains($file, '?') || str_contains($file, '#') || !App::validRelativePath('/' . $file)) {
                throw new RuntimeException('cdnjs version response contains an unsafe file path.');
            }
            $seenFiles[$file] = true;
            $sri = $sriMap[$file] ?? null;
            if ($sri !== null && (!is_string($sri) ||
                !preg_match('/^sha(?:256|384|512)-[A-Za-z0-9+\/=]+$/D', $sri))) {
                throw new RuntimeException('cdnjs version response contains an invalid SRI value.');
            }
            $files[] = ['path'=>$file,'sri'=>$sri];
        }
        return ['name'=>$name,'version'=>$version,'files'=>$files,'license'=>$data['license'] ?? null];
    }

    private function fetchJson(string $path, int $maxBytes = self::MAX_RESPONSE_BYTES): array
    {
        $response = $this->fetcher->fetch(self::API_HOST, $path, $maxBytes);
        if ($response['status'] !== 200) {
            throw new RuntimeException('cdnjs API returned a non-success status.');
        }
        try {
            $data = json_decode($response['body'], true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('cdnjs API returned invalid JSON.');
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new RuntimeException('cdnjs API returned an invalid JSON object.');
        }
        return $data;
    }

    private function validLibraryName(string $name): bool
    {
        return strlen($name) <= 200 && (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $name);
    }

    private function validExactVersion(string $version): bool
    {
        return strlen($version) <= 160 && (bool) preg_match('/^[0-9][A-Za-z0-9.+_-]*$/D', $version);
    }
}
