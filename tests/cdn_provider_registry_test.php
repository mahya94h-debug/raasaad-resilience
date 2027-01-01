<?php

declare(strict_types=1);

use Raasaad\Resilience\CdnProviderRegistry;

function cdnProviderRegistryTests(PDO $pdo): void
{
    $registry = new CdnProviderRegistry();
    $providers = $registry->all();
    check(count($providers) >= 6, 'initial CDN provider registry must include the core provider set');
    check($registry->get('cdnjs')['discovery'] === 'official_catalog_api', 'cdnjs must use its official catalog API');
    check($registry->get('npm')['hosts'] === ['replicate.npmjs.com','registry.npmjs.org'], 'npm replication and metadata hosts must be exact and allowlisted');
    check($registry->allowsSourceUri('cdnjs', 'https://cdnjs.cloudflare.com/ajax/libs/jquery/3.7.1/jquery.min.js'), 'known cdnjs asset host must be allowed');
    check($registry->allowsSourceUri('npm', 'https://registry.npmjs.org/jquery/-/jquery-3.7.1.tgz'), 'official npm tarball host must be allowed');
    check($registry->allowsSourceUri('npm', 'https://registry.npmjs.org/@types%2Fnode/-/node-22.0.0.tgz'), 'scoped npm tarballs may use the single encoded scope separator');
    check(!$registry->allowsSourceUri('cdnjs', 'https://cdnjs.cloudflare.com/@types%2Fnode/file.js'), 'encoded scope separators must not be enabled for unrelated providers');
    check(!$registry->allowsSourceUri('npm', 'https://registry.npmjs.org/@types%2Fnode/%2e%2e/private.tgz'), 'scoped npm paths must still reject traversal');
    check(!$registry->allowsSourceUri('cdnjs', 'https://evil.example/asset.js'), 'unregistered hosts must be rejected');
    check(!$registry->allowsSourceUri('cdnjs', 'http://cdnjs.cloudflare.com/asset.js'), 'plain HTTP source URLs must be rejected');
    check(!$registry->allowsSourceUri('cdnjs', 'https://user@cdnjs.cloudflare.com/asset.js'), 'userinfo in source URLs must be rejected');
    check(!$registry->allowsSourceUri('cdnjs', 'https://cdnjs.cloudflare.com:8443/asset.js'), 'nonstandard ports must be rejected');
    check(!$registry->allowsSourceUri('cdnjs', 'https://cdnjs.cloudflare.com/asset.js?redirect=https://evil.example'), 'query strings must be rejected in canonical source URLs');
    check(!$registry->allowsSourceUri('cdnjs', 'https://cdnjs.cloudflare.com/%2e%2e/private.js'), 'encoded traversal paths must be rejected');
    check(!$registry->allowsSourceUri('unknown', 'https://cdnjs.cloudflare.com/asset.js'), 'unknown providers must fail closed');
    $unknownRejected = false;
    try {
        $registry->get('unlisted-provider');
    } catch (InvalidArgumentException) {
        $unknownRejected = true;
    }
    check($unknownRejected, 'unknown provider lookup must throw');

    $seeded = $pdo->query('SELECT COUNT(*) FROM resilience_cdn_providers')->fetchColumn();
    check((int) $seeded === 6, 'provider seeds must exist but remain disabled pending rights and policy review');
    $enabled = $pdo->query('SELECT COUNT(*) FROM resilience_cdn_providers WHERE enabled = 1')->fetchColumn();
    check((int) $enabled === 0, 'no upstream provider may be enabled by default');

    $invalidPublishRejected = false;
    try {
        $pdo->exec("INSERT INTO resilience_cdn_artifacts (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,redistribution_status,state,created_at,updated_at) VALUES ('00000000-0000-4000-8000-000000000001','cdnjs','','jquery','3.7.1','/jquery.min.js','3.7.1','https://cdnjs.cloudflare.com/jquery.min.js','approved','available_verified',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
    } catch (PDOException) {
        $invalidPublishRejected = true;
    }
    check($invalidPublishRejected, 'verified artifacts must require digest, object binding, byte size, verification time and rights evidence');

    $pdo->exec("UPDATE resilience_cdn_providers SET enabled = 0 WHERE provider_id = 'cdnjs'");

    foreach (['resilience_cdn_providers','resilience_cdn_artifacts','resilience_cdn_provider_sync_state','resilience_cdn_ingestion_jobs','resilience_cdn_audit_events'] as $table) {
        $pdo->query('SELECT 1 FROM ' . $table . ' LIMIT 1');
    }
}
