<?php

declare(strict_types=1);

use Raasaad\Resilience\CdnjsCatalogConnector;
use Raasaad\Resilience\CdnjsCatalogSyncService;
use Raasaad\Resilience\SafeHttpFetcher;

function cdnjsCatalogSyncTests(PDO $pdo): void
{
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled = 0 WHERE provider_id = 'cdnjs'");
    $responses = static function (string $path): array {
        if ($path === '/libraries?fields=name') {
            return ['total'=>2,'available'=>2,'results'=>[['name'=>'jquery'],['name'=>'jquery-ui']]];
        }
        if (str_starts_with($path, '/libraries/jquery-ui/1.0.0?')) {
            return ['name'=>'jquery-ui','version'=>'1.0.0','files'=>['jquery-ui.js'],'sri'=>[],'license'=>'MIT'];
        }
        if (str_starts_with($path, '/libraries/jquery-ui?')) {
            return ['name'=>'jquery-ui','version'=>'1.0.0','versions'=>['1.0.0'],'license'=>'MIT'];
        }
        if (str_starts_with($path, '/libraries/jquery?')) {
            return ['name'=>'jquery','version'=>'3.7.1','versions'=>['3.7.1','3.7.0'],'license'=>'MIT'];
        }
        if (str_starts_with($path, '/libraries/legacy-library?')) {
            return ['name'=>'legacy-library','version'=>'9.0.0','versions'=>['9.0.0','1.0.0'],'license'=>'MIT'];
        }
        if (str_starts_with($path, '/libraries/legacy-library/1.0.0?')) {
            return ['name'=>'legacy-library','version'=>'1.0.0','files'=>['legacy.js'],'sri'=>[],'license'=>'MIT'];
        }
        if (str_starts_with($path, '/libraries/jquery/3.7.1?')) {
            return ['name'=>'jquery','version'=>'3.7.1','files'=>['jquery.min.js','dist/jquery.js'],'sri'=>['jquery.min.js'=>'sha512-'.str_repeat('A',32)],'license'=>'MIT'];
        }
        if (str_starts_with($path, '/libraries/jquery/3.7.0?')) {
            return ['name'=>'jquery','version'=>'3.7.0','files'=>['jquery.min.js'],'sri'=>[],'license'=>'MIT'];
        }
        return [];
    };
    $fetcher = new SafeHttpFetcher(
        static fn (string $host): array => ['1.1.1.1'],
        static function (string $host, string $path, string $ip, int $maxBytes) use ($responses): array {
            return ['status'=>200,'headers'=>[],'body'=>json_encode($responses($path),JSON_THROW_ON_ERROR)];
        }
    );
    $service = new CdnjsCatalogSyncService($pdo,new CdnjsCatalogConnector($fetcher));
    $disabledRejected = false;
    try {
        $service->syncLibrary('jquery',2);
    } catch (RuntimeException) {
        $disabledRejected = true;
    }
    check($disabledRejected, 'provider synchronization must remain disabled until explicit policy approval');

    $pdo->exec("UPDATE resilience_cdn_providers SET enabled = 1, policy_revision = 'test-approved' WHERE provider_id = 'cdnjs'");
    $result = $service->syncLibrary('jquery',2);
    check($result['versions_processed'] === 2, 'sync should process only the bounded exact versions');
    check($result['artifacts_created'] === 3 && $result['artifacts_seen'] === 3, 'sync should persist all exact-version file entries');
    $count = (int) $pdo->query("SELECT COUNT(*) FROM resilience_cdn_artifacts WHERE provider_id = 'cdnjs'")->fetchColumn();
    check($count === 3, 'catalog sync should persist one row per immutable version and file');
    $pending = (int) $pdo->query("SELECT COUNT(*) FROM resilience_cdn_artifacts WHERE redistribution_status = 'pending' AND state = 'discovered'")->fetchColumn();
    check($pending === 3, 'discovery must never auto-approve redistribution or mark artifacts available');
    $sri = $pdo->query("SELECT sri_sha512 FROM resilience_cdn_artifacts WHERE package_name = 'jquery' AND version = '3.7.1' AND path = 'jquery.min.js'")->fetchColumn();
    check(is_string($sri) && str_starts_with($sri,'sha512-'), 'upstream SRI metadata must be stored for the exact file');
    $source = $pdo->query("SELECT source_uri FROM resilience_cdn_artifacts WHERE package_name = 'jquery' AND version = '3.7.1' AND path = 'dist/jquery.js'")->fetchColumn();
    check($source === 'https://cdnjs.cloudflare.com/ajax/libs/jquery/3.7.1/dist/jquery.js', 'source URI must be generated from trusted provider coordinates');

    $replayed = $service->syncLibrary('jquery',2);
    check($replayed['artifacts_created'] === 0 && $replayed['artifacts_seen'] === 3, 'repeated catalog sync must be idempotent');
    $countAfterReplay = (int) $pdo->query("SELECT COUNT(*) FROM resilience_cdn_artifacts WHERE provider_id = 'cdnjs'")->fetchColumn();
    check($countAfterReplay === 3, 'idempotent sync must not duplicate artifact rows');

    $boundRejected = false;
    try {
        $service->syncLibrary('jquery',11);
    } catch (RuntimeException) {
        $boundRejected = true;
    }
    check($boundRejected, 'sync version batch must have a hard upper bound');

    $legacy=$service->syncLibrary('legacy-library',1,'1.0.0');
    check($legacy['versions_processed']===1 && $legacy['artifacts_created']===1,
        'operators must be able to discover a pinned legacy version outside the latest-version window.');
    $legacyState=$pdo->query("SELECT redistribution_status,state FROM resilience_cdn_artifacts WHERE package_name='legacy-library' AND version='1.0.0' AND path='legacy.js'")->fetch(PDO::FETCH_ASSOC);
    check($legacyState===['redistribution_status'=>'pending','state'=>'discovered'],
        'exact legacy-version discovery must still leave rights pending and files private.');
    $unknownLegacyRejected=false;
    try {$service->syncLibrary('legacy-library',1,'0.9.0');}
    catch(RuntimeException) {$unknownLegacyRejected=true;}
    check($unknownLegacyRejected,'exact-version discovery must reject versions absent from the official catalog.');

    $firstBatch = $service->syncCatalogBatch(1);
    check($firstBatch['status'] === 'ok' && $firstBatch['processed'] === 1, 'catalog worker should process a bounded first batch');
    check($firstBatch['remaining'] === 1 && !$firstBatch['completed'] && $firstBatch['last_library'] === 'jquery', 'catalog worker should expose its resumable position');
    $checkpoint = json_decode((string) $pdo->query("SELECT cursor FROM resilience_cdn_provider_sync_state WHERE provider_id = 'cdnjs'")->fetchColumn(), true, 8, JSON_THROW_ON_ERROR);
    check(($checkpoint['last_name'] ?? null) === 'jquery', 'catalog worker must persist its checkpoint after each library');

    $secondBatch = $service->syncCatalogBatch(1);
    check($secondBatch['processed'] === 1 && $secondBatch['completed'] && $secondBatch['remaining'] === 0, 'catalog worker should resume and finish the remaining batch');
    $clearedCursor = $pdo->query("SELECT cursor FROM resilience_cdn_provider_sync_state WHERE provider_id = 'cdnjs'")->fetchColumn();
    check($clearedCursor === null, 'completed catalog sweep should clear its cursor for the next full reconciliation');
    $catalogCount = (int) $pdo->query("SELECT COUNT(*) FROM resilience_cdn_artifacts WHERE provider_id = 'cdnjs'")->fetchColumn();
    check($catalogCount === 5, 'catalog sweep should add the second library and preserve the explicitly requested legacy version without duplicating artifacts');

    // Keep this shared in-memory integration database isolated for the following rights-review tests.
    $pdo->exec("DELETE FROM resilience_cdn_artifacts WHERE provider_id = 'cdnjs' AND package_name IN ('jquery-ui','legacy-library')");
}
