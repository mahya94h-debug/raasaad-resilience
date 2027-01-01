<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\App;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

putenv('RESILIENCE_SERVICE_TOKEN=0123456789abcdef0123456789abcdef');
$pdo = new PDO('sqlite::memory:');
check(class_exists(App::class), 'PSR-4 bootstrap must load the control-plane class');
$app = new App($pdo);
$app->migrate();
$auth = ['Authorization' => 'Bearer 0123456789abcdef0123456789abcdef'];

check($app->handle('GET', '/health/live', [], '')['status'] === 200, 'liveness must be public');
check($app->handle('GET', '/health/ready', [], '')['status'] === 200, 'readiness must verify database');
check($app->handle('POST', '/v1/sources', [], '{}')['status'] === 401, 'writes must require auth');

$source = $app->handle('POST', '/v1/sources', $auth, json_encode([
    'host' => 'example.org',
    'policyVersion' => '2027-01',
    'rightsBasis' => 'public_access_policy',
], JSON_THROW_ON_ERROR));
check($source['status'] === 201, 'valid source should be registered');
$sourceId = $source['body']['id'];
check($source['body']['status'] === 'pending_review', 'new source must require review');

$badRobots = $app->handle('POST', '/v1/sources', $auth, json_encode([
    'host'=>'bad-robots.example', 'policyVersion'=>'2027-01',
    'rightsBasis'=>'public_access_policy', 'robotsRequired'=>'false',
], JSON_THROW_ON_ERROR));
check($badRobots['status'] === 422, 'robotsRequired must be a boolean');

$invalid = $app->handle('POST', '/v1/captures', $auth, json_encode([
    'sourceId' => $sourceId, 'path' => 'https://evil.example/x', 'idempotencyKey' => 'capture-key-00001',
], JSON_THROW_ON_ERROR));
check($invalid['status'] === 422, 'absolute URLs must be rejected');

$pending = $app->handle('POST', '/v1/captures', $auth, json_encode([
    'sourceId' => $sourceId, 'path' => '/news/today', 'idempotencyKey' => 'capture-key-00002',
], JSON_THROW_ON_ERROR));
check($pending['status'] === 422, 'unapproved sources must not be captured');

$pdo->prepare("UPDATE resilience_sources SET status = 'active' WHERE id = ?")->execute([$sourceId]);
$payload = json_encode(['sourceId'=>$sourceId,'path'=>'/news/today','idempotencyKey'=>'capture-key-00003'], JSON_THROW_ON_ERROR);
$queued = $app->handle('POST', '/v1/captures', $auth, $payload);
check($queued['status'] === 202 && $queued['body']['status'] === 'queued', 'approved source capture should queue');
$replayed = $app->handle('POST', '/v1/captures', $auth, $payload);
check($replayed['status'] === 202 && $replayed['body']['id'] === $queued['body']['id'], 'idempotent retry must return same capture');
$conflict = $app->handle('POST', '/v1/captures', $auth, json_encode([
    'sourceId'=>$sourceId, 'path'=>'/different', 'idempotencyKey'=>'capture-key-00003',
], JSON_THROW_ON_ERROR));
check($conflict['status'] === 409, 'idempotency key reuse with different path must conflict');

$otherSource = $app->handle('POST', '/v1/sources', $auth, json_encode([
    'host'=>'example.net', 'policyVersion'=>'2027-01', 'rightsBasis'=>'open_license',
], JSON_THROW_ON_ERROR));
$pdo->prepare("UPDATE resilience_sources SET status = 'active' WHERE id = ?")->execute([$otherSource['body']['id']]);
$crossSourceReplay = $app->handle('POST', '/v1/captures', $auth, json_encode([
    'sourceId'=>$otherSource['body']['id'], 'path'=>'/news/today', 'idempotencyKey'=>'capture-key-00003',
], JSON_THROW_ON_ERROR));
check($crossSourceReplay['status'] === 409, 'idempotency keys must not cross source boundaries');

$readCapture = $app->handle('GET', '/v1/captures/' . $queued['body']['id'], $auth, '');
check($readCapture['status'] === 200, 'capture status must be retrievable');

check(!App::validHost('127.0.0.1'), 'IP literals must not be accepted as source hosts');
check(!App::validHost('localhost'), 'single-label hosts must not be accepted');
check(!App::validRelativePath('/%2e%2e/private'), 'encoded traversal must be rejected');
check(!App::validRelativePath('/a%2fb'), 'encoded path separators must be rejected');
check(!App::validRelativePath('/%252e%252e/private'), 'nested percent encoding must be rejected');
check(!App::validRelativePath('//evil.example/path'), 'protocol-relative path must be rejected');
check(App::validRelativePath('/archive/page?id=1'), 'ordinary relative path should be accepted');

echo "Control-plane integration tests passed.\n";
