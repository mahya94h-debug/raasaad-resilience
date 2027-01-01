<?php

declare(strict_types=1);

use Raasaad\Resilience\SafeHttpFetcher;

function safeHttpFetcherTests(): void
{
    $calls = [];
    $fetcher = new SafeHttpFetcher(
        static fn (string $host): array => ['93.184.216.34'],
        static function (string $host, string $path, string $ip, int $maxBytes) use (&$calls): array {
            $calls[] = [$host, $path, $ip, $maxBytes];
            if (count($calls) === 1) {
                return ['status'=>302, 'headers'=>['location'=>'/robots.txt'], 'body'=>''];
            }
            return ['status'=>200, 'headers'=>['content-type'=>'text/plain'], 'body'=>"User-agent: *\nDisallow: /private\n"];
        }
    );
    $response = $fetcher->fetch('example.org', '/start', 1024);
    if ($response['status'] !== 200 || $response['redirects'] !== 1 ||
        $response['finalUrl'] !== 'https://example.org/robots.txt' || count($calls) !== 2) {
        throw new RuntimeException('same-origin redirect must be followed manually and bounded');
    }
    if ($calls[0][2] !== '93.184.216.34' || $calls[1][2] !== '93.184.216.34') {
        throw new RuntimeException('every request must receive a validated pinned address');
    }

    $transportCalls = 0;
    $mixedDns = new SafeHttpFetcher(
        static fn (string $host): array => ['93.184.216.34', '127.0.0.1'],
        static function () use (&$transportCalls): array {
            $transportCalls++;
            return ['status'=>200, 'headers'=>[], 'body'=>'unsafe'];
        }
    );
    try {
        $mixedDns->fetch('example.org', '/');
        throw new RuntimeException('mixed public/private DNS answers must be rejected');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'mixed public/private DNS answers must be rejected') { throw $e; }
    }
    if ($transportCalls !== 0) {
        throw new RuntimeException('transport must never run for unsafe DNS answers');
    }

    $npmCalls=[];
    $npmFetcher=new SafeHttpFetcher(
        static fn (string $host): array => ['93.184.216.34'],
        static function (string $host,string $path,string $ip,int $maxBytes,array $headers=[]) use (&$npmCalls): array {
            $npmCalls[]=[$host,$path,$headers];
            return ['status'=>200,'headers'=>['content-type'=>'application/json'],'body'=>'{}'];
        }
    );
    $npmFetcher->fetch('registry.npmjs.org','/@scope%2Fpackage/-/package-1.0.0.tgz',1024,true,['Accept: application/json']);
    if (($npmCalls[0][1]??'')!=='/@scope%2Fpackage/-/package-1.0.0.tgz' ||
        !in_array('Accept: application/json',$npmCalls[0][2]??[],true)) {
        throw new RuntimeException('scoped npm paths and bounded Accept headers must be preserved exactly');
    }
    $npmFetcher->fetch('data.jsdelivr.com','/v1/packages/npm/bootstrap',1024,false,[
        'Accept: application/json',
        'User-Agent: RaaSaaD CDN mirror metadata sync (+https://raasaad.ir/)',
    ]);
    if (!in_array('User-Agent: RaaSaaD CDN mirror metadata sync (+https://raasaad.ir/)',$npmCalls[1][2]??[],true)) {
        throw new RuntimeException('provider-specific safe User-Agent must be preserved for metadata APIs');
    }
    try {
        $npmFetcher->fetch('data.jsdelivr.com','/v1/packages/npm/bootstrap',1024,false,["User-Agent: valid\\r\\nX-Evil: yes"]);
        throw new RuntimeException('User-Agent header injection must be rejected');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='User-Agent header injection must be rejected') { throw $e; }
    }
    try {
        $npmFetcher->fetch('registry.npmjs.org','/@scope%2Fpackage/-/package-1.0.0.tgz',1024);
        throw new RuntimeException('encoded slash must remain disabled for ordinary fetches');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='encoded slash must remain disabled for ordinary fetches') { throw $e; }
    }
    try {
        $npmFetcher->fetch('registry.npmjs.org','/@scope%2Fpackage/%2e%2e/private.tgz',1024,true);
        throw new RuntimeException('encoded traversal must be rejected in npm paths');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='encoded traversal must be rejected in npm paths') { throw $e; }
    }

    $crossOrigin = new SafeHttpFetcher(
        static fn (string $host): array => ['93.184.216.34'],
        static fn (): array => ['status'=>302, 'headers'=>['location'=>'https://other.example/robots.txt'], 'body'=>'']
    );
    try {
        $crossOrigin->fetch('example.org', '/');
        throw new RuntimeException('cross-origin redirect must be rejected');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'cross-origin redirect must be rejected') { throw $e; }
    }

    $badPath = new SafeHttpFetcher(
        static fn (string $host): array => ['93.184.216.34'],
        static fn (): array => ['status'=>200, 'headers'=>[], 'body'=>'ok']
    );
    try {
        $badPath->fetch('example.org', '//127.0.0.1/private');
        throw new RuntimeException('protocol-relative source paths must be rejected');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'protocol-relative source paths must be rejected') { throw $e; }
    }

    $tooLarge = new SafeHttpFetcher(
        static fn (string $host): array => ['93.184.216.34'],
        static fn (string $host, string $path, string $ip, int $maxBytes): array => [
            'status'=>200, 'headers'=>[], 'body'=>str_repeat('x', $maxBytes + 1),
        ]
    );
    try {
        $tooLarge->fetch('example.org', '/', 32);
        throw new RuntimeException('oversized response must be rejected');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'oversized response must be rejected') { throw $e; }
    }
}
