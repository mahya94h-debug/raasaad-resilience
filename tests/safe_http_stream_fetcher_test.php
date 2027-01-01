<?php

declare(strict_types=1);

use Raasaad\\Resilience\\SafeHttpStreamFetcher;

function safeHttpStreamFetcherTests(): void
{
    $root=sys_get_temp_dir().'/raasaad-stream-'.bin2hex(random_bytes(5));
    if(!mkdir($root,0700,true)){throw new RuntimeException('Cannot create stream-fetcher test directory.');}
    $target=tempnam($root,'quarantine-');
    if($target===false){throw new RuntimeException('Cannot create stream-fetcher target.');}
    $calls=[];
    $body='bounded-streamed-package-bytes';
    $fetcher=new SafeHttpStreamFetcher(
        static fn(string $host): array => ['93.184.216.34'],
        static function(string $host,string $path,string $ip,string $targetPath,int $maxBytes) use (&$calls,$body): array {
            $calls[]=[$host,$path,$ip,$maxBytes];
            if(count($calls)===1){
                file_put_contents($targetPath,'redirect-body');
                return ['status'=>302,'headers'=>['location'=>'/@scope%2Fpkg/-/pkg-1.0.0.tgz'],'bytes'=>13];
            }
            file_put_contents($targetPath,$body);
            return ['status'=>200,'headers'=>['content-type'=>'application/octet-stream'],'bytes'=>strlen($body)];
        }
    );
    $result=$fetcher->fetchToFile('https://registry.npmjs.org/@scope%2Fpkg/-/pkg-1.0.0.tgz',$target,1024);
    if($result['status']!==200 || $result['redirects']!==1 || file_get_contents($target)!==$body ||
        $calls[1][0]!=='registry.npmjs.org' || $calls[1][2]!=='93.184.216.34'){
        throw new RuntimeException('npm tarball transfer must follow only same-origin redirects to a pinned public address and stream to disk');
    }

    $cross=new SafeHttpStreamFetcher(
        static fn(string $host): array => ['93.184.216.34'],
        static fn(string $host,string $path,string $ip,string $targetPath,int $maxBytes): array =>
            ['status'=>302,'headers'=>['location'=>'https://evil.example/asset.tgz'],'bytes'=>0]
    );
    try{$cross->fetchToFile('https://registry.npmjs.org/pkg/-/pkg-1.0.0.tgz',$target,1024);throw new RuntimeException('cross-origin npm tarball redirects must be rejected');}
    catch(RuntimeException $e){if($e->getMessage()==='cross-origin npm tarball redirects must be rejected'){throw $e;}}

    $oversized=new SafeHttpStreamFetcher(
        static fn(string $host): array => ['93.184.216.34'],
        static fn(string $host,string $path,string $ip,string $targetPath,int $maxBytes): array =>
            ['status'=>200,'headers'=>[],'bytes'=>$maxBytes+1]
    );
    try{$oversized->fetchToFile('https://registry.npmjs.org/pkg/-/pkg-1.0.0.tgz',$target,1024);throw new RuntimeException('streamed npm tarball size ceiling must be enforced');}
    catch(RuntimeException $e){if($e->getMessage()==='streamed npm tarball size ceiling must be enforced'){throw $e;}}
    @unlink($target);@rmdir($root);
}
