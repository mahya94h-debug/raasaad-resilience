<?php

declare(strict_types=1);

use Raasaad\Resilience\App;
use Raasaad\Resilience\ContentAddressedFilesystemStore;

function npmPackageFileReviewTests(PDO $pdo): void
{
    $previousToken=getenv('RESILIENCE_OPERATOR_TOKEN');
    $previousRoot=getenv('RESILIENCE_OBJECT_STORE_ROOT');
    $token='npm-package-file-review-test-token-0000000000000001';
    $root=sys_get_temp_dir().'/raasaad-npm-file-review-'.bin2hex(random_bytes(6));
    $objectRoot=$root.'/objects';
    $store=new ContentAddressedFilesystemStore($objectRoot);
    putenv('RESILIENCE_OPERATOR_TOKEN='.$token);
    putenv('RESILIENCE_OBJECT_STORE_ROOT='.$objectRoot);
    $providerEnabled=(int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='npm'")->fetchColumn();
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id='npm'");
    $parentId='67000000-0000-4000-8000-000000000001';
    $fileIds=[
        '67000000-0000-4000-8000-000000000002',
        '67000000-0000-4000-8000-000000000003',
        '67000000-0000-4000-8000-000000000004',
    ];
    $now=gmdate('c');
    $parentBytes='verified npm package archive fixture';
    $parentStream=fopen('php://temp','w+b');
    fwrite($parentStream,$parentBytes);rewind($parentStream);
    $parentObject=$store->putStream($parentStream,1048576);fclose($parentStream);
    $pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
          license_evidence_uri,attribution_text,redistribution_status,state,media_type,byte_size,sha256,object_key,
          retrieved_at,verified_at,created_at,updated_at)
         VALUES (:id,'npm','', 'widget-files','1.0.0','package.tgz','1.0.0',
          'https://registry.npmjs.org/widget-files/-/widget-files-1.0.0.tgz','MIT',
          'https://opensource.org/license/mit/','Parent package license reviewed.',
          'approved','available_verified','application/gzip',:bytes,:sha,:object,:now,:now,:now,:now)"
    )->execute(['id'=>$parentId,'bytes'=>$parentObject['bytes'],'sha'=>$parentObject['sha256'],
        'object'=>$parentObject['sha256'],'now'=>$now]);
    $insert=$pdo->prepare(
        "INSERT INTO resilience_npm_package_files
         (id,parent_artifact_id,package_name,version,file_path,sha256,object_key,byte_size,media_type,
          sri_sha256,sri_sha384,sri_sha512,scan_engine,scan_version,redistribution_status,state,created_at,updated_at)
         VALUES (:id,:parent,'widget-files','1.0.0',:path,:sha,:object,:bytes,'application/javascript',
          :sri256,:sri384,:sri512,'test-scanner','1.0','pending','pending_rights_review',:now,:now)"
    );
    foreach($fileIds as $i=>$id) {
        $fileBytes='package-file-fixture-'.$i;
        $stream=fopen('php://temp','w+b');fwrite($stream,$fileBytes);rewind($stream);
        $object=$store->putStream($stream,1048576);fclose($stream);
        $insert->execute([
            'id'=>$id,'parent'=>$parentId,'path'=>'dist/file-'.$i.'.js',
            'sha'=>$object['sha256'],'object'=>$object['sha256'],'bytes'=>$object['bytes'],
            'sri256'=>'sha256-'.base64_encode(hash('sha256',$fileBytes,true)),
            'sri384'=>'sha384-'.base64_encode(hash('sha384',$fileBytes,true)),
            'sri512'=>'sha512-'.base64_encode(hash('sha512',$fileBytes,true)),'now'=>$now,
        ]);
    }
    $app=new App($pdo);
    $headers=['Authorization'=>'Bearer '.$token];
    $unauthorized=$app->handle('GET','/v1/operator/npm/package-files/review-queue',[],'');
    if($unauthorized['status']!==401) throw new RuntimeException('npm package-file review queue must require operator authorization.');
    $queue=$app->handle('GET','/v1/operator/npm/package-files/review-queue',$headers,'',['limit'=>'10']);
    if($queue['status']!==200 || count($queue['body']['data'])!==3) {
        throw new RuntimeException('npm package-file review queue must show only eligible file-level rights candidates with verified objects.');
    }
    $approved=$app->handle('POST','/v1/operator/npm/package-files/'.$fileIds[0].'/decision',$headers,json_encode([
        'action'=>'approve','reason'=>'Reviewed the exact distributed file and confirmed the upstream MIT notice applies.',
        'licenseId'=>'MIT','licenseEvidenceUri'=>'https://opensource.org/license/mit/',
        'attributionText'=>'Retain the upstream copyright and MIT license notice with this distributed file.',
    ],JSON_THROW_ON_ERROR));
    if($approved['status']!==200 || $approved['body']['state']!=='available_verified' ||
        $approved['body']['redistributionStatus']!=='approved') {
        throw new RuntimeException('file-level approval must require and persist independent license and attribution evidence.');
    }
    $again=$app->handle('POST','/v1/operator/npm/package-files/'.$fileIds[0].'/decision',$headers,json_encode([
        'action'=>'approve','reason'=>'This second approval must not alter an already approved file.',
        'licenseId'=>'MIT','licenseEvidenceUri'=>'https://opensource.org/license/mit/',
        'attributionText'=>'Retain the upstream copyright and MIT license notice with this distributed file.',
    ],JSON_THROW_ON_ERROR));
    if($again['status']!==409) throw new RuntimeException('already approved package files must not be silently re-approved.');
    $denied=$app->handle('POST','/v1/operator/npm/package-files/'.$fileIds[1].'/decision',$headers,json_encode([
        'action'=>'deny','reason'=>'This file contains bundled third-party content without an acceptable redistribution grant.',
    ],JSON_THROW_ON_ERROR));
    if($denied['status']!==200 || $denied['body']['state']!=='denied_rights') {
        throw new RuntimeException('operator must be able to deny a file with unresolved third-party rights.');
    }
    $revoked=$app->handle('POST','/v1/operator/npm/package-files/'.$fileIds[0].'/decision',$headers,json_encode([
        'action'=>'revoke','reason'=>'New rights evidence shows this previously approved file may no longer be redistributed.',
    ],JSON_THROW_ON_ERROR));
    if($revoked['status']!==200 || $revoked['body']['state']!=='quarantined' ||
        $revoked['body']['redistributionStatus']!=='revoked') {
        throw new RuntimeException('operator must be able to revoke and quarantine a previously approved package file.');
    }
    $badEvidence=$app->handle('POST','/v1/operator/npm/package-files/'.$fileIds[2].'/decision',$headers,json_encode([
        'action'=>'approve','reason'=>'This evidence URL must be rejected because it is not an allowed licensing source.',
        'licenseId'=>'MIT','licenseEvidenceUri'=>'https://evil.example/license.txt',
        'attributionText'=>'Retain the upstream copyright and MIT license notice with this distributed file.',
    ],JSON_THROW_ON_ERROR));
    if($badEvidence['status']!==422) throw new RuntimeException('package-file approval must reject untrusted license evidence hosts.');
    $pdo->prepare("DELETE FROM resilience_cdn_audit_events WHERE artifact_id=:id")->execute(['id'=>$parentId]);
    $pdo->prepare("DELETE FROM resilience_npm_package_files WHERE parent_artifact_id=:id")->execute(['id'=>$parentId]);
    $pdo->prepare("DELETE FROM resilience_cdn_artifacts WHERE id=:id")->execute(['id'=>$parentId]);
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='npm'")->execute(['enabled'=>$providerEnabled]);
    $remove=static function(string $path) use (&$remove):void {
        if(is_dir($path)&&!is_link($path)) {
            foreach(new DirectoryIterator($path) as $entry) if(!$entry->isDot()) $remove($entry->getPathname());
            @rmdir($path);
        } else @unlink($path);
    };
    $remove($root);
    if($previousToken===false) putenv('RESILIENCE_OPERATOR_TOKEN');
    else putenv('RESILIENCE_OPERATOR_TOKEN='.$previousToken);
    if($previousRoot===false) putenv('RESILIENCE_OBJECT_STORE_ROOT');
    else putenv('RESILIENCE_OBJECT_STORE_ROOT='.$previousRoot);
}
