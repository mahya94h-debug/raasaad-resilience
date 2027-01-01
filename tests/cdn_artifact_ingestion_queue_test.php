<?php

declare(strict_types=1);

use Raasaad\Resilience\CdnArtifactIngestionQueueService;
use Raasaad\Resilience\CdnArtifactIngestionWorker;

function cdnArtifactIngestionQueueTests(PDO $pdo): void
{
    $providerEnabled = (int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='cdnjs'")->fetchColumn();
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id='cdnjs'");
    $pdo->prepare(
        "UPDATE resilience_cdn_ingestion_jobs SET status='cancelled',last_error_code='test_cleanup'
         WHERE status='pending' AND artifact_id IN (
           SELECT id FROM resilience_cdn_artifacts WHERE state!='eligible_pending_ingestion'
             OR redistribution_status!='approved'
         )"
    )->execute();

    $artifactIds = [
        '40000000-0000-4000-8000-000000000001',
        '40000000-0000-4000-8000-000000000002',
        '40000000-0000-4000-8000-000000000003',
        '40000000-0000-4000-8000-000000000004',
        '40000000-0000-4000-8000-000000000005',
        '40000000-0000-4000-8000-000000000006',
    ];
    $jobIds = [
        '50000000-0000-4000-8000-000000000001',
        '50000000-0000-4000-8000-000000000002',
        '50000000-0000-4000-8000-000000000003',
        '50000000-0000-4000-8000-000000000004',
        '50000000-0000-4000-8000-000000000005',
        '50000000-0000-4000-8000-000000000006',
    ];
    $insertArtifact = $pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
          license_evidence_uri,attribution_text,redistribution_status,state,created_at,updated_at)
         VALUES (:id,'cdnjs','',:package,'1.0.0','index.js','1.0.0',
          'https://cdnjs.cloudflare.com/ajax/libs/queue-test/1.0.0/index.js',
          'MIT','https://opensource.org/license/mit/','Queue test attribution',
          'approved','eligible_pending_ingestion',:created,:updated)"
    );
    $insertJob = $pdo->prepare(
        "INSERT INTO resilience_cdn_ingestion_jobs
         (id,artifact_id,idempotency_key,status,attempts,available_at,created_at,updated_at)
         VALUES (:id,:artifact,:key,'pending',:attempts,:available,:created,:updated)"
    );
    $now = gmdate('c');
    foreach ($artifactIds as $i=>$artifactId) {
        $insertArtifact->execute([
            'id'=>$artifactId,'package'=>'queue-test-'.$i,'created'=>$now,'updated'=>$now,
        ]);
    }
    $makeJob = static function (int $index,int $attempts=0) use ($insertJob,$artifactIds,$jobIds,$now): void {
        $insertJob->execute([
            'id'=>$jobIds[$index],'artifact'=>$artifactIds[$index],
            'key'=>'queue-test:'.$jobIds[$index],'attempts'=>$attempts,
            'available'=>$now,'created'=>$now,'updated'=>$now,
        ]);
    };

    $queue = new CdnArtifactIngestionQueueService($pdo,5,300);
    $makeJob(0);
    $first = $queue->claim('queue-test-worker');
    if ($first === null || $first['artifact_id'] !== $artifactIds[0] || $first['attempts'] !== 1) {
        throw new RuntimeException('approved CDN ingestion job must be claimed with a bounded lease.');
    }
    if ($queue->claim('queue-test-worker-2') !== null) {
        throw new RuntimeException('active ingestion lease must prevent a duplicate concurrent claim.');
    }
    $pdo->prepare("UPDATE resilience_cdn_ingestion_jobs SET lease_until='2000-01-01T00:00:00+00:00' WHERE id=:id")
        ->execute(['id'=>$first['id']]);
    $second = $queue->claim('queue-test-worker-2');
    if ($second === null || $second['attempts'] !== 2 || $queue->complete($first['id'],$first['lease_token'])) {
        throw new RuntimeException('expired lease must be reclaimed and stale tokens must not complete jobs.');
    }
    $failed = $queue->fail($second['id'],$second['lease_token'],'network_error');
    if ($failed['status'] !== 'pending' || $failed['available_at'] === null ||
        strtotime($failed['available_at']) <= time()) {
        throw new RuntimeException('transient ingestion failure must be retried with delayed backoff.');
    }
    $pdo->prepare("UPDATE resilience_cdn_ingestion_jobs SET available_at='2000-01-01T00:00:00+00:00' WHERE id=:id")
        ->execute(['id'=>$second['id']]);
    $third = $queue->claim('queue-test-worker');
    if ($third === null || $third['attempts'] !== 3 || !$queue->complete($third['id'],$third['lease_token'])) {
        throw new RuntimeException('valid lease holder must complete a retried ingestion job exactly once.');
    }

    $makeJob(1,4);
    $maxed = $queue->claim('queue-test-worker');
    if ($maxed === null || $maxed['attempts'] !== 5) {
        throw new RuntimeException('queue must enforce the configured maximum attempt count.');
    }
    $terminal = $queue->fail($maxed['id'],$maxed['lease_token'],'storage_error');
    if ($terminal['status'] !== 'failed') {
        throw new RuntimeException('exhausted CDN ingestion job must become terminal failed.');
    }

    $makeJob(2);
    $revoked = $queue->claim('queue-test-worker');
    if ($revoked === null) {
        throw new RuntimeException('rights revocation fixture must be claimable before revocation.');
    }
    $pdo->prepare("UPDATE resilience_cdn_artifacts SET state='withdrawn',redistribution_status='revoked' WHERE id=:id")
        ->execute(['id'=>$artifactIds[2]]);
    $cancelled = $queue->fail($revoked['id'],$revoked['lease_token'],'ingestion_failed');
    if ($cancelled['status'] !== 'cancelled') {
        throw new RuntimeException('rights revoked during ingestion must cancel the queue job.');
    }

    $makeJob(3);
    $worker = new CdnArtifactIngestionWorker($queue,static fn (string $id): bool => true,'queue-test-worker');
    $success = $worker->runOnce();
    if ($success['status'] !== 'stored' || $success['artifact_id'] !== $artifactIds[3]) {
        throw new RuntimeException('queue worker must execute and complete a successful ingestion callback.');
    }

    $makeJob(4);
    $failingWorker = new CdnArtifactIngestionWorker(
        $queue,
        static function (string $id): void { throw new RuntimeException('simulated transient upstream failure'); },
        'queue-test-worker'
    );
    $failure = $failingWorker->runOnce();
    if ($failure['status'] !== 'failed' || $failure['retry_status'] !== 'pending') {
        throw new RuntimeException('queue worker must retry transient ingestion failures.');
    }

    $makeJob(5);
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=0 WHERE provider_id='cdnjs'");
    if ($queue->claim('queue-test-worker') !== null) {
        throw new RuntimeException('disabled provider must pause ingestion queue claims.');
    }
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id='cdnjs'");

    $marks = implode(',',array_fill(0,count($jobIds),'?'));
    $pdo->prepare('DELETE FROM resilience_cdn_ingestion_jobs WHERE id IN ('.$marks.')')->execute($jobIds);
    $pdo->prepare('DELETE FROM resilience_cdn_audit_events WHERE artifact_id IN ('.implode(',',array_fill(0,count($artifactIds),'?')).')')->execute($artifactIds);
    $pdo->prepare('DELETE FROM resilience_cdn_artifacts WHERE id IN ('.implode(',',array_fill(0,count($artifactIds),'?')).')')->execute($artifactIds);
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='cdnjs'")
        ->execute(['enabled'=>$providerEnabled]);
}
