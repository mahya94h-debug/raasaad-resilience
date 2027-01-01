<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use JsonException;
use RuntimeException;

final class JsDelivrDataConnector
{
    private const API_HOST = 'data.jsdelivr.com';
    private const MAX_RESPONSE_BYTES = 10485760;
    private const MAX_FILES = 20000;
    private const MAX_PACKAGE_BYTES = 104857600;
    private const MAX_GITHUB_PACKAGE_BYTES = 52428800;

    public function __construct(private SafeHttpFetcher $fetcher) {}

    /** @return array{type:string,name:string,version:string,default:?string,files:list<array{name:string,sha256_base64:string,size:int}>,entrypoints:array<string,array{file:string,guessed:bool}>} */
    public function getNpmVersion(string $package, string $version): array
    {
        $this->assertNpmCoordinate($package,$version);
        $data=$this->fetchJson($this->npmVersionPath($package,$version).'?structure=flat');
        if (($data['type']??null)!=='npm' || ($data['name']??null)!==$package ||
            ($data['version']??null)!==$version || !array_key_exists('default',$data) ||
            !is_array($data['files']??null) || !array_is_list($data['files']) ||
            count($data['files'])>self::MAX_FILES) {
            throw new RuntimeException('jsDelivr package metadata is incomplete or mismatched.');
        }
        $files=$this->validateFiles($data['files']);
        $seen=array_fill_keys(array_column($files,'name'),true);
        $default=$data['default'];
        if ($default!==null && (!is_string($default) || !$this->validPackagePath($default) || !isset($seen[$default]))) {
            throw new RuntimeException('jsDelivr default path is unsafe or absent from the file manifest.');
        }
        $entrypoints=$this->getNpmEntrypoints($package,$version);
        foreach($entrypoints as $entrypoint) {
            if(!isset($seen[$entrypoint['file']])) {
                throw new RuntimeException('jsDelivr entrypoint is absent from the exact-version file manifest.');
            }
        }
        return ['type'=>'npm','name'=>$package,'version'=>$version,'default'=>$default,'files'=>$files,'entrypoints'=>$entrypoints];
    }

    /** @return array<string,array{file:string,guessed:bool}> */
    public function getNpmEntrypoints(string $package,string $version): array
    {
        $this->assertNpmCoordinate($package,$version);
        $data=$this->fetchJson($this->npmVersionPath($package,$version).'/entrypoints');
        $items=$data['entrypoints']??null;
        if(!is_array($items) || ($items!==[] && array_is_list($items))) {
            throw new RuntimeException('jsDelivr entrypoint response has an invalid shape.');
        }
        $result=[];
        foreach(['js','css'] as $kind) {
            if(!array_key_exists($kind,$items)) continue;
            $entry=$items[$kind];
            if(!is_array($entry) || !is_string($entry['file']??null) ||
                !$this->validPackagePath($entry['file']) || !is_bool($entry['guessed']??null)) {
                throw new RuntimeException('jsDelivr entrypoint metadata is invalid.');
            }
            $result[$kind]=['file'=>$entry['file'],'guessed'=>$entry['guessed']];
        }
        return $result;
    }

    /** @return array{type:string,name:string,version:string,default:?string,files:list<array{name:string,sha256_base64:string,size:int}>} */
    public function getGitHubVersion(string $owner,string $repository,string $version): array
    {
        if(!$this->validGitHubSegment($owner) || !$this->validGitHubSegment($repository) || !$this->validGitRef($version)) {
            throw new RuntimeException('Invalid GitHub repository or immutable version coordinate.');
        }
        $name=$owner.'/'.$repository;
        $path='/v1/packages/gh/'.rawurlencode($owner).'/'.rawurlencode($repository).'@'.rawurlencode($version).'?structure=flat';
        $data=$this->fetchJson($path);
        if(($data['type']??null)!=='gh' || ($data['name']??null)!==$name ||
            ($data['version']??null)!==$version || !array_key_exists('default',$data) ||
            !is_array($data['files']??null) || !array_is_list($data['files']) || count($data['files'])>self::MAX_FILES) {
            throw new RuntimeException('jsDelivr GitHub metadata is incomplete or mismatched.');
        }
        $files=$this->validateFiles($data['files'],self::MAX_GITHUB_PACKAGE_BYTES);
        $default=$data['default'];
        if($default!==null && (!is_string($default) || !$this->validPackagePath($default) ||
            !in_array($default,array_column($files,'name'),true))) {
            throw new RuntimeException('jsDelivr GitHub default path is unsafe or absent from the manifest.');
        }
        return ['type'=>'gh','name'=>$name,'version'=>$version,'default'=>$default,'files'=>$files];
    }

