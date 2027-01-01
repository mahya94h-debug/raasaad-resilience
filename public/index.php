<?php

declare(strict_types=1);

use Raasaad\Resilience\App;

require dirname(__DIR__) . '/bootstrap.php';

try {
    $app = App::connect();
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $queryString = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_QUERY) ?: '';
    $query = [];
    parse_str($queryString, $query);
    $result = $app->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $path, $headers, file_get_contents('php://input') ?: '', $query);
    http_response_code($result['status']);
    foreach (($result['headers'] ?? []) as $name=>$value) {
        header($name . ': ' . $value);
    }
    if (isset($result['internalRedirect'])) {
        header('X-Accel-Redirect: ' . $result['internalRedirect']);
        exit;
    }
    if (is_string($result['body'] ?? null)) {
        echo $result['body'];
        exit;
    }
    if (!isset($result['headers']['Content-Type'])) {
        header('Content-Type: application/json; charset=utf-8');
    }
    if (!isset($result['headers']['Cache-Control'])) {
        header('Cache-Control: no-store');
    }
    echo json_encode($result['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    error_log('Resilience bootstrap failed: ' . $e->getMessage());
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo '{"error":"service_unavailable"}';
}
