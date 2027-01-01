<?php

declare(strict_types=1);

use Raasaad\\Resilience\\NpmPackageMetadataConnector;
use Raasaad\\Resilience\\NpmPackageMetadataSyncService;
use Raasaad\\Resilience\\SafeHttpFetcher;

function npmPackageMetadataTests(PDO $pdo): void
{
    $calls = [];
    $document = [
        'name'=>'@types/node','modified'=>'2027-01-01T00:00:00.000Z',
        'dist-tags'=>['latest'=>'22.0.0'],
        'versions'=>[
            '22.0.0'=>[
                'name'=>'@types/node','version'=>'22.0.0','license'=>'MIT',
                'dist'=>[
                    'tarball'=>'https://registry.npmjs.org/@types%2fnode/-/node-22.0.0.tgz',
                    'integrity'=>'sha512-'.base64_encode(str_repeat('x',64)),
                    'shasum'=>str_repeat('a',40),
                ],
                'dependencies'=>['undici'=>'^6.0.0'],
            ],
        ],
    ];
    $fetcher = new SafeHttpFetcher(
        static fn (string $host): array => ['1.1.1.1'],
        static function (string $host,string $path,string $ip,int $maxBytes,array $headers=[]) use (&$calls,$document): array {
            $calls[] = [$host,$path,$headers];
            return ['status'=>200,'headers'=>['content-type'=>'application/vnd.npm.install-v1+json'],'body'=>json_encode($document,JSON_THROW_ON_ERROR)];
        }
    );
    $connector = new NpmPackageMetadataConnector($fetcher);
    $parsed = $connector->getPackage('@types/node');
    check($parsed['name']==='@types/node' && $parsed['version_count']===1 && $parsed['latest_version']==='22.0.0',
        'npm metadata connector should parse scoped abbreviated package metadata');
    check($calls[0][0]==='registry.npmjs.org' && $calls[0][1]==='/@types%2Fnode',
        'scoped package names must be URL encoded on the exact official registry host');
    check(in_array('Accept: application/vnd.npm.install-v1+json; q=1.0, application/json; q=0.8, */*',$calls[0][2],true),
        'npm metadata connector must request abbreviated installation metadata');

    $bad = $document;
    $bad['versions']['22.0.0']['dist']['tarball']='https://evil.example/package.tgz';
    $badFetcher = new SafeHttpFetcher(
        static fn (string $host): array => ['1.1.1.1'],
        static fn (): array => ['status'=>200,'headers'=>['content-type'=>'application/json'],'body'=>json_encode($bad,JSON_THROW_ON_ERROR)]
    );
    $rejected=false;
    try { (new NpmPackageMetadataConnector($badFetcher))->getPackage('@types/node'); }
    catch (RuntimeException) { $rejected=true; }
    check($rejected,'npm metadata must reject non-registry tarball URLs');

    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=0 WHERE provider_id='npm'");
    $disabled=$service = new NpmPackageMetadataSyncService($pdo,$connector);
    $result=$service->syncBatch(2);
    check($result['status']==='disabled' && count($calls)===1,'disabled npm provider must not fetch package metadata');

    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id='npm'");
    $pdo->exec("INSERT INTO resilience_npm_change_queue
        (package_name,last_change_seq,is_deleted,status,last_seen_at,created_at,updated_at)
        VALUES ('@types/node','12',0,'pending',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
    $service = new NpmPackageMetadataSyncService($pdo,$connector);
    $synced=$service->syncBatch(1);
    check($synced['fetched']===1 && $synced['remaining']===0,'npm metadata worker should persist pending package metadata');
    $stored=$pdo->query("SELECT latest_version,version_count,payload_sha256 FROM resilience_npm_package_metadata WHERE package_name='@types/node'")->fetch(PDO::FETCH_ASSOC);
    check($stored['latest_version']==='22.0.0' && (int)$stored['version_count']===1 && strlen($stored['payload_sha256'])===64,
        'npm metadata summary and digest must be persisted');
    check($pdo->query("SELECT status FROM resilience_npm_change_queue WHERE package_name='@types/node'")->fetchColumn()==='metadata_fetched',
        'successful metadata retrieval must advance the discovery queue state');
    $pdo->exec("DELETE FROM resilience_npm_package_metadata WHERE package_name='@types/node'");
    $pdo->exec("DELETE FROM resilience_npm_change_queue WHERE package_name='@types/node'");
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=0 WHERE provider_id='npm'");
}
