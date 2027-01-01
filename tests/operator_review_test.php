<?php

declare(strict_types=1);

use Raasaad\Resilience\\SourceReviewService;

function operatorReviewTests(PDO $pdo, App $app, array $auth): void
{
    putenv('RESILIENCE_OPERATOR_TOKEN=abcdef0123456789abcdef0123456789');
    $operator = ['Authorization'=>'Bearer abcdef0123456789abcdef0123456789','X-Operator-Id'=>'reviewer.test'];
    $service = new SourceReviewService($pdo);
    $source = $app->handle('POST','/v1/sources',$auth,json_encode([
        'host'=>'review-queue.example','policyVersion'=>'2027-01','rightsBasis'=>'open_license'
    ],JSON_THROW_ON_ERROR));
    if ($source['status'] !== 201) { throw new RuntimeException('review fixture source must be created'); }
    $id = $source['body']['id'];
    $queue = $app->handle('GET','/v1/operator/sources/review-queue',$operator,'');
    if ($queue['status'] !== 200 || !in_array($id,array_column($queue['body']['data'],'id'),true)) {
        throw new RuntimeException('pending source must appear in operator review queue');
    }
    $unauthorized = $app->handle('POST','/v1/operator/sources/'.$id.'/decision',$auth,json_encode(['action'=>'approve','reason'=>'verified rights basis']));
    if ($unauthorized['status'] !== 401) { throw new RuntimeException('operator decision requires dedicated operator token'); }
    $missingReason = $app->handle('POST','/v1/operator/sources/'.$id.'/decision',$operator,json_encode(['action'=>'approve','reason'=>'short']));
    if ($missingReason['status'] !== 422) { throw new RuntimeException('operator decision requires meaningful reason'); }
    $approved = $app->handle('POST','/v1/operator/sources/'.$id.'/decision',$operator,json_encode(['action'=>'approve','reason'=>'Rights basis reviewed and accepted.']));
    if ($approved['status'] !== 200 || $approved['body']['status'] !== 'active') {
        throw new RuntimeException('pending source can be approved');
    }
    $reapprove = $app->handle('POST','/v1/operator/sources/'.$id.'/decision',$operator,json_encode(['action'=>'approve','reason'=>'duplicate approval attempt']));
    if ($reapprove['status'] !== 409) { throw new RuntimeException('source transition must reject stale decisions'); }
    $paused = $app->handle('POST','/v1/operator/sources/'.$id.'/decision',$operator,json_encode(['action'=>'pause','reason'=>'Temporary policy investigation.']));
    if ($paused['status'] !== 200 || $paused['body']['status'] !== 'paused') {
        throw new RuntimeException('active source can be paused');
    }
    $resumed = $app->handle('POST','/v1/operator/sources/'.$id.'/decision',$operator,json_encode(['action'=>'resume','reason'=>'Investigation completed safely.']));
    if ($resumed['status'] !== 200 || $resumed['body']['status'] !== 'active') {
        throw new RuntimeException('paused source can be resumed');
    }
    $events = $pdo->query('SELECT action, operator_id FROM resilience_source_review_events WHERE source_id = '.$pdo->quote($id).' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    if (count($events) !== 3 || $events[0]['action'] !== 'approve' || $events[2]['operator_id'] !== 'reviewer.test') {
        throw new RuntimeException('every successful source decision must be audited');
    }
}
