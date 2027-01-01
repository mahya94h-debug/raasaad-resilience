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
