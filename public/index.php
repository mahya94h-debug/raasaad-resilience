<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Raasaad\Resilience\App;

try {
    $app = App::connect();
    $app->migrate();
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $result = $app->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $path, $headers, file_get_contents('php://input') ?: '');
    http_response_code($result['status']);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($result['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    error_log('Resilience bootstrap failed: ' . $e->getMessage());
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"error":"service_unavailable"}';
}
