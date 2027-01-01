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
$dnsRecords = [];
$app = new App($pdo, static function (string $name) use (&$dnsRecords): array { return $dnsRecords[$name] ?? []; });
$app->migrate();
$auth = ['Authorization' => 'Bearer 0123456789abcdef0123456789abcdef'];

check($app->handle('GET', '/health/live', [], '')['status'] === 200, 'liveness must be public');
check($app->handle('GET', '/health/ready', [], '')['status'] === 200, 'readiness must verify database');
check($app->handle('POST', '/v1/sources', [], '{}')['status'] === 401, 'writes must require auth');

$claim = $app->handle('POST', '/v1/tenants/42/site-claims', $auth, json_encode(['host'=>'owned.example'], JSON_THROW_ON_ERROR));
check($claim['status'] === 201, 'tenant should be able to create a domain claim');
check($claim['body']['status'] === 'pending_verification', 'new claim must await DNS proof');
$claimId = $claim['body']['id'];
$claimList = $app->handle('GET', '/v1/tenants/42/site-claims', $auth, '');
check($claimList['status'] === 200 && count($claimList['body']['data']) === 1, 'tenant can list its own site claims');
$otherClaimList = $app->handle('GET', '/v1/tenants/43/site-claims', $auth, '');
check($otherClaimList['status'] === 200 && $otherClaimList['body']['data'] === [], 'tenant list must not include another tenant claims');
$claimPath = '/v1/tenants/42/site-claims/' . $claimId;
$notVerified = $app->handle('POST', $claimPath . '/verify', $auth, '');
check($notVerified['status'] === 422, 'claim must not verify without the exact DNS TXT token');
$dnsRecords[$claim['body']['dnsRecordName']] = [['txt'=>$claim['body']['dnsRecordValue']]];
$verified = $app->handle('POST', $claimPath . '/verify', $auth, '');
check($verified['status'] === 200 && $verified['body']['status'] === 'verified', 'matching DNS TXT token must verify ownership');
$tenantSourceId = $verified['body']['sourceId'];
check($verified['body']['sourceStatus'] === 'pending_review', 'DNS proof must not bypass archive policy review');
$claimRead = $app->handle('GET', $claimPath, $auth, '');
check($claimRead['status'] === 200, 'tenant can read its own claim');
check(!array_key_exists('dnsRecordValue', $claimRead['body']), 'verification secret must only be returned at creation');
$otherTenantRead = $app->handle('GET', '/v1/tenants/43/site-claims/' . $claimId, $auth, '');
check($otherTenantRead['status'] === 404, 'tenant cannot read another tenant claim');
$duplicateClaim = $app->handle('POST', '/v1/tenants/43/site-claims', $auth, json_encode(['host'=>'owned.example'], JSON_THROW_ON_ERROR));
check($duplicateClaim['status'] === 409, 'a domain cannot be claimed by multiple tenants');
$expiringClaim = $app->handle('POST', '/v1/tenants/42/site-claims', $auth, json_encode(['host'=>'renewable.example'], JSON_THROW_ON_ERROR));
$pdo->prepare("UPDATE resilience_site_claims SET expires_at = '2000-01-01T00:00:00+00:00' WHERE id = ?")->execute([$expiringClaim['body']['id']]);
$expiredVerify = $app->handle('POST', '/v1/tenants/42/site-claims/' . $expiringClaim['body']['id'] . '/verify', $auth, '');
check($expiredVerify['status'] === 410, 'expired DNS challenges must be rejected');
$renewedClaim = $app->handle('POST', '/v1/tenants/43/site-claims', $auth, json_encode(['host'=>'renewable.example'], JSON_THROW_ON_ERROR));
check($renewedClaim['status'] === 201, 'expired claim must be renewable');
check($renewedClaim['body']['id'] === $expiringClaim['body']['id'], 'renewal should retain claim audit identity');


$pdo->prepare("UPDATE resilience_sources SET status = 'active' WHERE id = ?")->execute([$tenantSourceId]);
$tenantCapturePayload = json_encode([
    'sourceId'=>$tenantSourceId, 'tenantId'=>'42', 'path'=>'/public-page',
    'idempotencyKey'=>'tenant-capture-key-001',
], JSON_THROW_ON_ERROR);
$missingTenant = $app->handle('POST', '/v1/captures', $auth, json_encode([
    'sourceId'=>$tenantSourceId, 'path'=>'/public-page', 'idempotencyKey'=>'tenant-capture-key-002',
], JSON_THROW_ON_ERROR));
check($missingTenant['status'] === 404, 'tenant source must require matching tenant identity');
$wrongTenant = $app->handle('POST', '/v1/captures', $auth, json_encode([
    'sourceId'=>$tenantSourceId, 'tenantId'=>'43', 'path'=>'/public-page',
    'idempotencyKey'=>'tenant-capture-key-003',
], JSON_THROW_ON_ERROR));
check($wrongTenant['status'] === 404, 'tenant source must reject a different tenant identity');
$tenantCapture = $app->handle('POST', '/v1/captures', $auth, $tenantCapturePayload);
check($tenantCapture['status'] === 202, 'verified tenant may queue captures after source approval');
$tenantCaptureRead = $app->handle('GET', '/v1/tenants/42/captures/' . $tenantCapture['body']['id'], $auth, '');
check($tenantCaptureRead['status'] === 200, 'tenant can read its own capture');
$tenantCaptureLeak = $app->handle('GET', '/v1/tenants/43/captures/' . $tenantCapture['body']['id'], $auth, '');
check($tenantCaptureLeak['status'] === 404, 'tenant cannot read another tenant capture');
$unscopedTenantCapture = $app->handle('GET', '/v1/captures/' . $tenantCapture['body']['id'], $auth, '');
check($unscopedTenantCapture['status'] === 404, 'tenant capture must not be visible on global endpoint');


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

