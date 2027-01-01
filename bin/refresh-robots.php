<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\App;
use Raasaad\Resilience\RobotsPolicyRefreshService;
use Raasaad\Resilience\SafeHttpFetcher;

try {
    $limit = 25;
    foreach (array_slice($argv, 1) as $argument) {
        if (str_starts_with($argument, '--limit=')) {
            $value = filter_var(substr($argument, 8), FILTER_VALIDATE_INT);
            if ($value === false || $value < 1 || $value > 100) {
                throw new InvalidArgumentException('Limit must be between 1 and 100.');
            }
            $limit = $value;
        } else {
            throw new InvalidArgumentException('Unknown argument.');
        }
    }
    $app = App::connect();
    $fetcher = new SafeHttpFetcher();
    $service = new RobotsPolicyRefreshService(
        $app->database(),
        static fn (string $host, string $path, int $maxBytes): array => $fetcher->fetch($host, $path, $maxBytes)
    );
    $result = $service->refresh($limit);
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit($result['errors'] === 0 ? 0 : 2);
} catch (Throwable $e) {
    error_log('RaaSaaD robots refresh: ' . $e->getMessage());
    fwrite(STDERR, "Robots policy refresh failed.\n");
    exit(1);
}
