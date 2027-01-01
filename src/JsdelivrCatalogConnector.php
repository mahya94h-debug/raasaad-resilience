<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use JsonException;
use RuntimeException;

final class JsdelivrCatalogConnector
{
    private const API_HOST = 'data.jsdelivr.com';
    private const MAX_API_BYTES = 10485760;
    private const MAX_TREE_NODES = 20000;

    public function __construct(private SafeHttpFetcher $fetcher)
    {
    }

    /** @return array{name:string,tags:array<string,string>,versions:list<string>} */
    public function getPackageMetadata(string $package): array
    {
        $this->assertPackage($package);
        $path = '/v1/packages/npm/' . $this->packagePath($package);
        $payload = $this->fetchJson($path);
        if (($payload['type'] ?? null) !== 'npm' || ($payload['name'] ?? null) !== $package ||
            !is_array($payload['versions'] ?? null) || !is_array($payload['tags'] ?? null)) {
            throw new RuntimeException('jsDelivr returned an invalid npm package metadata response.');
        }
        $versions = [];
        foreach ($payload['versions'] as $entry) {
            if (!is_array($entry) || !is_string($entry['version'] ?? null) ||
                !$this->validVersion($entry['version'])) {
                continue;
            }
            $versions[] = $entry['version'];
        }
        $tags = [];
        foreach ($payload['tags'] as $tag=>$version) {
            if (is_string($tag) && is_string($version) && $this->validVersion($version)) {
                $tags[$tag] = $version;
            }
        }
        return ['name'=>$package,'tags'=>$tags,'versions'=>array_values(array_unique($versions))];
    }

    /** @return array{version:string,default:?string,files:list<array{path:string,hash:string,size:int}>} */
    public function getVersionFiles(string $package, string $version): array
    {
        $this->assertPackage($package);
        if (!$this->validVersion($version)) {
            throw new RuntimeException('Invalid jsDelivr npm version.');
        }
        $payload = $this->fetchJson($this->packageVersionPath($package,$version));
        if (($payload['type'] ?? null) !== 'npm' || ($payload['name'] ?? null) !== $package ||
            ($payload['version'] ?? null) !== $version || !is_array($payload['files'] ?? null)) {
            throw new RuntimeException('jsDelivr returned an invalid npm package file manifest.');
        }
        $files = [];
        $visited = 0;
        $this->flattenFiles($payload['files'],'',$files,$visited,0);
        $default = $payload['default'] ?? null;
        if ($default !== null && (!is_string($default) || !$this->validFilePath(ltrim($default,'/')))) {
            $default = null;
        }
        return ['version'=>$version,'default'=>is_string($default)?ltrim($default,'/'):null,'files'=>$files];
    }

    /** @return array{js:?string,css:?string} */
    public function getEntrypoints(string $package, string $version): array
    {
        $this->assertPackage($package);
        if (!$this->validVersion($version)) {
            throw new RuntimeException('Invalid jsDelivr npm version.');
        }
        $payload = $this->fetchJson($this->packageVersionPath($package,$version) . '/entrypoints', true);
        $entrypoints = is_array($payload['entrypoints'] ?? null) ? $payload['entrypoints'] : [];
        $result = ['js'=>null,'css'=>null];
        foreach (['js','css'] as $type) {
            $file = $entrypoints[$type]['file'] ?? null;
            if (is_string($file) && $this->validFilePath(ltrim($file,'/'))) {
                $result[$type] = ltrim($file,'/');
            }
        }
        return $result;
    }

