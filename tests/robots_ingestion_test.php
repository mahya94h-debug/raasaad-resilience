<?php

declare(strict_types=1);

use Raasaad\Resilience\App;

function robotsIngestionTests(PDO $pdo, App $app, array $serviceAuth): void
{
    $operatorToken = 'robots-operator-0123456789abcdef0123456789';
    putenv('RESILIENCE_OPERATOR_TOKEN=' . $operatorToken);
    $operator = ['Authorization'=>'Bearer ' . $operatorToken];
    $source = $app->handle('POST','/v1/sources',$serviceAuth,json_encode([
        'host'=>'robots-ingestion.example','policyVersion'=>'2027-01','rightsBasis'=>'public_access_policy',
    ],JSON_THROW_ON_ERROR));
    check($source['status'] === 201, 'robots ingestion source should be registered');
    $id = $source['body']['id'];
    $pdo->prepare("UPDATE resilience_sources SET status = 'active' WHERE id = ?")->execute([$id]);
    $blockedCapture = $app->handle('POST','/v1/captures',$serviceAuth,json_encode([
        'sourceId'=>$id,'path'=>'/private/secret','idempotencyKey'=>'robots-ingest-capture-002',
    ],JSON_THROW_ON_ERROR));
    check($blockedCapture['status'] === 202, 'robots disallow fixture should queue before policy ingestion');
    $pdo->prepare("UPDATE resilience_captures SET created_at = '2000-01-01T00:00:00Z' WHERE id = ?")->execute([$blockedCapture['body']['id']]);
    $capture = $app->handle('POST','/v1/captures',$serviceAuth,json_encode([
        'sourceId'=>$id,'path'=>'/robots-check','idempotencyKey'=>'robots-ingest-capture-001',
    ],JSON_THROW_ON_ERROR));
    check($capture['status'] === 202, 'robots ingestion capture should queue');
    $unauthorized = $app->handle('POST','/v1/operator/sources/'.$id.'/robots-policy',$serviceAuth,'{}');
    check($unauthorized['status'] === 401, 'robots policy ingestion must require dedicated operator auth');
    $unavailable = $app->handle('POST','/v1/operator/sources/'.$id.'/robots-policy',$operator,json_encode(['fetchStatus'=>'unavailable'],JSON_THROW_ON_ERROR));
    check($unavailable['status'] === 200 && $unavailable['body']['robotsPolicyStatus'] === 'unavailable', 'failed required robots fetch must be recorded');
    $workerToken = 'robots-worker-0123456789abcdef0123456789';
    putenv('RESILIENCE_WORKER_TOKEN=' . $workerToken);
    $worker = ['Authorization'=>'Bearer ' . $workerToken];
    $blocked = $app->handle('POST','/v1/worker/captures/claim',$worker,'{}');
    check($blocked['status'] === 204, 'worker must fail closed while required robots policy is unavailable');
    $available = $app->handle('POST','/v1/operator/sources/'.$id.'/robots-policy',$operator,json_encode([
        'fetchStatus'=>'available',
        'robotsTxt'=>"User-agent: raasaad-crawler\nCrawl-delay: 4.25\nDisallow: /private\n",
    ],JSON_THROW_ON_ERROR));
    check($available['status'] === 200 && $available['body']['crawlDelaySeconds'] === 4.25, 'trusted robots document must set parsed crawl delay');
    check(preg_match('/^[a-f0-9]{64}$/D', $available['body']['sha256']) === 1, 'robots document digest must be recorded');
    $state = $pdo->prepare('SELECT robots_policy_status, robots_crawl_delay_seconds, robots_policy_sha256 FROM resilience_sources WHERE id = ?');
    $state->execute([$id]);
    $row = $state->fetch(PDO::FETCH_ASSOC);
    check($row['robots_policy_status'] === 'available' && (float)$row['robots_crawl_delay_seconds'] === 4.25, 'parsed robots policy must persist');
    check($row['robots_policy_sha256'] === $available['body']['sha256'], 'stored digest must match response digest');
    $allowedLease = $app->handle('POST','/v1/worker/captures/claim',$worker,'{}');
    check($allowedLease['status'] === 200 && $allowedLease['body']['path'] === '/robots-check', 'claim must lease an allowed path');
    $blockedState = $pdo->prepare('SELECT status, last_error_code FROM resilience_captures WHERE id = ?');
    $blockedState->execute([$blockedCapture['body']['id']]);
    $blockedRow = $blockedState->fetch(PDO::FETCH_ASSOC);
    check($blockedRow['status'] === 'rejected' && $blockedRow['last_error_code'] === 'robots_disallowed', 'disallowed path must be rejected before worker lease');
    $pdo->prepare("UPDATE resilience_captures SET status = 'failed', lease_token_hash = NULL, lease_expires_at = NULL WHERE id = ?")->execute([$allowedLease['body']['id']]);
    $pdo->prepare("UPDATE resilience_sources SET next_request_at = '2000-01-01T00:00:00Z' WHERE id = ?")->execute([$id]);
    $bad = $app->handle('POST','/v1/operator/sources/'.$id.'/robots-policy',$operator,json_encode([
        'fetchStatus'=>'available','robotsTxt'=>str_repeat('x',12001),
    ],JSON_THROW_ON_ERROR));
    check($bad['status'] === 422, 'oversized robots documents must be rejected');
    $extra = $app->handle('POST','/v1/operator/sources/'.$id.'/robots-policy',$operator,json_encode([
        'fetchStatus'=>'available','robotsTxt'=>'','crawlDelaySeconds'=>0,
    ],JSON_THROW_ON_ERROR));
    check($extra['status'] === 422, 'operator cannot override parsed policy values');
    putenv('RESILIENCE_WORKER_TOKEN');
}
