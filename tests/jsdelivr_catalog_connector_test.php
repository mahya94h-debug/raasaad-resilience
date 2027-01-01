<?php

declare(strict_types=1);

use Raasaad\Resilience\JsdelivrCatalogConnector;
use Raasaad\Resilience\SafeHttpFetcher;

function jsdelivrCatalogConnectorTests(): void
{
    $shaA=base64_encode(hash('sha256','jsdelivr-file-a',true));
    $shaB=base64_encode(hash('sha256','jsdelivr-file-b',true));
    $requests=[];
    $fetcher=new SafeHttpFetcher(
        static fn (string $host): array => ['93.184.216.34'],
        static function (string $host,string $path,string $ip,int $maxBytes,array $headers) use (&$requests,$shaA,$shaB): array {
            $requests[]=['host'=>$host,'path'=>$path,'headers'=>$headers];
            if ($path==='/v1/packages/npm/bootstrap') {
                return ['status'=>200,'headers'=>[],'body'=>json_encode([
                    'type'=>'npm','name'=>'bootstrap','tags'=>['latest'=>'5.3.3'],
                    'versions'=>[['version'=>'5.3.3'],['version'=>'5.2.0']],
                ],JSON_THROW_ON_ERROR)];
            }
            if ($path==='/v1/packages/npm/bootstrap@5.3.3') {
                return ['status'=>200,'headers'=>[],'body'=>json_encode([
                    'type'=>'npm','name'=>'bootstrap','version'=>'5.3.3','default'=>'dist/index.js',
                    'files'=>[
                        ['type'=>'directory','name'=>'dist','files'=>[
                            ['type'=>'file','name'=>'index.js','hash'=>$shaA,'size'=>123],
                            ['type'=>'file','name'=>'style.css','hash'=>$shaB,'size'=>456],
                        ]],
                        ['type'=>'file','name'=>'README.md','hash'=>$shaA,'size'=>100],
                    ],
                ],JSON_THROW_ON_ERROR)];
            }
            if ($path==='/v1/packages/npm/bootstrap@5.3.3/entrypoints') {
                return ['status'=>200,'headers'=>[],'body'=>json_encode([
                    'entrypoints'=>[
                        'js'=>['file'=>'/dist/index.js','guessed'=>false],
                        'css'=>['file'=>'/dist/style.css','guessed'=>false],
                    ],
                ],JSON_THROW_ON_ERROR)];
            }
            if ($path==='/v1/packages/npm/%40scope/package') {
                return ['status'=>200,'headers'=>[],'body'=>json_encode([
                    'type'=>'npm','name'=>'@scope/package','tags'=>['latest'=>'1.0.0'],
                    'versions'=>[['version'=>'1.0.0']],
                ],JSON_THROW_ON_ERROR)];
            }
            if ($path==='/v1/packages/npm/oversized') {
                return ['status'=>403,'headers'=>[],'body'=>''];
            }
            return ['status'=>404,'headers'=>[],'body'=>'{}'];
        }
    );
    $connector=new JsdelivrCatalogConnector($fetcher);
    $package=$connector->getPackageMetadata('bootstrap');
    if ($package['name']!=='bootstrap' || $package['tags']['latest']!=='5.3.3' ||
        $package['versions']!==['5.3.3','5.2.0']) {
        throw new RuntimeException('jsDelivr package metadata must preserve exact versions and tags.');
    }
    $files=$connector->getVersionFiles('bootstrap','5.3.3');
    if ($files['default']!=='dist/index.js' || count($files['files'])!==3 ||
        $files['files'][0]['path']!=='dist/index.js' || $files['files'][0]['hash']!==$shaA) {
        throw new RuntimeException('jsDelivr recursive file metadata must flatten safely with SHA-256 hashes.');
    }
    $entrypoints=$connector->getEntrypoints('bootstrap','5.3.3');
    if ($entrypoints['js']!=='dist/index.js' || $entrypoints['css']!=='dist/style.css') {
        throw new RuntimeException('jsDelivr entrypoints must be normalized to package-relative paths.');
    }
    $scoped=$connector->getPackageMetadata('@scope/package');
    if ($scoped['name']!=='@scope/package') {
        throw new RuntimeException('jsDelivr scoped package discovery must preserve the exact scope coordinate.');
    }
    $userAgentFound=false;
    foreach ($requests as $request) {
        foreach ($request['headers'] as $header) {
            if (str_starts_with($header,'User-Agent: RaaSaaD')) { $userAgentFound=true; }
        }
    }
    if (!$userAgentFound) {
        throw new RuntimeException('jsDelivr metadata requests must identify the RaaSaaD mirror client.');
    }

    try {
        $connector->getPackageMetadata('../invalid');
        throw new RuntimeException('invalid jsDelivr package coordinates must be rejected.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='invalid jsDelivr package coordinates must be rejected.') { throw $e; }
    }
    try {
        $connector->getPackageMetadata('oversized');
        throw new RuntimeException('jsDelivr API 403 package limits must be surfaced.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='jsDelivr API 403 package limits must be surfaced.') { throw $e; }
        if (!str_contains($e->getMessage(),'refused the package file listing')) { throw $e; }
    }
}
