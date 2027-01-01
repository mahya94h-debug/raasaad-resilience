<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\LibraryIndexOutboxWorker;
use Raasaad\Resilience\OpenSearchLibraryTextIndexer;

try {
    $dsn = getenv('RESILIENCE_DB_DSN') ?: '';
    $dbUser = getenv('RESILIENCE_DB_USER') ?: null;
    $dbPassword = getenv('RESILIENCE_DB_PASSWORD') ?: null;
    $objectRoot = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
    $endpoint = getenv('RESILIENCE_OPENSEARCH_URL') ?: '';
    $username = getenv('RESILIENCE_OPENSEARCH_USERNAME') ?: '';
    $password = getenv('RESILIENCE_OPENSEARCH_PASSWORD') ?: '';
    $caFile = getenv('RESILIENCE_OPENSEARCH_CA_FILE') ?: '';
    $index = getenv('RESILIENCE_OPENSEARCH_INDEX') ?: 'raasaad_library_text_v1';
    $timeout = filter_var(getenv('RESILIENCE_OPENSEARCH_TIMEOUT') ?: '20', FILTER_VALIDATE_INT);
    $limit = filter_var(getenv('RESILIENCE_LIBRARY_INDEX_BATCH') ?: '25', FILTER_VALIDATE_INT);
    if ($dsn === '' || $objectRoot === '' || $endpoint === '' || $username === '' ||
        $password === '' || $caFile === '' || $timeout === false || $limit === false ||
        $timeout < 2 || $timeout > 120 || $limit < 1 || $limit > 250) {
        throw new RuntimeException('Database, object store, OpenSearch TLS credentials and valid batch settings are required.');
    }

    // Migrations are intentionally not run by this worker. Apply reviewed migrations separately.
    $db = new PDO($dsn, $dbUser, $dbPassword, [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    ]);
    $store = new ContentAddressedFilesystemStore($objectRoot, true);
    $indexer = new OpenSearchLibraryTextIndexer($endpoint, $index, $username, $password, $caFile, $timeout);
    $worker = new LibraryIndexOutboxWorker($db, $store, [$indexer, 'indexBatch']);
    $workerId = preg_replace('/[^A-Za-z0-9._-]/', '-', gethostname() ?: 'library-indexer') . '-' . getmypid();
    $result = $worker->runOnce($workerId, $limit);
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(($result['failed'] ?? 0) > 0 ? 2 : 0);
} catch (Throwable $e) {
    error_log('RaaSaaD library index worker: ' . $e->getMessage());
    fwrite(STDERR, "Library indexing failed; unacknowledged events remain retryable.\n");
    exit(1);
}
