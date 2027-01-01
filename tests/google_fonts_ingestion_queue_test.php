<?php

declare(strict_types=1);

use Raasaad\Resilience\CdnArtifactIngestionQueueService;
use Raasaad\Resilience\CdnArtifactIngestionService;
use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\SafeHttpFetcher;

function googleFontsIngestionQueueTests(PDO $pdo): void
{
    $cdnjsEnabled=(int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='cdnjs'")->fetchColumn();
    $fontsEnabled=(int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='google-fonts'")->fetchColumn();
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=0 WHERE provider_id='cdnjs'");
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id='google-fonts'");
    $artifactId='63000000-0000-4000-8000-000000000001';
    $jobId='64000000-0000-4000-8000-000000000001';
    $now=gmdate('c');
    $pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
          license_evidence_uri,attribution_text,redistribution_status,state,created_at,updated_at)
         VALUES (:id,'google-fonts','','Roboto','v30','Roboto-Regular.woff2','v30/Roboto-Regular.woff2',
          'https://fonts.gstatic.com/s/roboto/v30/Roboto-Regular.woff2','OFL-1.1',
          'https://github.com/google/fonts/blob/main/ofl/roboto/OFL.txt',
          'Roboto font family; retain upstream OFL notices.','approved','eligible_pending_ingestion',:created,:updated)"
    )->execute(['id'=>$artifactId,'created'=>$now,'updated'=>$now]);
    $pdo->prepare(
        "INSERT INTO resilience_cdn_ingestion_jobs
         (id,artifact_id,idempotency_key,status,attempts,available_at,created_at,updated_at)
         VALUES (:id,:artifact,'google-fonts:test-font-v30:regular','pending',0,:available,:created,:updated)"
    )->execute(['id'=>$jobId,'artifact'=>$artifactId,'available'=>$now,'created'=>$now,'updated'=>$now]);
    $queue=new CdnArtifactIngestionQueueService($pdo);
    $job=$queue->claim('google-fonts-test-worker');
    if(!$job || $job['artifact_id']!==$artifactId || $job['attempts']!==1) {
        throw new RuntimeException('generic CDN ingestion queue must claim approved Google Fonts WOFF2 artifacts.');
    }
    $root=sys_get_temp_dir().'/raasaad-google-font-ingest-'.bin2hex(random_bytes(6));
    $objectRoot=$root.'/objects';
    $quarantineRoot=$root.'/quarantine';
    $fontBytes='wOF2'.str_repeat('A',64);
    $fetcher=new SafeHttpFetcher(
        static fn(string $host):array=>['1.1.1.1'],
        static fn(string $host,string $path,string $ip,int $maxBytes,array $headers=[]):array=>[
            'status'=>200,'headers'=>['content-type'=>'font/woff2'],'body'=>$fontBytes,
        ]
    );
    $ingestion=new CdnArtifactIngestionService(
        $pdo,$fetcher,new ContentAddressedFilesystemStore($objectRoot),$quarantineRoot,
        static fn(string $path):array=>['status'=>'clean','engine'=>'test-scanner','version'=>'1.0']
    );
    $ingested=$ingestion->ingest($artifactId);
    if($ingested['state']!=='available_verified' || $ingested['media_type']!=='font/woff2' ||
        $ingested['sha256']!==hash('sha256',$fontBytes)) {
        throw new RuntimeException('approved Google Fonts WOFF2 must pass MIME, magic, scanner and digest validation before storage.');
    }
    if(!$queue->complete($job['id'],$job['lease_token'])) {
        throw new RuntimeException('Google Fonts ingestion job must complete with its current lease.');
    }
    $status=$pdo->prepare('SELECT status FROM resilience_cdn_ingestion_jobs WHERE id=:id');
    $status->execute(['id'=>$jobId]);
    if($status->fetchColumn()!=='done') {
        throw new RuntimeException('Google Fonts ingestion queue completion must be persisted.');
    }
    $remove=static function(string $path) use (&$remove):void {
        if(!is_dir($path) || is_link($path)) { if(is_file($path)||is_link($path)) @unlink($path); return; }
        foreach(new DirectoryIterator($path) as $entry) if(!$entry->isDot()) $remove($entry->getPathname());
        @rmdir($path);
    };
    $remove($root);
    $pdo->prepare('DELETE FROM resilience_cdn_ingestion_jobs WHERE id=:id')->execute(['id'=>$jobId]);
    $pdo->prepare('DELETE FROM resilience_cdn_artifacts WHERE id=:id')->execute(['id'=>$artifactId]);
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='cdnjs'")->execute(['enabled'=>$cdnjsEnabled]);
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='google-fonts'")->execute(['enabled'=>$fontsEnabled]);
}
