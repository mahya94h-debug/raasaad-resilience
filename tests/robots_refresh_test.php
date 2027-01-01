<?php

declare(strict_types=1);

use Raasaad\Resilience\App;
use Raasaad\Resilience\RobotsPolicyRefreshService;

function robotsRefreshTests(PDO $pdo, App $app, array $serviceAuth): void
{
    $previous = $pdo->query("SELECT id FROM resilience_sources WHERE status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
    $pdo->exec("UPDATE resilience_sources SET status = 'paused' WHERE status = 'active'");
    $operatorToken = 'robots-refresh-0123456789abcdef0123456789';
    putenv('RESILIENCE_OPERATOR_TOKEN=' . $operatorToken);
    $sources = [];
    foreach (['robots-refresh-ok.example','robots-refresh-missing.example','robots-refresh-down.example'] as $host) {
        $created = $app->handle('POST','/v1/sources',$serviceAuth,json_encode([
            'host'=>$host,'policyVersion'=>'2027-01','rightsBasis'=>'public_access_policy',
        ],JSON_THROW_ON_ERROR));
        check($created['status'] === 201, 'robots refresh test source should register');
        $sources[$host] = $created['body']['id'];
        $pdo->prepare("UPDATE resilience_sources SET status = 'active' WHERE id = ?")->execute([$created['body']['id']]);
    }

    try {
        $fetchCalls = [];
        $fetch = static function (string $host, string $path, int $maxBytes) use (&$fetchCalls): array {
            $fetchCalls[] = [$host,$path,$maxBytes];
            if ($path !== '/robots.txt' || $maxBytes !== 12000) {
                throw new RuntimeException('robots refresh must use bounded robots.txt requests');
            }
            return match ($host) {
                'robots-refresh-ok.example' => [
                    'status'=>200,'headers'=>['content-type'=>'text/plain'],
                    'body'=>"User-agent: raasaad-crawler\nCrawl-delay: 2\nDisallow: /hidden\n",
                ],
                'robots-refresh-missing.example' => ['status'=>404,'headers'=>[],'body'=>''],
                default => ['status'=>503,'headers'=>[],'body'=>'unavailable'],
            };
        };
        $service = new RobotsPolicyRefreshService($pdo, $fetch);
        $stats = $service->refresh(10);
        check($stats === ['processed'=>3,'available'=>2,'unavailable'=>1,'errors'=>0], 'refresh must distinguish successful, missing and unavailable robots responses');
        check(count($fetchCalls) === 3, 'refresh must process each due active source once');
        $rows = $pdo->query("SELECT host, robots_policy_status, robots_crawl_delay_seconds, robots_policy_content, robots_next_refresh_at FROM resilience_sources WHERE host LIKE 'robots-refresh-%' ORDER BY host")->fetchAll(PDO::FETCH_ASSOC);
        check(count($rows) === 3, 'refresh test should retain all source policies');
        $byHost = [];
        foreach ($rows as $row) { $byHost[$row['host']] = $row; }
        check($byHost['robots-refresh-ok.example']['robots_policy_status'] === 'available' &&
            (float)$byHost['robots-refresh-ok.example']['robots_crawl_delay_seconds'] === 2.0,
            'successful robots response must persist parsed crawl delay');
        check($byHost['robots-refresh-missing.example']['robots_policy_status'] === 'available' &&
            $byHost['robots-refresh-missing.example']['robots_policy_content'] === '',
            '404 robots response must be represented as an empty available policy');
        check($byHost['robots-refresh-down.example']['robots_policy_status'] === 'unavailable',
            'server failures must fail closed');

        $notDue = (new RobotsPolicyRefreshService($pdo, static fn (): array => throw new RuntimeException('not due')))->refresh(10);
        check($notDue['processed'] === 0, 'refresh schedule must avoid repeated immediate requests');
        $pdo->prepare("UPDATE resilience_sources SET robots_next_refresh_at = '2000-01-01T00:00:00Z' WHERE id = ?")
            ->execute([$sources['robots-refresh-down.example']]);
        $retry = (new RobotsPolicyRefreshService($pdo, static fn (string $host, string $path, int $maxBytes): array => [
            'status'=>200,'headers'=>['content-type'=>'text/plain'],'body'=>"User-agent: *\nDisallow: /private\n",
        ]))->refresh(10);
        check($retry === ['processed'=>1,'available'=>1,'unavailable'=>0,'errors'=>0],
            'unavailable policy must be retried after its shorter backoff');
        try {
            $service->refresh(101);
            throw new RuntimeException('refresh limit must be bounded');
        } catch (InvalidArgumentException $e) {
            check(str_contains($e->getMessage(), 'between 1 and 100'), 'refresh limit validation must be explicit');
        }
    } finally {
        $pdo->prepare("UPDATE resilience_sources SET status = 'paused' WHERE id = ?")->execute([$sources['robots-refresh-ok.example']]);
        $pdo->prepare("UPDATE resilience_sources SET status = 'paused' WHERE id = ?")->execute([$sources['robots-refresh-missing.example']]);
        $pdo->prepare("UPDATE resilience_sources SET status = 'paused' WHERE id = ?")->execute([$sources['robots-refresh-down.example']]);
        foreach ($previous as $id) {
            $pdo->prepare("UPDATE resilience_sources SET status = 'active' WHERE id = ?")->execute([$id]);
        }
    }
}
