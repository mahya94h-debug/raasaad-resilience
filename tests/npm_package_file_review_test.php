<?php

declare(strict_types=1);

use Raasaad\Resilience\App;

function npmPackageFileReviewTests(PDO $pdo): void
{
    $previousToken=getenv('RESILIENCE_OPERATOR_TOKEN');
    $token='npm-package-file-review-test-token-0000000000000001';
    putenv('RESILIENCE_OPERATOR_TOKEN='.$token);
    $providerEnabled=(int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='npm'")->fetchColumn();
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id='npm'");
    $parentId='67000000-0000-4000-8000-000000000001';
    $fileIds=[
        '67000000-0000-4000-8000-000000000002',
        '67000000-0000-4000-8000-000000000003',
        '67000000-0000-4000-8000-000000000004',
    ];
    $now=gmdate('c');
    $pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
          license_evidence_uri,attribution_text,redistribution_status,state,media_type,byte_size,sha256,object_key,
          retrieved_at,verified_at,created_at,updated_at)
         VALUES (:id,'npm','', 'widget-files','1.0.0','package.tgz','1.0.0',
          'https://registry.npmjs.org/widget-files/-/widget-files-1.0.0.tgz','MIT',
          'https://opensource.org/license/mit/','Parent package license reviewed.',
          'approved','available_verified','application/gzip',128,:sha,:object,:now,:now,:now,:now)"
    )->execute(['id'=>$parentId,'sha'=>str_repeat('a',64),'object'=>str_repeat('a',64),'now'=>$now]);
    $insert=$pdo->prepare(
        "INSERT INTO resilience_npm_package_files
         (id,parent_artifact_id,package_name,version,file_path,sha256,object_key,byte_size,media_type,
          sri_sha256,sri_sha384,sri_sha512,scan_engine,scan_version,redistribution_status,state,created_at,updated_at)
         VALUES (:id,:parent,'widget-files','1.0.0',:path,:sha,:object,64,'application/javascript',
          'sha256-test','sha384-test','sha512-test','test-scanner','1.0','pending','pending_rights_review',:now,:now)"
    );
    foreach($fileIds as $i=>$id) {
        $insert->execute(['id'=>$id,'parent'=>$parentId,'path'=>'dist/file-'.$i.'.js',
            'sha'=>str_repeat(chr(98+$i),64),'object'=>str_repeat(chr(98+$i),64),'now'=>$now]);
    }
    $app=new App($pdo);
    $headers=['Authorization'=>'Bearer '.$token];
    $unauthorized=$app->handle('GET','/v1/operator/npm/package-files/review-queue',[],'');
    if($unauthorized['status']!==401) throw new RuntimeException('npm package-file review queue must require operator authorization.');
    $queue=$app->handle('GET','/v1/operator/npm/package-files/review-queue',$headers,'',['limit'=>'10']);
    if($queue['status']!==200 || count($queue['body']['data'])!==3) {
        throw new RuntimeException('npm package-file review queue must show only eligible file-level rights candidates.');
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
    if($previousToken===false) putenv('RESILIENCE_OPERATOR_TOKEN');
    else putenv('RESILIENCE_OPERATOR_TOKEN='.$previousToken);
}