    /** @return array<string,mixed> */
    private function fetchJson(string $path, bool $allowNotFound = false): array
    {
        $response = $this->fetcher->fetch(self::API_HOST,$path,self::MAX_API_BYTES,false,[
            'Accept: application/json',
            'User-Agent: RaaSaaD CDN mirror metadata sync (+https://raasaad.ir/)',
        ]);
        if ($allowNotFound && $response['status'] === 404) {
            return [];
        }
        if ($response['status'] === 403) {
            throw new RuntimeException('jsDelivr refused the package file listing; package size or API policy limit may apply.');
        }
        if ($response['status'] !== 200) {
            throw new RuntimeException('jsDelivr metadata API returned HTTP ' . $response['status'] . '.');
        }
        try {
            $payload = json_decode($response['body'],true,64,JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('jsDelivr metadata API returned invalid JSON.');
        }
        if (!is_array($payload)) {
            throw new RuntimeException('jsDelivr metadata API response must be an object.');
        }
        return $payload;
    }

    /** @param list<array{path:string,hash:string,size:int}> $files */
    private function flattenFiles(array $nodes,string $prefix,array &$files,int &$visited,int $depth): void
    {
        if ($depth>32) {
            throw new RuntimeException('jsDelivr package tree exceeded the maximum nesting depth.');
        }
        foreach ($nodes as $node) {
            $visited++;
            if ($visited>self::MAX_TREE_NODES || !is_array($node) || !is_string($node['name']??null)) {
                throw new RuntimeException('jsDelivr file tree exceeded its structural limit or contained an invalid node.');
            }
            $name=$node['name'];
            if (($node['type']??null)===null && isset($node['hash'],$node['size'])) {
                $flatPath=ltrim($name,'/');
                $this->appendFile($flatPath,$node,$files);
                continue;
            }
            if ($name==='' || str_contains($name,'/') || str_contains($name,'\\') ||
                $name==='.' || $name==='..' || preg_match('/[\\x00-\\x1F\\x7F]/',$name)) {
                throw new RuntimeException('jsDelivr returned an unsafe file tree entry.');
            }
            $path=$prefix===''?$name:$prefix.'/'.$name;
            if (($node['type']??null)==='directory') {
                if (!is_array($node['files']??null)) {
                    throw new RuntimeException('jsDelivr directory entry has no file list.');
                }
                $this->flattenFiles($node['files'],$path,$files,$visited,$depth+1);
                continue;
            }
            if (($node['type']??null)!=='file') {
                continue;
            }
            $this->appendFile($path,$node,$files);
        }
    }

    /** @param list<array{path:string,hash:string,size:int}> $files */
    private function appendFile(string $path,array $node,array &$files): void
    {
        if (!$this->validFilePath($path) || !is_string($node['hash']??null) ||
            !is_int($node['size']??null) || $node['size']<0 || $node['size']>157286400) {
            return;
        }
        $hash=base64_decode($node['hash'],true);
        if ($hash===false || strlen($hash)!==32) {
            return;
        }
        $files[]=['path'=>$path,'hash'=>$node['hash'],'size'=>$node['size']];
    }

    private function packagePath(string $package): string
    {
        if (str_starts_with($package,'@')) {
            [$scope,$name] = explode('/',$package,2);
            return rawurlencode($scope) . '/' . rawurlencode($name);
        }
        return rawurlencode($package);
    }

    private function packageVersionPath(string $package, string $version): string
    {
        if (str_starts_with($package,'@')) {
            [$scope,$name] = explode('/',$package,2);
            return '/v1/packages/npm/' . rawurlencode($scope) . '/' . rawurlencode($name) . '@' . rawurlencode($version);
        }
        return '/v1/packages/npm/' . rawurlencode($package) . '@' . rawurlencode($version);
    }

    private function assertPackage(string $package): void
    {
        $segment='[a-z0-9][a-z0-9._~-]*';
        if (strlen($package)>214 || !(
            preg_match('#^'.$segment.'$#D',$package) ||
            preg_match('#^@[a-z0-9][a-z0-9._~-]*/'.$segment.'$#D',$package)
        )) {
            throw new RuntimeException('Invalid npm package coordinate for jsDelivr.');
        }
    }

    private function validVersion(string $version): bool
    {
        return strlen($version)<=160 && (bool)preg_match(
            '#^(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)(?:-[0-9A-Za-z.-]+)?(?:\\+[0-9A-Za-z.-]+)?$#D',
            $version
        );
    }

    private function validFilePath(string $path): bool
    {
        if ($path==='' || strlen($path)>1024 || str_starts_with($path,'/') ||
            str_contains($path,'\\') || preg_match('/[\\x00-\\x1F\\x7F]/',$path) ||
            preg_match('/%(?:2f|5c|25)/i',$path)) {
            return false;
        }
        foreach (explode('/',$path) as $segment) {
            if ($segment==='' || $segment==='.' || $segment==='..') {
                return false;
            }
        }
        return true;
    }
}
