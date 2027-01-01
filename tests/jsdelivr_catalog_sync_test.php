<?php
declare(strict_types=1);

use Raasaad\Resilience\JsdelivrCatalogSyncService;

function jsdelivrCatalogSyncTests(PDO $pdo): void
{
    $package='raasaad-jsdelivr-sync-test';
    $scoped='@raasaad-jsdelivr/test';
    $providerRows=$pdo->query("SELECT provider_id,enabled,policy_revision FROM resilience_cdn_providers WHERE provider_id IN ('npm','jsdelivr')")->fetchAll(PDO::FETCH_ASSOC);
    $providerState=[];foreach($providerRows as $row)$providerState[$row['provider_id']]=$row;
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1,policy_revision='jsdelivr-catalog-test' WHERE provider_id IN ('npm','jsdelivr')");
    $now=gmdate('c');
    $npmMetadata=[
        $package=>['name'=>$package,'dist-tags'=>['latest'=>'3.0.0'],'versions'=>[
            '1.0.0'=>['name'=>$package,'version'=>'1.0.0','license'=>'MIT'],
            '2.0.0'=>['name'=>$package,'version'=>'2.0.0','license'=>'MIT'],
            '3.0.0'=>['name'=>$package,'version'=>'3.0.0','license'=>'MIT'],
        ]],
        $scoped=>['name'=>$scoped,'dist-tags'=>['latest'=>'1.0.0'],'versions'=>[
            '1.0.0'=>['name'=>$scoped,'version'=>'1.0.0','license'=>'Apache-2.0'],
        ]],
    ];
    $insertNpmMetadata=$pdo->prepare(
        "INSERT INTO resilience_npm_package_metadata
         (package_name,last_change_seq,modified_at,latest_version,version_count,payload_sha256,metadata_json,fetched_at,created_at,updated_at)
         VALUES (:name,'jsdelivr-catalog-test',:modified,:latest,:count,:sha,:json,:fetched,:created,:updated)"
    );
    foreach($npmMetadata as $name=>$meta){
        $json=json_encode($meta,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $insertNpmMetadata->execute(['name'=>$name,'modified'=>$now,'latest'=>$meta['dist-tags']['latest'],
            'count'=>count($meta['versions']),'sha'=>hash('sha256',$json),'json'=>$json,
            'fetched'=>$now,'created'=>$now,'updated'=>$now]);
    }

    $npmArtifacts=[];$artifactCounter=0;
    $insertNpmArtifact=$pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,redistribution_status,state,created_at,updated_at)
         VALUES (:id,'npm',:namespace,:name,:version,'package.tgz',:version,:source,'pending','discovered',:created,:updated)"
    );
    $insertMetadata=$pdo->prepare(
        "INSERT INTO resilience_jsdelivr_package_metadata
         (artifact_id,package_name,version,file_count,total_bytes,default_path,metadata_sha256,metadata_json,fetched_at,updated_at)
         VALUES (:id,:package,:version,:count,:bytes,:default,:sha,:json,:fetched,:updated)"
    );
    $insertQueue=$pdo->prepare(
        "INSERT INTO resilience_jsdelivr_metadata_queue
         (artifact_id,package_name,version,status,attempts,available_at,created_at,updated_at)
         VALUES (:id,:package,:version,'fetched',1,:available,:created,:updated)"
    );
    $makeSnapshot=static function(string $name,string $version,bool $changed=false):array{
        $index=$changed?'changed-index-'.$version:'index-'.$version;
        $files=[
            ['name'=>'/dist/index.js','sha256_base64'=>base64_encode(hash('sha256',$index,true)),'size'=>120],
            ['name'=>'/dist/style.css','sha256_base64'=>base64_encode(hash('sha256','css-'.$version,true)),'size'=>220],
            ['name'=>'/README.md','sha256_base64'=>base64_encode(hash('sha256','readme',true)),'size'=>300],
        ];
        return ['type'=>'npm','name'=>$name,'version'=>$version,'default'=>'/dist/index.js','files'=>$files,
            'entrypoints'=>['js'=>['file'=>'/dist/index.js','guessed'=>false],
                            'css'=>['file'=>'/dist/style.css','guessed'=>false]]];
    };
    $createPackageSnapshots=function(string $name,array $versions,bool $changed=false)use(
        $pdo,$now,$insertNpmArtifact,$insertMetadata,$insertQueue,$makeSnapshot,&$npmArtifacts,&$artifactCounter
    ):void{
        if(str_starts_with($name,'@')){[$namespace,$packageName]=explode('/',$name,2);}else{$namespace='';$packageName=$name;}
        foreach($versions as $version){
            $id=sprintf('80000000-0000-4000-8000-%012d',++$artifactCounter);
            $tarball='https://registry.npmjs.org/'.($namespace!==''?rawurlencode($namespace.'/'.$packageName):$packageName).'/-/'.$packageName.'-'.$version.'.tgz';
            $insertNpmArtifact->execute(['id'=>$id,'namespace'=>$namespace,'name'=>$packageName,'version'=>$version,
                'source'=>$tarball,'created'=>$now,'updated'=>$now]);
            $meta=$makeSnapshot($name,$version,$changed);
            $json=json_encode($meta,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            $bytes=array_sum(array_column($meta['files'],'size'));
            $insertMetadata->execute(['id'=>$id,'package'=>$name,'version'=>$version,'count'=>count($meta['files']),
                'bytes'=>$bytes,'default'=>$meta['default'],'sha'=>hash('sha256',$json),'json'=>$json,'fetched'=>$now,'updated'=>$now]);
            $insertQueue->execute(['id'=>$id,'package'=>$name,'version'=>$version,'available'=>$now,'created'=>$now,'updated'=>$now]);
            $npmArtifacts[$name][$version]=$id;
        }
    };
    $createPackageSnapshots($package,['1.0.0','2.0.0','3.0.0']);
    $createPackageSnapshots($scoped,['1.0.0']);
    $service=new JsdelivrCatalogSyncService($pdo);

    $result=$service->syncPackage($package,2,2);
    if($result['versions_processed']!==2||$result['candidates_created']!==4||
        $result['files_seen']!==4||$result['files_skipped']!==2)
        throw new RuntimeException('jsDelivr candidate sync must select latest exact versions and a bounded static asset set.');
    $rows=$pdo->prepare("SELECT version,path,source_uri,sri_sha256,state,redistribution_status FROM resilience_cdn_artifacts WHERE provider_id='jsdelivr' AND package_name=:package ORDER BY version,path");
    $rows->execute(['package'=>$package]);$artifacts=$rows->fetchAll(PDO::FETCH_ASSOC);
    if(count($artifacts)!==4||$artifacts[0]['state']!=='discovered'||$artifacts[0]['redistribution_status']!=='pending'||
        !str_starts_with($artifacts[0]['sri_sha256'],'sha256-')||
        !str_contains($artifacts[0]['source_uri'],'cdn.jsdelivr.net/npm/'.$package.'@'))
        throw new RuntimeException('jsDelivr candidates must remain rights-pending and bind exact SHA-256 metadata.');

    foreach(['3.0.0','2.0.0'] as $version){
        $id=$npmArtifacts[$package][$version];$meta=$makeSnapshot($package,$version,true);
        $json=json_encode($meta,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $pdo->prepare("UPDATE resilience_jsdelivr_package_metadata SET file_count=:count,total_bytes=:bytes,default_path=:default,metadata_sha256=:sha,metadata_json=:json,updated_at=:updated WHERE artifact_id=:id")
            ->execute(['count'=>count($meta['files']),'bytes'=>array_sum(array_column($meta['files'],'size')),
                'default'=>$meta['default'],'sha'=>hash('sha256',$json),'json'=>$json,'updated'=>gmdate('c'),'id'=>$id]);
    }
    $changed=$service->syncPackage($package,2,2);
    if($changed['candidates_created']!==0)throw new RuntimeException('jsDelivr resync must not silently replace an immutable file.');
    $q=$pdo->prepare("SELECT COUNT(*) FROM resilience_cdn_artifacts WHERE provider_id='jsdelivr' AND package_name=:package AND path='dist/index.js' AND state='quarantined'");
    $q->execute(['package'=>$package]);
    if((int)$q->fetchColumn()!==2)throw new RuntimeException('Changed jsDelivr SHA-256 snapshots must quarantine exact-version artifacts.');

    $scopedResult=$service->syncPackage($scoped,1,1);
    $q=$pdo->prepare("SELECT namespace,package_name,source_uri FROM resilience_cdn_artifacts WHERE provider_id='jsdelivr' AND namespace='@raasaad-jsdelivr' AND package_name='test' AND version='1.0.0'");
    $q->execute();$scopedRow=$q->fetch(PDO::FETCH_ASSOC);
    if($scopedResult['candidates_created']!==1||!$scopedRow||
        !str_contains($scopedRow['source_uri'],'cdn.jsdelivr.net/npm/%40raasaad-jsdelivr/test@1.0.0/'))
        throw new RuntimeException('Scoped jsDelivr assets must preserve scope and package coordinates.');

    $staticIds=$pdo->prepare("SELECT id FROM resilience_cdn_artifacts WHERE provider_id='jsdelivr' AND ((namespace='' AND package_name=:package) OR (namespace='@raasaad-jsdelivr' AND package_name='test'))");
    $staticIds->execute(['package'=>$package]);$ids=$staticIds->fetchAll(PDO::FETCH_COLUMN);
    if($ids!==[]){$marks=implode(',',array_fill(0,count($ids),'?'));
        $pdo->prepare('DELETE FROM resilience_cdn_audit_events WHERE artifact_id IN ('.$marks.')')->execute($ids);
        $pdo->prepare('DELETE FROM resilience_cdn_artifacts WHERE id IN ('.$marks.')')->execute($ids);
    }
    $allNpmIds=[];foreach($npmArtifacts as $versions)foreach($versions as $id)$allNpmIds[]=$id;
    if($allNpmIds!==[]){$marks=implode(',',array_fill(0,count($allNpmIds),'?'));
        $pdo->prepare('DELETE FROM resilience_cdn_audit_events WHERE artifact_id IN ('.$marks.')')->execute($allNpmIds);
        $pdo->prepare('DELETE FROM resilience_cdn_artifacts WHERE id IN ('.$marks.')')->execute($allNpmIds);
    }
    $pdo->prepare("DELETE FROM resilience_cdn_audit_events WHERE provider_id='jsdelivr' AND actor_id='provider-sync:jsdelivr' AND (metadata_json LIKE :package OR metadata_json LIKE :scoped)")
        ->execute(['package'=>'%'.$package.'%','scoped'=>'%'.$scoped.'%']);
    $pdo->prepare('DELETE FROM resilience_npm_package_metadata WHERE package_name IN (?,?)')->execute([$package,$scoped]);
    foreach($providerState as $id=>$state)$pdo->prepare('UPDATE resilience_cdn_providers SET enabled=:enabled,policy_revision=:policy WHERE provider_id=:id')
        ->execute(['enabled'=>$state['enabled'],'policy'=>$state['policy_revision'],'id'=>$id]);
}
