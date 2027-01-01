<?php

declare(strict_types=1);

use Raasaad\Resilience\App;
use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\NpmPackageFileReviewService;

function npmPackageFileReviewTests(PDO $pdo): void
{
    $root=sys_get_temp_dir().'/raasaad-npm-file-review-'.bin2hex(random_bytes(6));
    $objects=$root.'/objects';mkdir($objects,0700,true);
    $store=new ContentAddressedFilesystemStore($objects);
    $enabled=(int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='npm'")->fetchColumn();
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id='npm'");
    putenv('RESILIENCE_OPERATOR_TOKEN=operator-test-token-for-npm-file-review-0001');
    $headers=['Authorization'=>'Bearer operator-test-token-for-npm-file-review-0001'];
    $service=new NpmPackageFileReviewService($pdo,$store);
    $now=gmdate('c');
    $parents=[
        '67000000-0000-4000-8000-000000000001'=>'review-widget',
        '67000000-0000-4000-8000-000000000002'=>'denied-widget',
        '67000000-0000-4000-8000-000000000003'=>'revoked-widget',
        '67000000-0000-4000-8000-000000000004'=>'missing-widget',
        '67000000-0000-4000-8000-000000000005'=>'bad-sri-widget',
    ];
    $insertParent=$pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
          license_evidence_uri,attribution_text,redistribution_status,state,media_type,byte_size,sha256,object_key,
          retrieved_at,verified_at,created_at,updated_at)
         VALUES (:id,'npm','',:package,'1.0.0','package.tgz','1.0.0',
          :source,'MIT','https://opensource.org/license/mit/','Parent package attribution.',
          'approved','available_verified','application/gzip',1,:sha,:object,:now,:now,:now,:now)"
    );
    foreach($parents as $id=>$package) {
        $fake=str_repeat(dechex(strlen($package)),64);
        $insertParent->execute([
            'id'=>$id,'package'=>$package,'source'=>'https://registry.npmjs.org/'.$package.'/-/'.$package.'-1.0.0.tgz',
            'sha'=>$fake,'object'=>$fake,'now'=>$now,
        ]);
    }
    $insertFile=$pdo->prepare(
        "INSERT INTO resilience_npm_package_files
         (id,parent_artifact_id,package_name,version,file_path,sha256,object_key,byte_size,media_type,
          sri_sha256,sri_sha384,sri_sha512,scan_engine,scan_version,redistribution_status,state,created_at,updated_at)
         VALUES (:id,:parent,:package,'1.0.0','dist/index.js',:sha,:object,:bytes,'application/javascript',
          :sri256,:sri384,:sri512,'test-scanner','1.0','pending','pending_rights_review',:created,:updated)"
    );
    $fileIds=[
        '68000000-0000-4000-8000-000000000001',
        '68000000-0000-4000-8000-000000000002',
        '68000000-0000-4000-8000-000000000003',
        '68000000-0000-4000-8000-000000000004',
        '68000000-0000-4000-8000-000000000005',
    ];
    $contents=[];
    foreach(array_values($parents) as $index=>$package) {
        $bytes='module.exports = '.json_encode($package).';';
        $contents[$index]=$bytes;
        $stream=fopen('php://temp','w+b');fwrite($stream,$bytes);rewind($stream);
        $object=$store->putStream($stream,1048576);fclose($stream);
        $sri256='sha256-'.base64_encode(hash('sha256',$bytes,true));
        if($index===4) $sri256='sha256-'.base64_encode(str_repeat('x',32));
        $insertFile->execute([
            'id'=>$fileIds[$index],'parent'=>array_keys($parents)[$index],'package'=>$package,
            'sha'=>$object['sha256'],'object'=>$object['sha256'],'bytes'=>$object['bytes'],
            'sri256'=>$sri256,'sri384'=>'sha384-'.base64_encode(hash('sha384',$bytes,true)),
            'sri512'=>'sha512-'.base64_encode(hash('sha512',$bytes,true)),
            'created'=>$now,'updated'=>$now,
        ]);
    }
    $missingBytes='object-intentionally-not-stored';
    $missingSha=hash('sha256',$missingBytes);
    $pdo->prepare("UPDATE resilience_npm_package_files
        SET sha256=:sha,object_key=:object,sri_sha256=:sri256,sri_sha384=:sri384,sri_sha512=:sri512 WHERE id=:id")
        ->execute([
            'sha'=>$missingSha,'object'=>$missingSha,'sri256'=>'sha256-'.base64_encode(hash('sha256',$missingBytes,true)),
            'sri384'=>'sha384-'.base64_encode(hash('sha384',$missingBytes,true)),
            'sri512'=>'sha512-'.base64_encode(hash('sha512',$missingBytes,true)),'id'=>$fileIds[3],
        ]);
    $unauthorized=$service->reviewQueue([],[]);
    if($unauthorized['status']!==401) throw new RuntimeException('npm file rights review queue must require operator credentials.');
    $queue=$service->reviewQueue($headers,['limit'=>20]);
    if($queue['status']!==200 || count($queue['body']['data'])!==5 ||
        !str_contains($queue['body']['notice'],'not inherited')) {
        throw new RuntimeException('operator must see pending npm files and the explicit non-inheritance warning.');
    }
    putenv('RESILIENCE_OBJECT_STORE_ROOT='.$objects);
    $app=new App($pdo);
    $appQueue=$app->handle('GET','/v1/operator/npm/files/review-queue',$headers,'');
    if($appQueue['status']!==200 || count($appQueue['body']['data'])!==5) {
        throw new RuntimeException('App must expose the authenticated operator npm file review queue route.');
    }
    $badLicense=$service->decide($fileIds[0],json_encode([
        'action'=>'approve','reason'=>'Reviewed the package file redistribution rights.',
        'licenseId'=>'CUSTOM','licenseEvidenceUri'=>'https://opensource.org/license/mit/',
        'attributionText'=>'Retain upstream attribution and license notices.',
    ],JSON_THROW_ON_ERROR),$headers);
    if($badLicense['status']!==422) throw new RuntimeException('npm file review must reject unknown licenses.');
    $badEvidence=$service->decide($fileIds[0],json_encode([
        'action'=>'approve','reason'=>'Reviewed the package file redistribution rights.',
        'licenseId'=>'MIT','licenseEvidenceUri'=>'https://evil.example/license',
        'attributionText'=>'Retain upstream attribution and license notices.',
    ],JSON_THROW_ON_ERROR),$headers);
    if($badEvidence['status']!==422) throw new RuntimeException('npm file review must reject untrusted license evidence hosts.');

    $approved=$service->decide($fileIds[0],json_encode([
        'action'=>'approve','reason'=>'Reviewed the file license and verified its required attribution.',
        'licenseId'=>'MIT','licenseEvidenceUri'=>'https://opensource.org/license/mit/',
        'attributionText'=>'Review widget contributors; retain the MIT copyright and permission notice.',
    ],JSON_THROW_ON_ERROR),$headers);
    if($approved['status']!==200 || $approved['body']['status']!=='available_verified') {
        throw new RuntimeException('valid per-file rights approval must make the local file eligible.');
    }
    $stored=$pdo->prepare('SELECT state,redistribution_status,license_id,license_evidence_uri FROM resilience_npm_package_files WHERE id=:id');
    $stored->execute(['id'=>$fileIds[0]]);
    $approvedRow=$stored->fetch(PDO::FETCH_ASSOC);
    if($approvedRow['state']!=='available_verified'||$approvedRow['redistribution_status']!=='approved'||
        $approvedRow['license_id']!=='MIT'||$approvedRow['license_evidence_uri']!=='https://opensource.org/license/mit/') {
        throw new RuntimeException('file-level rights decision and evidence must be stored independently of the parent package license.');
    }

    $revoked=$service->decide($fileIds[0],json_encode([
        'action'=>'revoke','reason'=>'A later notice review found this file must no longer be redistributed.',
    ],JSON_THROW_ON_ERROR),$headers);
    if($revoked['status']!==200 || $revoked['body']['status']!=='revoked') {
        throw new RuntimeException('operator must be able to revoke an approved npm file.');
    }
    $reapprove=$service->decide($fileIds[0],json_encode([
        'action'=>'approve','reason'=>'Attempt to reapprove a previously revoked file.',
        'licenseId'=>'MIT','licenseEvidenceUri'=>'https://opensource.org/license/mit/',
        'attributionText'=>'Retain upstream attribution and license notices.',
    ],JSON_THROW_ON_ERROR),$headers);
    if($reapprove['status']!==409) throw new RuntimeException('revoked npm files must not be silently reapproved.');

    $denied=$service->decide($fileIds[1],json_encode([
        'action'=>'deny','reason'=>'The file license does not permit the intended redistribution.',
    ],JSON_THROW_ON_ERROR),$headers);
    if($denied['status']!==200 || $denied['body']['status']!=='denied_rights') {
        throw new RuntimeException('operator must be able to deny npm file redistribution.');
    }

    $pdo->prepare("UPDATE resilience_cdn_artifacts SET redistribution_status='revoked',state='withdrawn' WHERE id=:id")
        ->execute(['id'=>array_keys($parents)[2]]);
    $parentRevoked=$service->decide($fileIds[2],json_encode([
        'action'=>'approve','reason'=>'Attempt to approve a file after parent package rights were revoked.',
        'licenseId'=>'MIT','licenseEvidenceUri'=>'https://opensource.org/license/mit/',
        'attributionText'=>'Retain upstream attribution and license notices.',
    ],JSON_THROW_ON_ERROR),$headers);
    if($parentRevoked['status']!==409) throw new RuntimeException('file approval must fail when the parent package is no longer eligible.');

    $missing=$service->decide($fileIds[3],json_encode([
        'action'=>'approve','reason'=>'Attempt to approve a file whose object is missing.',
        'licenseId'=>'MIT','licenseEvidenceUri'=>'https://opensource.org/license/mit/',
        'attributionText'=>'Retain upstream attribution and license notices.',
    ],JSON_THROW_ON_ERROR),$headers);
    if($missing['status']!==409) throw new RuntimeException('missing private file object must block npm file approval.');
    $missingState=$pdo->prepare('SELECT state FROM resilience_npm_package_files WHERE id=:id');
    $missingState->execute(['id'=>$fileIds[3]]);
    if($missingState->fetchColumn()!=='quarantined') throw new RuntimeException('missing npm file object must be quarantined.');

    $badSri=$service->decide($fileIds[4],json_encode([
        'action'=>'approve','reason'=>'Attempt to approve a file with malformed stored SRI.',
        'licenseId'=>'MIT','licenseEvidenceUri'=>'https://opensource.org/license/mit/',
        'attributionText'=>'Retain upstream attribution and license notices.',
    ],JSON_THROW_ON_ERROR),$headers);
    if($badSri['status']!==409) throw new RuntimeException('malformed file SRI must block approval.');
    $badSriState=$pdo->prepare('SELECT state FROM resilience_npm_package_files WHERE id=:id');
    $badSriState->execute(['id'=>$fileIds[4]]);
    if($badSriState->fetchColumn()!=='quarantined') throw new RuntimeException('malformed npm file SRI must be quarantined.');

    $ids=array_keys($parents);
    $pdo->prepare('DELETE FROM resilience_cdn_audit_events WHERE artifact_id IN ('.implode(',',array_fill(0,count($ids),'?')).')')->execute($ids);
    $pdo->prepare('DELETE FROM resilience_npm_package_files WHERE id IN ('.implode(',',array_fill(0,count($fileIds),'?')).')')->execute($fileIds);
    $pdo->prepare('DELETE FROM resilience_cdn_artifacts WHERE id IN ('.implode(',',array_fill(0,count($ids),'?')).')')->execute($ids);
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='npm'")->execute(['enabled'=>$enabled]);
    $remove=static function(string $path) use (&$remove):void {
        if(is_dir($path)&&!is_link($path)) {foreach(new DirectoryIterator($path) as $entry)if(!$entry->isDot())$remove($entry->getPathname());@rmdir($path);}
        else @unlink($path);
    };
    $remove($root);
    putenv('RESILIENCE_OBJECT_STORE_ROOT');
}