    private function validateFiles(array $input,int $maxPackageBytes=self::MAX_PACKAGE_BYTES): array
    {
        if(count($input)>self::MAX_FILES) throw new RuntimeException('jsDelivr file manifest exceeds the entry limit.');
        $files=[]; $seen=[]; $totalBytes=0;
        foreach($input as $file) {
            if(!is_array($file) || !is_string($file['name']??null) || !$this->validPackagePath($file['name']) ||
                !is_string($file['hash']??null) || !is_int($file['size']??null) || $file['size']<0 ||
                $file['size']>$maxPackageBytes || isset($seen[$file['name']])) {
                throw new RuntimeException('jsDelivr file manifest contains an invalid entry.');
            }
            $raw=base64_decode($file['hash'],true);
            if($raw===false || strlen($raw)!==32) throw new RuntimeException('jsDelivr file manifest contains an invalid SHA-256 digest.');
            $totalBytes+=$file['size'];
            if($totalBytes>$maxPackageBytes) throw new RuntimeException('jsDelivr package exceeds the provider-specific metadata ceiling.');
            $seen[$file['name']]=true;
            $files[]=['name'=>$file['name'],'sha256_base64'=>$file['hash'],'size'=>$file['size']];
        }
        return $files;
    }

    private function fetchJson(string $path): array
    {
        $response=$this->fetcher->fetch(self::API_HOST,$path,self::MAX_RESPONSE_BYTES,false,[
            'Accept: application/json',
            'User-Agent: RaaSaaD-CDN-Mirror/1.0 (+https://raasaad.ir/)',
        ]);
        if($response['status']!==200) throw new RuntimeException('jsDelivr metadata API returned a non-success status.',(int)$response['status']);
        try { $data=json_decode($response['body'],true,48,JSON_THROW_ON_ERROR); }
        catch(JsonException) { throw new RuntimeException('jsDelivr metadata API returned invalid JSON.'); }
        if(!is_array($data) || array_is_list($data)) throw new RuntimeException('jsDelivr metadata API returned an invalid JSON object.');
        return $data;
    }

    private function npmVersionPath(string $package,string $version): string
    {
        if(str_starts_with($package,'@')) {
            [$scope,$name]=explode('/',substr($package,1),2);
            return '/v1/packages/npm/@'.rawurlencode($scope).'/'.rawurlencode($name).'@'.rawurlencode($version);
        }
        return '/v1/packages/npm/'.rawurlencode($package).'@'.rawurlencode($version);
    }

    private function assertNpmCoordinate(string $package,string $version): void
    {
        $nameOk=preg_match('/^(?:[a-z0-9][a-z0-9._-]{0,213}|@[a-z0-9][a-z0-9._-]{0,213}\/[a-z0-9][a-z0-9._-]{0,213})$/D',$package);
        $versionOk=preg_match('/^(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/D',$version);
        if(!$nameOk || !$versionOk) throw new RuntimeException('jsDelivr lookup requires a valid npm package and exact semver version.');
    }

    private function validGitHubSegment(string $value): bool
    {
        return strlen($value)<=100 && (bool)preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?$/D',$value);
    }

    private function validGitRef(string $value): bool
    {
        return strlen($value)<=160 && (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]*$/D',$value) &&
            !str_contains($value,'..') && !str_ends_with($value,'.');
    }

    private function validPackagePath(string $path): bool
    {
        return strlen($path)<=1024 && str_starts_with($path,'/') && !str_contains($path,'\\') &&
            !str_contains($path,'?') && !str_contains($path,'#') && App::validRelativePath($path);
    }
}
