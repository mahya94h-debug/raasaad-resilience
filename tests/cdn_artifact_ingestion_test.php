<?php

declare(strict_types=1);

use Raasaad\Resilience\CdnArtifactIngestionService;
use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\SafeHttpFetcher;

function cdnArtifactIngestionTests(PDO $pdo): void
{
    $root = sys_get_temp_dir().'/raasaad-cdn-ingest-'.bin2hex(random_bytes(6));
    $objects = $root.'/objects';
    $quarantine = $root.'/quarantine';
    $body = 'window.RaaSaaDMirrorTest = true;';
    $sha512 = 'sha512-'.base64_encode(hash('sha512',$body,true));
    $fetcher = new SafeHttpFetcher(
        static fn (string $host): array => ['1.1.1.1'],
        static fn (string $host,string $path,string $ip,int $maxBytes): array => [
            'status'=>200,'headers'=>['content-type'=>'application/javascript'],'body'=>$body,
        ]
    );
    $store = new ContentAddressedFilesystemStore($objects);
    $cleanScanner = static fn (string $path): array => ['status'=>'clean','engine'=>'test-scanner','version'=>'1.0'];
    $service = new CdnArtifactIngestionService($pdo,$fetcher,$store,$quarantine,$cleanScanner,1048576);

    $insert = $pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
          license_evidence_uri,attribution_text,redistribution_status,state,sri_sha512,created_at,updated_at)
         VALUES (:id,'cdnjs','',:package,'1.0.0','app.min.js','1.0.0',
          'https://cdnjs.cloudflare.com/ajax/libs/cdn-ingest-test/1.0.0/app.min.js',
          'MIT','https://opensource.org/license/mit/','Test project attribution',
          'approved','eligible_pending_ingestion',:sri,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)"
    );
    $goodId='10000000-0000-4000-8000-000000000001';
    $insert->execute(['id'=>$goodId,'package'=>'cdn-ingest-test','sri'=>$sha512]);
    $result=$service->ingest($goodId);
    check($result['state']==='available_verified' && $result['bytes']===strlen($body), 'rights-approved clean bytes should become locally verified artifacts');
    check($store->verify($result['sha256']), 'ingested bytes must be stored under a verifiable content digest');
    $row=$pdo->prepare('SELECT state,redistribution_status,sha256,object_key,media_type,sri_sha512 FROM resilience_cdn_artifacts WHERE id=:id');
    $row->execute(['id'=>$goodId]);
    $stored=$row->fetch(PDO::FETCH_ASSOC);
    check($stored['state']==='available_verified' && $stored['redistribution_status']==='approved', 'artifact must remain rights-approved after ingestion');
    check($stored['sha256']===$stored['object_key'] && $stored['media_type']==='application/javascript', 'catalog must bind exact digest and safe static MIME');
    check($stored['sri_sha512']===$sha512, 'verified SRI must be persisted');
    $audit=$pdo->prepare("SELECT COUNT(*) FROM resilience_cdn_audit_events WHERE artifact_id=:id AND action='artifact_ingested'");
    $audit->execute(['id'=>$goodId]);
    check((int)$audit->fetchColumn()===1, 'successful ingestion must create an audit event');

    $badId='10000000-0000-4000-8000-000000000002';
    $insert->execute(['id'=>$badId,'package'=>'cdn-ingest-bad-sri','sri'=>'sha512-'.base64_encode(str_repeat('x',64))]);
    $mismatch=false;
    try { $service->ingest($badId); } catch (RuntimeException) { $mismatch=true; }
    check($mismatch, 'mismatched upstream SRI must reject ingestion');
    $badState=$pdo->prepare('SELECT state FROM resilience_cdn_artifacts WHERE id=:id');
    $badState->execute(['id'=>$badId]);
    check($badState->fetchColumn()==='quarantined', 'SRI mismatch must quarantine the artifact');

    $infectedId='10000000-0000-4000-8000-000000000003';
    $insert->execute(['id'=>$infectedId,'package'=>'cdn-ingest-infected','sri'=>$sha512]);
    $infectedService=new CdnArtifactIngestionService(
        $pdo,$fetcher,$store,$quarantine,
        static fn (string $path): array => ['status'=>'infected','engine'=>'test-scanner','version'=>'1.0'],
        1048576
    );
    $infected=false;
    try { $infectedService->ingest($infectedId); } catch (RuntimeException) { $infected=true; }
    check($infected, 'infected artifacts must never be published to the object store');
    $infectedState=$pdo->prepare('SELECT state FROM resilience_cdn_artifacts WHERE id=:id');
    $infectedState->execute(['id'=>$infectedId]);
    check($infectedState->fetchColumn()==='quarantined', 'malware detection must quarantine the artifact');

    $deniedId='10000000-0000-4000-8000-000000000004';
    $pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,redistribution_status,state,created_at,updated_at)
         VALUES (:id,'cdnjs','','cdn-ingest-denied','1.0.0','app.min.js','1.0.0',
          'https://cdnjs.cloudflare.com/ajax/libs/cdn-ingest-denied/1.0.0/app.min.js','denied','denied_rights',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)"
    )->execute(['id'=>$deniedId]);
    $denied=false;
    try { $service->ingest($deniedId); } catch (RuntimeException) { $denied=true; }
    check($denied, 'rights-denied artifacts must not be ingested');

    $cleanupIds = [$goodId,$badId,$infectedId,$deniedId];
    $placeholders = implode(',',array_fill(0,count($cleanupIds),'?'));
    $pdo->prepare('DELETE FROM resilience_cdn_audit_events WHERE artifact_id IN ('.$placeholders.')')->execute($cleanupIds);
    $pdo->prepare('DELETE FROM resilience_cdn_artifacts WHERE id IN ('.$placeholders.')')->execute($cleanupIds);

    $remove = static function (string $path) use (&$remove): void {
        if (!is_dir($path) || is_link($path)) { if (is_file($path) || is_link($path)) { @unlink($path); } return; }
        foreach (new DirectoryIterator($path) as $entry) {
            if (!$entry->isDot()) { $remove($entry->getPathname()); }
        }
        @rmdir($path);
    };
    $remove($root);
}
