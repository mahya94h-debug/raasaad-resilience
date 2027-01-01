<?php

declare(strict_types=1);

use Raasaad\Resilience\CdnProviderRegistry;
use Raasaad\Resilience\JsdelivrCatalogConnector;
use Raasaad\Resilience\JsdelivrCatalogSyncService;
use Raasaad\Resilience\SafeHttpFetcher;

function jsdelivrCatalogSyncTests(PDO $pdo): void
{
    $package='raasaad-jsdelivr-sync-test';
    $scoped='@raasaad-jsdelivr/test';
    $providerRow=$pdo->query("SELECT enabled,policy_revision FROM resilience_cdn_providers WHERE provider_id='jsdelivr'")->fetch(PDO::FETCH_ASSOC);
    $providerEnabled=(int)$providerRow['enabled'];
    $providerPolicy=(string)$providerRow['policy_revision'];
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1,policy_revision='jsdelivr-sync-test' WHERE provider_id='jsdelivr'");
    $now=gmdate('c');
    $metadataRows=[
        $package=>[
            'name'=>$package,'dist-tags'=>['latest'=>'3.0.0'],
            'versions'=>[
                '1.0.0'=>['name'=>$package,'version'=>'1.0.0','license'=>'MIT'],
                '2.0.0'=>['name'=>$package,'version'=>'2.0.0','license'=>'MIT'],
                '3.0.0'=>['name'=>$package,'version'=>'3.0.0','license'=>'MIT'],
            ],
        ],
        $scoped=>[
            'name'=>$scoped,'dist-tags'=>['latest'=>'1.0.0'],
            'versions'=>['1.0.0'=>['name'=>$scoped,'version'=>'1.0.0','license'=>'Apache-2.0']],
        ],
    ];
    $insert=$pdo->prepare(
        "INSERT INTO resilience_npm_package_metadata
         (package_name,last_change_seq,modified_at,latest_version,version_count,payload_sha256,metadata_json,fetched_at,created_at,updated_at)
         VALUES (:name,'jsdelivr-test-seq',:modified,:latest,:count,:sha,:json,:fetched,:created,:updated)"
    );
    foreach($metadataRows as $name=>$metadata) {
        $json=json_encode($metadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $insert->execute([
            'name'=>$name,'modified'=>$now,'latest'=>$metadata['dist-tags']['latest'],
            'count'=>count($metadata['versions']),'sha'=>hash('sha256',$json),'json'=>$json,
            'fetched'=>$now,'created'=>$now,'updated'=>$now,
        ]);
    }

    $hashVariant=false;
    $transport=static function(string $host,string $path,string $ip,int $maxBytes,array $headers) use (&$hashVariant,$package,$scoped): array {
        if($path==='/v1/packages/npm/'.$package) {
            return ['status'=>200,'headers'=>[],'body'=>json_encode([
                'type'=>'npm','name'=>$package,'tags'=>['latest'=>'3.0.0'],
                'versions'=>[['version'=>'3.0.0'],['version'=>'2.0.0'],['version'=>'1.0.0']],
            ],JSON_THROW_ON_ERROR)];
        }
        if($path==='/v1/packages/npm/'.$scoped) {
            return ['status'=>200,'headers'=>[],'body'=>json_encode([
                'type'=>'npm','name'=>$scoped,'tags'=>['latest'=>'1.0.0'],'versions'=>[['version'=>'1.0.0']],
            ],JSON_THROW_ON_ERROR)];
        }
        if(preg_match('#^/v1/packages/npm/'.$package.'@([0-9.]+)$#D',$path,$m)) {
            $version=$m[1];
            $indexBytes=$hashVariant?'changed-index-'.$version:'index-'.$version;
            $files=[
                ['type'=>'directory','name'=>'dist','files'=>[
                    ['type'=>'file','name'=>'index.js','hash'=>base64_encode(hash('sha256',$indexBytes,true)),'size'=>120],
                    ['type'=>'file','name'=>'style.css','hash'=>base64_encode(hash('sha256','css-'.$version,true)),'size'=>220],
                ]],
                ['type'=>'file','name'=>'README.md','hash'=>base64_encode(hash('sha256','readme',true)),'size'=>300],
            ];
            return ['status'=>200,'headers'=>[],'body'=>json_encode([
                'type'=>'npm','name'=>$package,'version'=>$version,'default'=>'dist/index.js','files'=>$files,
            ],JSON_THROW_ON_ERROR)];
        }
        if(preg_match('#^/v1/packages/npm/'.$package.'@([0-9.]+)/entrypoints$#D',$path,$m)) {
            return ['status'=>200,'headers'=>[],'body'=>json_encode([
                'entrypoints'=>['js'=>['file'=>'/dist/index.js','guessed'=>false],'css'=>['file'=>'/dist/style.css','guessed'=>false]],
            ],JSON_THROW_ON_ERROR)];
        }
        if($path==='/v1/packages/npm/%40raasaad-jsdelivr/test@1.0.0') {
            return ['status'=>200,'headers'=>[],'body'=>json_encode([
                'type'=>'npm','name'=>$scoped,'version'=>'1.0.0','default'=>'dist/index.js',
                'files'=>[['type'=>'file','name'=>'dist/index.js','hash'=>base64_encode(hash('sha256','scoped-js',true)),'size'=>120]],
            ],JSON_THROW_ON_ERROR)];
        }
        if($path==='/v1/packages/npm/%40raasaad-jsdelivr/test@1.0.0/entrypoints') {
            return ['status'=>200,'headers'=>[],'body'=>json_encode(['entrypoints'=>['js'=>['file'=>'/dist/index.js','guessed'=>false]]],JSON_THROW_ON_ERROR)];
        }
        return ['status'=>404,'headers'=>[],'body'=>'{}'];
    };
    $fetcher=new SafeHttpFetcher(static fn(string $host):array=>['93.184.216.34'],$transport);
    $connector=new JsdelivrCatalogConnector($fetcher);
    $service=new JsdelivrCatalogSyncService($pdo,$connector,new CdnProviderRegistry());

    $result=$service->syncPackage($package,2,2);
    if($result['versions_processed']!==2 || $result['candidates_created']!==4 ||
        $result['files_seen']!==4 || $result['files_skipped']!==2) {
        throw new RuntimeException('jsDelivr sync must select latest exact versions and a bounded static asset set.');
    }
    $rows=$pdo->prepare(
        "SELECT version,path,source_uri,sri_sha256,state,redistribution_status
         FROM resilience_cdn_artifacts WHERE provider_id='jsdelivr' AND package_name=:package ORDER BY version,path"
    );
    $rows->execute(['package'=>$package]);
    $artifacts=$rows->fetchAll();
    if(count($artifacts)!==4 || $artifacts[0]['state']!=='discovered' ||
        $artifacts[0]['redistribution_status']!=='pending' ||
        !str_starts_with($artifacts[0]['sri_sha256'],'sha256-') ||
        !str_contains($artifacts[0]['source_uri'],'cdn.jsdelivr.net/npm/'.$package.'@')) {
        throw new RuntimeException('jsDelivr catalog candidates must remain rights-pending and bind exact SHA-256 source metadata.');
    }

    $hashVariant=true;
    $changed=$service->syncPackage($package,2,2);
    if($changed['candidates_created']!==0) {
        throw new RuntimeException('jsDelivr resync must not silently replace an existing immutable package file.');
    }
    $quarantined=$pdo->prepare(
        "SELECT COUNT(*) FROM resilience_cdn_artifacts
         WHERE provider_id='jsdelivr' AND package_name=:package AND path='dist/index.js' AND state='quarantined'"
    );
    $quarantined->execute(['package'=>$package]);
    if((int)$quarantined->fetchColumn()!==2) {
        throw new RuntimeException('changed jsDelivr file hashes must quarantine both exact-version artifacts.');
    }

    $scopedResult=$service->syncPackage($scoped,1,1);
    $scopedArtifact=$pdo->prepare(
        "SELECT namespace,package_name,source_uri FROM resilience_cdn_artifacts
         WHERE provider_id='jsdelivr' AND namespace='@raasaad-jsdelivr' AND package_name='test' AND version='1.0.0'"
    );
    $scopedArtifact->execute();
    $scopedRow=$scopedArtifact->fetch(PDO::FETCH_ASSOC);
    if($scopedResult['candidates_created']!==1 || !$scopedRow ||
        !str_contains($scopedRow['source_uri'],'cdn.jsdelivr.net/npm/%40raasaad-jsdelivr/test@1.0.0/')) {
        throw new RuntimeException('scoped jsDelivr assets must preserve scope and package coordinates.');
    }

    $ids=$pdo->prepare("SELECT id FROM resilience_cdn_artifacts WHERE provider_id='jsdelivr' AND ((namespace='' AND package_name=:package) OR (namespace='@raasaad-jsdelivr' AND package_name='test'))");
    $ids->execute(['package'=>$package,'scoped'=>'test']);
    $cleanupIds=[];
    foreach($ids->fetchAll(PDO::FETCH_COLUMN) as $id) { $cleanupIds[]=$id; }
    if($cleanupIds!==[]) {
        $marks=implode(',',array_fill(0,count($cleanupIds),'?'));
        $pdo->prepare('DELETE FROM resilience_cdn_audit_events WHERE artifact_id IN ('.$marks.')')->execute($cleanupIds);
        $pdo->prepare('DELETE FROM resilience_cdn_artifacts WHERE id IN ('.$marks.')')->execute($cleanupIds);
    }
    $pdo->prepare("DELETE FROM resilience_cdn_audit_events WHERE provider_id='jsdelivr' AND actor_id='provider-sync:jsdelivr' AND (metadata_json LIKE :package OR metadata_json LIKE :scoped)")->execute(['package'=>'%'.$package.'%','scoped'=>'%'.$scoped.'%']);
    $pdo->prepare('DELETE FROM resilience_npm_package_metadata WHERE package_name IN (?,?)')->execute([$package,$scoped]);
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled,policy_revision=:policy WHERE provider_id='jsdelivr'")
        ->execute(['enabled'=>$providerEnabled,'policy'=>$providerPolicy]);
}
