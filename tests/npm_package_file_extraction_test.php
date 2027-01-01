<?php

declare(strict_types=1);

use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\NpmPackageFileExtractionService;
use Raasaad\Resilience\NpmTarballValidator;

function npmPackageFileExtractionTests(PDO $pdo): void
{
    $root=sys_get_temp_dir().'/raasaad-npm-files-'.bin2hex(random_bytes(6));
    $objects=$root.'/objects';$quarantine=$root.'/quarantine';
    mkdir($objects,0700,true);mkdir($quarantine,0700,true);
    $providerEnabled=(int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='npm'")->fetchColumn();
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id='npm'");
    $header=static function(string $name,string $body,string $type='0'):string {
        $h=str_repeat("\0",512);
        $put=static function(string &$target,int $offset,int $length,string $value):void {
            $target=substr_replace($target,str_pad($value,$length,"\0"),$offset,$length);
        };
        $put($h,0,100,$name);$put($h,100,8,sprintf('%07o',0644)."\0");
        $put($h,108,8,sprintf('%07o',0)."\0");$put($h,116,8,sprintf('%07o',0)."\0");
        $put($h,124,12,sprintf('%011o',strlen($body))."\0");$put($h,136,12,sprintf('%011o',0)."\0");
        $put($h,148,8,'        ');$put($h,156,1,$type);$put($h,257,6,"ustar\0");$put($h,263,2,'00');
        $sum=0;for($i=0;$i<512;$i++)$sum+=ord($h[$i]);
        $put($h,148,8,sprintf('%06o',$sum)."\0 ");
        return $h.$body.str_repeat("\0",(512-(strlen($body)%512))%512);
    };
    $makeArchive=static function(string $package,string $suffix) use ($root,$header):array {
        $tar=$header('package/','', '5');
        $tar.=$header('package/package.json',json_encode(['name'=>$package,'version'=>'1.0.0'],JSON_THROW_ON_ERROR));
        $tar.=$header('package/index.js','module.exports = true;');
        $tar.=$header('package/styles.css','body { color: red; }');
        $tar.=$header('package/README.md','# not mirrored');
        $tar.=$header('package/LICENSE','MIT license text');
        $tar.=$header('package/bin/install.sh','#!/bin/sh');
        $tar.=str_repeat("\0",1024);
        $path=$root.'/'.$suffix.'.tgz';
        file_put_contents($path,gzencode($tar,6));
        return [$path,filesize($path)];
    };
    $store=new ContentAddressedFilesystemStore($objects);
    $insertParent=$pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
          license_evidence_uri,attribution_text,redistribution_status,state,media_type,byte_size,sha256,object_key,
          retrieved_at,verified_at,created_at,updated_at)
         VALUES (:id,'npm',:namespace,:package,'1.0.0','package.tgz','1.0.0',
          'https://registry.npmjs.org/:package/-/:package-1.0.0.tgz','MIT',
          'https://opensource.org/license/mit/','Parent package license reviewed.',
          'approved','available_verified','application/gzip',:bytes,:sha,:object,:now,:now,:now,:now)"
    );
    $createParent=static function(string $package,string $id,string $suffix) use ($makeArchive,$store,$insertParent):array {
        $namespace=str_starts_with($package,'@')?explode('/',$package,2)[0]:'';
        $packageName=str_starts_with($package,'@')?explode('/',$package,2)[1]:$package;
        [$archive,$archiveBytes]=$makeArchive($package,$suffix);
        $stream=fopen($archive,'rb');
        $object=$store->putStream($stream,104857600);
        fclose($stream);
        $now=gmdate('c');
        $insertParent->execute([
            'id'=>$id,'namespace'=>$namespace,'package'=>$packageName,'bytes'=>$object['bytes'],'sha'=>$object['sha256'],
            'object'=>$object['sha256'],'now'=>$now,
        ]);
        return [$archive,$object];
    };
    $goodId='66000000-0000-4000-8000-000000000001';
    [$goodArchive,$goodObject]=$createParent('widget-files',$goodId,'good');
    $service=new NpmPackageFileExtractionService(
        $pdo,$store,new NpmTarballValidator(),$quarantine,
        static fn(string $path):array=>['status'=>'clean','engine'=>'test-scanner','version'=>'1.0']
    );
    $result=$service->extract($goodId);
    if($result['status']!=='completed' || $result['files_seen']!==6 ||
        $result['files_stored']!==4 || $result['files_skipped']!==2 || $result['bytes_stored']<1) {
        throw new RuntimeException('npm extraction must privately store only the static-file allowlist within package limits.');
    }
    $files=$pdo->prepare(
        'SELECT file_path,media_type,state,redistribution_status,license_id,license_evidence_uri,sha256,object_key
         FROM resilience_npm_package_files WHERE parent_artifact_id=:id ORDER BY file_path'
    );
    $files->execute(['id'=>$goodId]);
    $rows=$files->fetchAll(PDO::FETCH_ASSOC);
    if(count($rows)!==4 || $rows[0]['state']!=='pending_rights_review' ||
        $rows[0]['redistribution_status']!=='pending' || $rows[0]['license_id']!==null ||
        $rows[0]['license_evidence_uri']!==null) {
        throw new RuntimeException('extracted npm files must remain private and require independent file-level rights review.');
    }
    foreach($rows as $row) {
        if(!hash_equals($row['sha256'],$row['object_key']) || !$store->verify($row['sha256'])) {
            throw new RuntimeException('each extracted npm file must be content-addressed and digest-verified.');
        }
    }
    $again=$service->extract($goodId);
    if($again['status']!=='already_extracted') {
        throw new RuntimeException('completed npm package extraction must be idempotent.');
    }

    $scopedId='66000000-0000-4000-8000-000000000003';
    [$scopedArchive]=$createParent('@scope/scoped-widget',$scopedId,'scoped');
    $scopedResult=$service->extract($scopedId);
    $scopedFile=$pdo->prepare('SELECT package_name FROM resilience_npm_package_files WHERE parent_artifact_id=:id LIMIT 1');
    $scopedFile->execute(['id'=>$scopedId]);
    if($scopedResult['status']!=='completed' || $scopedFile->fetchColumn()!=='@scope/scoped-widget') {
        throw new RuntimeException('scoped npm package file candidates must preserve the complete @scope/package coordinate.');
    }

    $badId='66000000-0000-4000-8000-000000000002';
    [$badArchive]=$createParent('widget-infected',$badId,'bad');
    $scanCount=0;
    $infectedService=new NpmPackageFileExtractionService(
        $pdo,$store,new NpmTarballValidator(),$quarantine,
        static function(string $path) use (&$scanCount):array {
            $scanCount++;
            return $scanCount===2
                ? ['status'=>'infected','engine'=>'test-scanner','version'=>'1.0']
                : ['status'=>'clean','engine'=>'test-scanner','version'=>'1.0'];
        }
    );
    $failed=false;
    try{$infectedService->extract($badId);}catch(RuntimeException){$failed=true;}
    if(!$failed) throw new RuntimeException('infected extracted npm file must fail the extraction run.');
    $parentState=$pdo->prepare('SELECT state FROM resilience_cdn_artifacts WHERE id=:id');
    $parentState->execute(['id'=>$badId]);
    if($parentState->fetchColumn()!=='quarantined') {
        throw new RuntimeException('an infected extracted npm file must quarantine its parent tarball.');
    }
    $fileState=$pdo->prepare('SELECT state,redistribution_status FROM resilience_npm_package_files WHERE parent_artifact_id=:id');
    $fileState->execute(['id'=>$badId]);
    $quarantined=$fileState->fetch(PDO::FETCH_ASSOC);
    if(!$quarantined || $quarantined['state']!=='quarantined' || $quarantined['redistribution_status']!=='revoked') {
        throw new RuntimeException('files extracted before an infected member must also be quarantined.');
    }

    $ids=[$goodId,$badId,$scopedId];
    $marks='?,?,?';
    $pdo->prepare('DELETE FROM resilience_cdn_audit_events WHERE artifact_id IN ('.$marks.')')->execute($ids);
    $pdo->prepare('DELETE FROM resilience_npm_package_files WHERE parent_artifact_id IN ('.$marks.')')->execute($ids);
    $pdo->prepare('DELETE FROM resilience_npm_package_extraction_runs WHERE parent_artifact_id IN ('.$marks.')')->execute($ids);
    $pdo->prepare('DELETE FROM resilience_cdn_artifacts WHERE id IN ('.$marks.')')->execute($ids);
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='npm'")->execute(['enabled'=>$providerEnabled]);
    $remove=static function(string $path) use (&$remove):void {
        if(is_dir($path)&&!is_link($path)) {
            foreach(new DirectoryIterator($path) as $entry) if(!$entry->isDot()) $remove($entry->getPathname());
            @rmdir($path);
        } else @unlink($path);
    };
    $remove($root);
}
