<?php

declare(strict_types=1);

use Raasaad\Resilience\JsDelivrDataConnector;
use Raasaad\Resilience\JsDelivrMetadataSyncService;
use Raasaad\Resilience\SafeHttpFetcher;

function jsDelivrMetadataSyncTests(PDO $pdo): void
{
    $npmEnabled=(int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='npm'")->fetchColumn();
    $jsdelivrEnabled=(int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='jsdelivr'")->fetchColumn();
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id IN ('npm','jsdelivr')");
    $ids=[
        '61000000-0000-4000-8000-000000000001',
        '61000000-0000-4000-8000-000000000002',
        '61000000-0000-4000-8000-000000000003',
    ];
    $insert=$pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,
          redistribution_status,state,created_at,updated_at)
         VALUES (:id,'npm','@scope','metadata-test',:version,'package.tgz',:version,
          'https://registry.npmjs.org/@scope%2Fmetadata-test/-/metadata-test.tgz',
          'pending','discovered',:created,:updated)"
    );
    foreach(['1.2.3','1.2.4','1.2.5'] as $i=>$version) {
        $insert->execute(['id'=>$ids[$i],'version'=>$version,'created'=>gmdate('c'),'updated'=>gmdate('c')]);
    }
    $calls=[];
    $hash=base64_encode(str_repeat('j',32));
    $fetcher=new SafeHttpFetcher(
        static fn(string $host):array=>['1.1.1.1'],
        static function(string $host,string $path,string $ip,int $maxBytes,array $headers=[]) use (&$calls,$hash):array {
            $calls[]=$path;
            if($path==='/v1/packages/npm/@scope/metadata-test@1.2.4?structure=flat') {
                return ['status'=>503,'headers'=>[],'body'=>'temporarily unavailable'];
            }
            if($path==='/v1/packages/npm/@scope/metadata-test@1.2.5?structure=flat') {
                return ['status'=>403,'headers'=>[],'body'=>'package exceeds provider limit'];
            }
            if($path==='/v1/packages/npm/@scope/metadata-test@1.2.3?structure=flat') {
                return ['status'=>200,'headers'=>[],'body'=>json_encode([
                    'type'=>'npm','name'=>'@scope/metadata-test','version'=>'1.2.3','default'=>'/dist/index.js',
                    'files'=>[
                        ['name'=>'/dist/index.js','hash'=>$hash,'size'=>20],
                        ['name'=>'/dist/index.css','hash'=>$hash,'size'=>10],
                    ],
                ],JSON_THROW_ON_ERROR)];
            }
            if($path==='/v1/packages/npm/@scope/metadata-test@1.2.3/entrypoints') {
                return ['status'=>200,'headers'=>[],'body'=>json_encode([
                    'entrypoints'=>['js'=>['file'=>'/dist/index.js','guessed'=>false],
                        'css'=>['file'=>'/dist/index.css','guessed'=>true]],
                ],JSON_THROW_ON_ERROR)];
            }
            return ['status'=>404,'headers'=>[],'body'=>'not found'];
        }
    );
    $service=new JsDelivrMetadataSyncService($pdo,new JsDelivrDataConnector($fetcher));
    $result=$service->syncBatch(3);
    if($result['status']!=='ok' || $result['queued']!==3 || $result['processed']!==3 ||
        $result['fetched']!==1 || $result['retried']!==1 || $result['unsupported']!==1 || $result['remaining']!==1) {
        throw new RuntimeException('jsDelivr metadata worker must persist success, retry transient errors and stop unsupported packages.');
    }
    $stored=$pdo->prepare("SELECT package_name,version,file_count,total_bytes,default_path,metadata_sha256,metadata_json
        FROM resilience_jsdelivr_package_metadata WHERE artifact_id=:id");
    $stored->execute(['id'=>$ids[0]]);
    $row=$stored->fetch(PDO::FETCH_ASSOC);
    if(!$row || $row['package_name']!=='@scope/metadata-test' || $row['version']!=='1.2.3' ||
        (int)$row['file_count']!==2 || (int)$row['total_bytes']!==30 || $row['default_path']!=='/dist/index.js' ||
        !hash_equals(hash('sha256',$row['metadata_json']),$row['metadata_sha256'])) {
        throw new RuntimeException('jsDelivr metadata snapshot must preserve scoped package identity, paths, sizes and digest.');
    }
    $statuses=$pdo->prepare("SELECT artifact_id,status,attempts,last_error_code FROM resilience_jsdelivr_metadata_queue ORDER BY version");
    $statuses->execute();
    $states=$statuses->fetchAll(PDO::FETCH_ASSOC);
    if(count($states)!==3 || $states[0]['status']!=='fetched' || $states[1]['status']!=='pending' ||
        $states[1]['last_error_code']!=='metadata_fetch_failed' || $states[2]['status']!=='unsupported' ||
        $states[2]['last_error_code']!=='package_over_provider_limit') {
        throw new RuntimeException('jsDelivr queue must distinguish fetched, retryable and provider-size-limited packages.');
    }
    $artifactState=$pdo->prepare('SELECT state,redistribution_status FROM resilience_cdn_artifacts WHERE id=:id');
    $artifactState->execute(['id'=>$ids[0]]);
    $rights=$artifactState->fetch(PDO::FETCH_ASSOC);
    if($rights['state']!=='discovered' || $rights['redistribution_status']!=='pending') {
        throw new RuntimeException('metadata discovery must never approve rights or publish package artifacts.');
    }
    $callsBefore=count($calls);
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=0 WHERE provider_id='jsdelivr'");
    $disabled=$service->syncBatch(3);
    if($disabled['status']!=='disabled' || count($calls)!==$callsBefore) {
        throw new RuntimeException('disabled jsDelivr provider must not make network requests.');
    }
    $pdo->prepare('DELETE FROM resilience_cdn_audit_events WHERE artifact_id IN (?,?,?)')->execute($ids);
    $pdo->prepare('DELETE FROM resilience_jsdelivr_package_metadata WHERE artifact_id IN (?,?,?)')->execute($ids);
    $pdo->prepare('DELETE FROM resilience_jsdelivr_metadata_queue WHERE artifact_id IN (?,?,?)')->execute($ids);
    $pdo->prepare('DELETE FROM resilience_cdn_artifacts WHERE id IN (?,?,?)')->execute($ids);
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='npm'")->execute(['enabled'=>$npmEnabled]);
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='jsdelivr'")->execute(['enabled'=>$jsdelivrEnabled]);
}