require __DIR__ . '/operator_review_test.php';
operatorReviewTests($pdo, $app, $auth);

require __DIR__ . '/robots_policy_test.php';
robotsPolicyTests();

require __DIR__ . '/robots_ingestion_test.php';
robotsIngestionTests($pdo, $app, $auth);

require __DIR__ . '/capture_lease_test.php';
captureLeaseTests($pdo, $app, $auth);

require __DIR__ . '/public_address_policy_test.php';
publicAddressPolicyTests();

require __DIR__ . '/safe_http_fetcher_test.php';
safeHttpFetcherTests();

require __DIR__ . '/capture_worker_test.php';
captureWorkerTests();

require __DIR__ . '/warc_writer_test.php';
warcWriterTests();

require __DIR__ . '/source_rate_slot_test.php';
sourceRateSlotTests($pdo, $app, $auth);

require __DIR__ . '/robots_refresh_test.php';

require __DIR__ . '/cdn_provider_registry_test.php';
cdnProviderRegistryTests($pdo);

require __DIR__ . '/cdnjs_catalog_connector_test.php';
cdnjsCatalogConnectorTests();

require __DIR__ . '/cdn_dependency_audit_test.php';
cdnDependencyAuditTests();

require __DIR__ . '/cdn_migration_plan_test.php';
cdnMigrationPlanTests();

require __DIR__ . '/cdnjs_catalog_sync_test.php';
cdnjsCatalogSyncTests($pdo);

require __DIR__ . '/jsdelivr_data_connector_test.php';
jsDelivrDataConnectorTests();

require __DIR__ . '/google_fonts_css_connector_test.php';
googleFontsCssConnectorTests();

require __DIR__ . '/google_fonts_discovery_test.php';
googleFontsDiscoveryServiceTests($pdo);

require __DIR__ . '/npm_replication_test.php';
npmReplicationTests($pdo);

require __DIR__ . '/npm_package_metadata_test.php';
npmPackageMetadataTests($pdo);

require __DIR__ . '/npm_tarball_candidate_test.php';
npmTarballCandidateTests($pdo);

require __DIR__ . '/jsdelivr_metadata_sync_test.php';
jsDelivrMetadataSyncTests($pdo);

require __DIR__ . '/npm_tarball_validator_test.php';
npmTarballValidatorTests();

require __DIR__ . '/npm_tarball_ingestion_test.php';
npmTarballIngestionTests($pdo);

require __DIR__ . '/npm_package_file_extraction_test.php';
npmPackageFileExtractionTests($pdo);

require __DIR__ . '/npm_package_file_review_test.php';
npmPackageFileReviewTests($pdo);

require __DIR__ . '/npm_package_file_delivery_test.php';
npmPackageFileDeliveryTests($pdo);

require __DIR__ . '/npm_registry_read_test.php';
npmRegistryReadTests($pdo);

require __DIR__ . '/npm_lockfile_migration_test.php';
npmLockfileMigrationTests();

require __DIR__ . '/safe_http_stream_fetcher_test.php';
safeHttpStreamFetcherTests();

require __DIR__ . '/cdn_artifact_review_test.php';
cdnArtifactReviewTests($pdo, $app);

require __DIR__ . '/google_fonts_approval_test.php';
googleFontsApprovalQueueTests($pdo, $app);

require __DIR__ . '/cdn_artifact_ingestion_queue_test.php';
cdnArtifactIngestionQueueTests($pdo);

require __DIR__ . '/google_fonts_ingestion_queue_test.php';
googleFontsIngestionQueueTests($pdo);

require __DIR__ . '/google_fonts_css_delivery_test.php';
googleFontsCssDeliveryTests($pdo);

require __DIR__ . '/google_fonts_availability_test.php';
googleFontsAvailabilityTests($pdo);

require __DIR__ . '/cdn_artifact_ingestion_test.php';
cdnArtifactIngestionTests($pdo);

require __DIR__ . '/cdn_public_delivery_test.php';

require __DIR__ . '/cdn_artifact_availability_test.php';
cdnArtifactAvailabilityTests($pdo);
cdnPublicDeliveryTests($pdo);

require __DIR__ . '/cdn_catalog_read_test.php';
cdnCatalogReadTests($pdo);

require __DIR__ . '/library_catalog_test.php';
libraryCatalogTests($pdo, $app, $auth);

require __DIR__ . '/library_pdf_intake_test.php';
libraryPdfIntakeTests($pdo);

require __DIR__ . '/epub_archive_validator_test.php';
epubArchiveValidatorTests();

require __DIR__ . '/library_epub_intake_test.php';
libraryEpubIntakeTests($pdo);

require __DIR__ . '/epub_text_extractor_test.php';
epubTextExtractorTests();

require __DIR__ . '/library_text_persistence_test.php';
libraryTextPersistenceTests($pdo);

require __DIR__ . '/library_index_outbox_test.php';
libraryIndexOutboxTests($pdo);

require __DIR__ . '/library_pdf_text_extraction_test.php';
libraryPdfTextExtractionTests($pdo);

require __DIR__ . '/library_pdf_ocr_test.php';
libraryPdfOcrTests($pdo);

require __DIR__ . '/library_index_reconciliation_test.php';
libraryIndexReconciliationTests($pdo);
robotsRefreshTests($pdo, $app, $auth);

echo "Control-plane integration tests passed.\n";
