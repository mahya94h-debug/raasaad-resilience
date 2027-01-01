<?php

declare(strict_types=1);

use Raasaad\Resilience\App;

function captureLeaseTests(PDO $pdo, App $app, array $serviceAuth): void
{
    $workerToken = 'worker-secret-0123456789abcdef0123456789abcdef';
    putenv('RESILIENCE_WORKER_TOKEN=' . $workerToken);
    $workerAuth = ['Authorization'=>'Bearer ' . $workerToken];

    $unauthorized = $app->handle('POST','/v1/worker/captures/claim',$serviceAuth,'{}');
    check($unauthorized['status'] === 401, 'service credential must not authorize worker operations');
    $badDuration = $app->handle('POST','/v1/worker/captures/claim',$workerAuth,json_encode(['leaseSeconds'=>10],JSON_THROW_ON_ERROR));
    check($badDuration['status'] === 422, 'worker lease duration must be bounded');

    $pdo->exec("UPDATE resilience_captures SET status = 'failed' WHERE status = 'queued'");
    $source = $pdo->query("SELECT id FROM resilience_sources WHERE tenant_id IS NULL AND status = 'active' LIMIT 1")->fetch();
    check(is_array($source), 'worker test requires an active global source');
    $pdo->prepare("UPDATE resilience_sources SET robots_policy_status = 'available', robots_policy_content = '' WHERE id = ?")->execute([$source['id']]);
    $payload = json_encode([
        'sourceId'=>$source['id'],'path'=>'/worker-test',
        'idempotencyKey'=>'worker-lease-test-key-0001',
    ],JSON_THROW_ON_ERROR);
    $created = $app->handle('POST','/v1/captures',$serviceAuth,$payload);
    check($created['status'] === 202, 'worker test capture should queue');
    $captureId = $created['body']['id'];

    $claim = $app->handle('POST','/v1/worker/captures/claim',$workerAuth,'{}');
    check($claim['status'] === 200 && $claim['body']['id'] === $captureId, 'worker should atomically claim queued capture');
    check(strlen($claim['body']['leaseToken']) === 64, 'claim must return a random opaque lease token');
    $storedHash = $pdo->query("SELECT lease_token_hash FROM resilience_captures WHERE id = " . $pdo->quote($captureId))->fetchColumn();
    check($storedHash === hash('sha256',$claim['body']['leaseToken']), 'database must store only lease token hash');

    $noDuplicate = $app->handle('POST','/v1/worker/captures/claim',$workerAuth,'{}');
    check($noDuplicate['status'] === 204, 'a leased job must not be handed to another worker');

    $pdo->prepare("UPDATE resilience_captures SET lease_expires_at = '2000-01-01T00:00:00Z' WHERE id = ?")->execute([$captureId]);
    $pdo->prepare("UPDATE resilience_sources SET next_request_at = '2000-01-01T00:00:00Z' WHERE id = ?")->execute([$source['id']]);
    $reclaimed = $app->handle('POST','/v1/worker/captures/claim',$workerAuth,'{}');
    check($reclaimed['status'] === 200 && $reclaimed['body']['id'] === $captureId, 'expired lease must be reclaimable');
    check($reclaimed['body']['attempt'] === 2, 'reclaim must increment attempt counter');

    $stale = $app->handle('POST','/v1/worker/captures/'.$captureId.'/complete',$workerAuth,json_encode([
        'leaseToken'=>$claim['body']['leaseToken'],'sha256'=>str_repeat('a',64),
    ],JSON_THROW_ON_ERROR));
    check($stale['status'] === 409, 'previous lease token must be rejected after reclaim');

    $completed = $app->handle('POST','/v1/worker/captures/'.$captureId.'/complete',$workerAuth,json_encode([
        'leaseToken'=>$reclaimed['body']['leaseToken'],'sha256'=>str_repeat('b',64),
    ],JSON_THROW_ON_ERROR));
    check($completed['status'] === 200 && $completed['body']['status'] === 'stored', 'current lease may complete with a digest');
    $row = $pdo->prepare('SELECT status, lease_token_hash, lease_expires_at FROM resilience_captures WHERE id = ?');
    $row->execute([$captureId]);
    $state = $row->fetch();
    check($state['status'] === 'stored' && $state['lease_token_hash'] === null && $state['lease_expires_at'] === null, 'completion must clear lease material');

    $retryPayload = json_encode([
        'sourceId'=>$source['id'],'path'=>'/worker-retry-test',
        'idempotencyKey'=>'worker-lease-test-key-0002',
    ],JSON_THROW_ON_ERROR);
    $retryCreated = $app->handle('POST','/v1/captures',$serviceAuth,$retryPayload);
    $retryId = $retryCreated['body']['id'];
    for ($attempt=1; $attempt<=5; $attempt++) {
        $pdo->prepare("UPDATE resilience_sources SET next_request_at = '2000-01-01T00:00:00Z' WHERE id = ?")->execute([$source['id']]);
        $job = $app->handle('POST','/v1/worker/captures/claim',$workerAuth,'{}');
        check($job['status'] === 200 && $job['body']['id'] === $retryId, 'failed job should be eligible for bounded retry');
        $failed = $app->handle('POST','/v1/worker/captures/'.$retryId.'/fail',$workerAuth,json_encode([
            'leaseToken'=>$job['body']['leaseToken'],'errorCode'=>'upstream_timeout',
        ],JSON_THROW_ON_ERROR));
        check($failed['status'] === 200, 'worker failure should be accepted for valid lease');
        check($failed['body']['status'] === ($attempt === 5 ? 'failed' : 'queued'), 'retry limit must terminate after five attempts');
    }
    $crashPayload = json_encode([
        'sourceId'=>$source['id'],'path'=>'/worker-crash-test',
        'idempotencyKey'=>'worker-lease-test-key-0003',
    ],JSON_THROW_ON_ERROR);
    $crashCreated = $app->handle('POST','/v1/captures',$serviceAuth,$crashPayload);
    $crashId = $crashCreated['body']['id'];
    for ($attempt=1; $attempt<=5; $attempt++) {
        $pdo->prepare("UPDATE resilience_sources SET next_request_at = '2000-01-01T00:00:00Z' WHERE id = ?")->execute([$source['id']]);
        $crashedLease = $app->handle('POST','/v1/worker/captures/claim',$workerAuth,'{}');
        check($crashedLease['status'] === 200 && $crashedLease['body']['id'] === $crashId, 'crashed lease should be reclaimed until attempt ceiling');
        $pdo->prepare("UPDATE resilience_captures SET lease_expires_at = '2000-01-01T00:00:00Z' WHERE id = ?")->execute([$crashId]);
        $pdo->prepare("UPDATE resilience_sources SET next_request_at = '2000-01-01T00:00:00Z' WHERE id = ?")->execute([$source['id']]);
    }
    $afterExhaustion = $app->handle('POST','/v1/worker/captures/claim',$workerAuth,'{}');
    check($afterExhaustion['status'] === 204, 'exhausted expired lease must not be reissued');
    $crashState = $pdo->prepare('SELECT status, last_error_code FROM resilience_captures WHERE id = ?');
    $crashState->execute([$crashId]);
    $terminal = $crashState->fetch();
    check($terminal['status'] === 'failed' && $terminal['last_error_code'] === 'lease_expired_max_attempts', 'expired job at retry ceiling must be terminalized');

    $putenvResult = putenv('RESILIENCE_WORKER_TOKEN');
}
