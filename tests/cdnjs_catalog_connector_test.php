<?php

declare(strict_types=1);

use Raasaad\Resilience\CdnjsCatalogConnector;
use Raasaad\Resilience\SafeHttpFetcher;

function cdnjsCatalogConnectorTests(): void
{
    $requests = [];
    $fetcher = new SafeHttpFetcher(
        static fn (string $host): array => ['1.1.1.1'],
        static function (string $host, string $path, string $ip, int $maxBytes) use (&$requests): array {
            $requests[] = [$host,$path,$ip,$maxBytes];
            if ($path === '/libraries?fields=name') {
                return ['status'=>200,'headers'=>[],'body'=>json_encode([
                    'total'=>2,'available'=>2,'results'=>[['name'=>'jquery'],['name'=>'jquery-ui']],
                ],JSON_THROW_ON_ERROR)];
            }
            if (str_starts_with($path, '/libraries?')) {
                return ['status'=>200,'headers'=>[],'body'=>json_encode([
                    'total'=>2,'available'=>4710,
                    'results'=>[
                        ['name'=>'jquery','latest'=>'https://cdnjs.cloudflare.com/ajax/libs/jquery/3.7.1/jquery.min.js','version'=>'3.7.1','description'=>'DOM library'],
                        ['name'=>'evil-lib','latest'=>'https://evil.example/asset.js','version'=>'1.0.0','description'=>'untrusted latest URL'],
                    ],
                ],JSON_THROW_ON_ERROR)];
            }
            if (str_starts_with($path, '/libraries/jquery?')) {
                return ['status'=>200,'headers'=>[],'body'=>json_encode([
                    'name'=>'jquery','version'=>'3.7.1','versions'=>['3.7.1','3.7.0'],
                    'license'=>'MIT','description'=>'DOM library','homepage'=>'https://jquery.com','repository'=>['type'=>'git'],
                ],JSON_THROW_ON_ERROR)];
            }
            if (str_starts_with($path, '/libraries/jquery/3.7.1?')) {
                return ['status'=>200,'headers'=>[],'body'=>json_encode([
                    'name'=>'jquery','version'=>'3.7.1',
                    'files'=>['jquery.js','jquery.min.js','jquery.min.map'],
                    'sri'=>['jquery.min.js'=>'sha512-'.str_repeat('A',32)],
                    'license'=>'MIT',
                ],JSON_THROW_ON_ERROR)];
            }
            return ['status'=>404,'headers'=>[],'body'=>'{}'];
        }
    );
    $connector = new CdnjsCatalogConnector($fetcher);
    $catalog = $connector->listLibraries();
    check($catalog['names'] === ['jquery','jquery-ui'], 'full cdnjs catalog should be deduplicated and sorted deterministically');
    check($catalog['total'] === 2, 'full cdnjs catalog should validate complete counts');
    $search = $connector->searchLibraries('jquery',5);
    check($search['total'] === 2 && $search['available'] === 4710, 'cdnjs search should return bounded catalog counts');
    check($search['results'][0]['name'] === 'jquery', 'cdnjs search should normalize library names');
    check($search['results'][1]['latest_url'] === null, 'untrusted latest URLs must not be surfaced as approved provider URLs');
    $library = $connector->getLibrary('jquery');
    check($library['versions'] === ['3.7.1','3.7.0'], 'cdnjs library lookup should return exact version list');
    $files = $connector->getVersionFiles('jquery','3.7.1');
    check(count($files['files']) === 3, 'cdnjs exact-version lookup should return the file manifest');
    check(str_starts_with((string) $files['files'][1]['sri'],'sha512-'), 'cdnjs SRI should be retained for exact file bytes');
    check(count($requests) === 4, 'connector should make one bounded request per operation');
    foreach ($requests as [$host,$path,$ip,$maxBytes]) {
        check($host === 'api.cdnjs.com' && $ip === '1.1.1.1', 'connector must use the fixed official API host and pinned public address');
        check($maxBytes === ($path === '/libraries?fields=name' ? 10485760 : 2097152), 'cdnjs metadata and full catalog responses must have separate hard bounds');
        check(!str_contains($path,'..'), 'connector must not construct traversal paths');
    }

    $invalidNameRejected = false;
    try {
        $connector->getLibrary('../evil');
    } catch (RuntimeException) {
        $invalidNameRejected = true;
    }
    check($invalidNameRejected, 'library lookup must reject path traversal names');

    $invalidVersionRejected = false;
    try {
        $connector->getVersionFiles('jquery','latest');
    } catch (RuntimeException) {
        $invalidVersionRejected = true;
    }
    check($invalidVersionRejected, 'version lookup must reject mutable aliases');
}
