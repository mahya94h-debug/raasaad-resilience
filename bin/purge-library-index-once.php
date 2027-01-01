<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\LibraryIndexPurgeWorker;
use Raasaad\Resilience\OpenSearchLibraryTextIndexer;

try {
    $dsn=getenv('RESILIENCE_DB_DSN') ?: '';
    $dbUser=getenv('RESILIENCE_DB_USER') ?: null;
    $dbPassword=getenv('RESILIENCE_DB_PASSWORD') ?: null;
    $endpoint=getenv('RESILIENCE_OPENSEARCH_URL') ?: '';
    $username=getenv('RESILIENCE_OPENSEARCH_USERNAME') ?: '';
    $password=getenv('RESILIENCE_OPENSEARCH_PASSWORD') ?: '';
    $caFile=getenv('RESILIENCE_OPENSEARCH_CA_FILE') ?: '';
    $index=getenv('RESILIENCE_OPENSEARCH_INDEX') ?: 'raasaad_library_text_v1';
    $timeout=filter_var(getenv('RESILIENCE_OPENSEARCH_TIMEOUT') ?: '20',FILTER_VALIDATE_INT);
    $limit=filter_var(getenv('RESILIENCE_LIBRARY_PURGE_BATCH') ?: '50',FILTER_VALIDATE_INT);
    if($dsn==='' || $endpoint==='' || $username==='' || $password==='' || $caFile==='' ||
        $timeout===false || $limit===false || $timeout<2 || $timeout>120 || $limit<1 || $limit>250){
        throw new RuntimeException('Database and strict-TLS OpenSearch credentials plus valid batch settings are required.');
    }
    // This command never applies migrations; use the separately reviewed migration process.
    $db=new PDO($dsn,$dbUser,$dbPassword,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $indexer=new OpenSearchLibraryTextIndexer($endpoint,$index,$username,$password,$caFile,$timeout);
    $worker=new LibraryIndexPurgeWorker($db,[$indexer,'deleteDocument']);
    $workerId=preg_replace('/[^A-Za-z0-9._-]/','-',gethostname() ?: 'library-purger').'-'.getmypid();
    $result=$worker->runOnce($workerId,$limit);
    fwrite(STDOUT,json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL);
    exit(($result['failed'] ?? 0)>0?2:0);
}catch(Throwable $e){
    error_log('RaaSaaD library index purge worker: '.$e->getMessage());
    fwrite(STDERR,"Library index purge failed; unacknowledged tombstones remain retryable.\n");
    exit(1);
}
