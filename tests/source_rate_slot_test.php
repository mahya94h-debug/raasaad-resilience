<?php

declare(strict_types=1);

use Raasaad\Resilience\App;

function sourceRateSlotTests(PDO $pdo, App $app, array $serviceAuth): void
{
    $workerToken = 'worker-rate-0123456789abcdef0123456789abcdef';
    putenv('RESILIENCE_WORKER_TOKEN=' . $workerToken);
    $workerAuth = ['Authorization'=>'Bearer ' . $workerToken];

    $source = $app->handle('POST','/v1/sources',$serviceAuth,json_encode([
        'host'=>'rate-policy.example','policyVersion'=>'2027-01','rightsBasis'=>'public_access_policy',
        'maxRequestsPerMinute'=>30,
    ],JSON_THROW_ON_ERROR));
    check($source['status'] === 201, 'rate slot source should be registered');
    $sourceId = $source['body']['id'];
    $pdo->prepare("UPDATE resilience_sources SET status = 'active', robots_policy_status = 'available', robots_policy_content = '', robots_crawl_delay_seconds = 3 WHERE id = ?")->execute([$sourceId]);

    $first = $app->handle('POST','/v1/captures',$serviceAuth,json_encode([
        'sourceId'=>$sourceId,'path'=>'/one','idempotencyKey'=>'rate-slot-test-key-0001',
    ],JSON_THROW_ON_ERROR));
    $second = $app->handle('POST','/v1/captures',$serviceAuth,json_encode([
        'sourceId'=>$sourceId,'path'=>'/two','idempotencyKey'=>'rate-slot-test-key-0002',
    ],JSON_THROW_ON_ERROR));
    check($first['status'] === 202 && $second['status'] === 202, 'both rate test captures should queue');

    $claimed = $app->handle('POST','/v1/worker/captures/claim',$workerAuth,'{}');
    check($claimed['status'] === 200 && in_array($claimed['body']['id'], [$first['body']['id'], $second['body']['id']], true), 'one queued source request should claim');
    $blocked = $app->handle('POST','/v1/worker/captures/claim',$workerAuth,'{}');
    check($blocked['status'] === 204, 'second request for same source must wait for shared rate slot');

    $slot = $pdo->prepare('SELECT next_request_at FROM resilience_sources WHERE id = ?');
    $slot->execute([$sourceId]);
    $nextRequestAt = $slot->fetchColumn();
    check(is_string($nextRequestAt), 'claim must persist a shared source rate slot');
    check(strtotime($nextRequestAt) >= time() + 2, 'robots crawl delay must be the effective minimum interval when stricter than source rate');
    $delay = $pdo->prepare('SELECT robots_crawl_delay_seconds FROM resilience_sources WHERE id = ?');
    $delay->execute([$sourceId]);
    check((float) $delay->fetchColumn() === 3.0, 'robots crawl delay must be retained as source policy');

    $pdo->prepare("UPDATE resilience_sources SET next_request_at = '2000-01-01T00:00:00Z' WHERE id = ?")->execute([$sourceId]);
    $next = $app->handle('POST','/v1/worker/captures/claim',$workerAuth,'{}');
    check($next['status'] === 200 && $next['body']['id'] !== $claimed['body']['id'], 'the other source request may be claimed after its shared rate slot expires');

    foreach ([$claimed, $next] as $lease) {
        $app->handle('POST','/v1/worker/captures/'.$lease['body']['id'].'/complete',$workerAuth,json_encode([
            'leaseToken'=>$lease['body']['leaseToken'],'sha256'=>str_repeat('c',64),
        ],JSON_THROW_ON_ERROR));
    }
    putenv('RESILIENCE_WORKER_TOKEN');
}
