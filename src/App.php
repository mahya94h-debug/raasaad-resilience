<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use Throwable;

final class App
{
    private PDO $db;
    private SiteClaimService $siteClaims;

    public function __construct(PDO $db, ?callable $txtResolver = null)
    {
        $this->db = $db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->siteClaims = new SiteClaimService($db, $txtResolver);
    }

    public static function connect(): self
    {
        $defaultDirectory = dirname(__DIR__) . '/var';
        if (!is_dir($defaultDirectory) && !mkdir($defaultDirectory, 0700, true) && !is_dir($defaultDirectory)) {
            throw new \RuntimeException('Database directory cannot be created.');
        }
        $dsn = getenv('RESILIENCE_DB_DSN') ?: 'sqlite:' . $defaultDirectory . '/resilience.sqlite';
        $user = getenv('RESILIENCE_DB_USER') ?: null;
        $pass = getenv('RESILIENCE_DB_PASSWORD') ?: null;
        $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        return new self($pdo);
    }

    public function database(): PDO
    {
        return $this->db;
    }

    public function migrate(): void
    {
        $sql = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
        if ($sql === false) {
            throw new \RuntimeException('Database schema is unavailable.');
        }
        $this->db->exec($sql);
        $this->db->exec('CREATE TABLE IF NOT EXISTS resilience_schema_migrations (version VARCHAR(120) PRIMARY KEY, applied_at VARCHAR(40) NOT NULL)');
        $directory = dirname(__DIR__) . '/database/migrations';
        $migrations = glob($directory . '/*.sql') ?: [];
        sort($migrations, SORT_STRING);
        foreach ($migrations as $file) {
            $version = basename($file, '.sql');
            $check = $this->db->prepare('SELECT version FROM resilience_schema_migrations WHERE version = :version');
            $check->execute(['version' => $version]);
            if ($check->fetch()) {
                continue;
            }
            $migration = file_get_contents($file);
            if ($migration === false) {
                throw new \RuntimeException('Migration file cannot be read.');
            }
            $this->db->beginTransaction();
            try {
                $this->db->exec($migration);
                $insert = $this->db->prepare('INSERT INTO resilience_schema_migrations (version, applied_at) VALUES (:version, :applied)');
                $insert->execute(['version' => $version, 'applied' => gmdate('c')]);
                $this->db->commit();
            } catch (\Throwable $e) {
                if ($this->db->inTransaction()) { $this->db->rollBack(); }
                throw $e;
            }
        }
    }

    /** @return array{status:int,body:array<string,mixed>} */
    public function handle(string $method, string $path, array $headers, string $rawBody, array $query = []): array
    {
        try {
            if ($method === 'GET' && $path === '/health/live') {
                return $this->response(200, ['status' => 'ok']);
            }
            if ($method === 'GET' && $path === '/health/ready') {
                $this->db->query('SELECT 1');
                return $this->response(200, ['status' => 'ok']);
            }
            $maxBodyBytes = $path === '/v1/cdn/npm/availability' ? 1048576 : (in_array($path,['/v1/cdn/npm/files/availability','/v1/cdn/availability'],true) ? 262144 : 16384);
            if (strlen($rawBody) > $maxBodyBytes) {
                return $this->response(413, ['error' => 'payload_too_large']);
            }
            if ($method === 'POST' && $path === '/v1/cdn/availability') {
                $objectRoot = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
                if ($objectRoot === '') {
                    return $this->response(503, ['error'=>'cdn_storage_unavailable']);
                }
                $availability = new CdnArtifactAvailabilityService(
                    $this->db,
                    new ContentAddressedFilesystemStore($objectRoot, true)
                );
                return $availability->check($rawBody, $headers);
            }
            if ($method === 'GET' && in_array($path, ['/v1/cdn/search','/v1/cdn/status'], true)) {
                $catalog = new CdnCatalogReadService($this->db);
                return $path === '/v1/cdn/search' ? $catalog->search($query, $headers) : $catalog->status($headers);
            }
            if ($method === 'GET' && $path === '/v1/cdn/fonts/google/availability') {
                $objectRoot = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
                if ($objectRoot === '') {
                    return $this->response(503, ['error'=>'cdn_storage_unavailable']);
                }
                $availability = new GoogleFontsAvailabilityService(
                    $this->db,
                    new ContentAddressedFilesystemStore($objectRoot, true)
                );
                return $availability->family($query, $headers);
            }
            if ($method === 'POST' && $path === '/v1/cdn/npm/files/availability') {
                $objectRoot = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
                if ($objectRoot === '') {
                    return $this->response(503, ['error'=>'cdn_storage_unavailable']);
                }
                $availability = new NpmPackageFileAvailabilityService(
                    $this->db,
                    new ContentAddressedFilesystemStore($objectRoot, true)
                );
                return $availability->check($rawBody, $headers);
            }
            if ($method === 'POST' && $path === '/v1/cdn/npm/availability') {
                $objectRoot = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
                if ($objectRoot === '') {
                    return $this->response(503, ['error'=>'cdn_storage_unavailable']);
                }
                $registry = new NpmRegistryReadService($this->db, new ContentAddressedFilesystemStore($objectRoot, true));
                return $registry->availability($rawBody, $headers);
            }
            if (str_starts_with($path, '/npm/')) {
                $objectRoot = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
                if ($objectRoot === '') {
                    return $this->response(503, ['error'=>'cdn_storage_unavailable']);
                }
                $registry = new NpmRegistryReadService($this->db, new ContentAddressedFilesystemStore($objectRoot, true));
                if (preg_match('#^/npm/(.+?)@([^/]+)/(.+)$#D', $path, $npmFileMatch)) {
                    $fileDelivery = new NpmPackageFileDeliveryService(
                        $this->db,
                        new ContentAddressedFilesystemStore($objectRoot, true)
                    );
                    return $fileDelivery->serve($npmFileMatch[1], $npmFileMatch[2], $npmFileMatch[3], $method, $headers);
                }
                if (preg_match('#^/npm/([^/]+)/-/([^/]+)\\.tgz$#iD', $path, $npmTarballMatch)) {
                    return $registry->tarball($npmTarballMatch[1], $npmTarballMatch[2], $method, $headers);
                }
                if (preg_match('#^/npm/([^/]+)$#D', $path, $npmPackageMatch)) {
                    return $registry->package($npmPackageMatch[1], $method, $headers);
                }
                return $this->response(404, ['error'=>'not_found']);
            }
            if (str_starts_with($path, '/cdnjs/')) {
                if (!preg_match('#^/cdnjs/([A-Za-z0-9%._-]{1,600})/([A-Za-z0-9%._+-]{1,300})/(.+)$#D', $path, $cdnMatch)) {
                    return $this->response(404, ['error'=>'not_found']);
                }
                $objectRoot = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
                if ($objectRoot === '') {
                    return $this->response(503, ['error'=>'cdn_storage_unavailable']);
                }
                $delivery = new CdnArtifactDeliveryService($this->db, new ContentAddressedFilesystemStore($objectRoot, true));
                return $delivery->serve($cdnMatch[1], $cdnMatch[2], $cdnMatch[3], $method, $headers);
            }
            if (preg_match('#^/fonts/google/([A-Za-z0-9%._+-]{1,500})/([a-f0-9]{64})\\.css$#D', $path, $fontCssMatch)) {
                $objectRoot = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
                if ($objectRoot === '') {
                    return $this->response(503, ['error'=>'cdn_storage_unavailable']);
                }
                $cssDelivery = new GoogleFontsCssDeliveryService($this->db, new ContentAddressedFilesystemStore($objectRoot, true));
                return $cssDelivery->serve($fontCssMatch[1], $fontCssMatch[2], $method, $headers);
            }
            if (str_starts_with($path, '/fonts/google/')) {
                if (preg_match('#^/fonts/google/([^/]+)/([a-f0-9]{64})\\.css$#iD', $path, $fontCssMatch)) {
                    $objectRoot = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
                    if ($objectRoot === '') return $this->response(503, ['error'=>'cdn_storage_unavailable']);
                    $stylesheet = new GoogleFontsStylesheetDeliveryService(
                        $this->db,
                        new ContentAddressedFilesystemStore($objectRoot, true)
                    );
                    return $stylesheet->serve($fontCssMatch[1], $fontCssMatch[2], $method, $headers);
                }
                if (!preg_match('#^/fonts/google/([A-Za-z0-9%._+-]{1,500})/(v[0-9]{1,12})/([^/]{1,300})$#D', $path, $fontMatch)) {
                    return $this->response(404, ['error'=>'not_found']);
                }
                $objectRoot = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
                if ($objectRoot === '') {
                    return $this->response(503, ['error'=>'cdn_storage_unavailable']);
                }
                $delivery = new CdnArtifactDeliveryService($this->db, new ContentAddressedFilesystemStore($objectRoot, true));
                return $delivery->serve($fontMatch[1], $fontMatch[2], $fontMatch[3], $method, $headers, 'google-fonts');
            }
            $operatorRoute = str_starts_with($path, '/v1/operator/');
            $workerRoute = str_starts_with($path, '/v1/worker/');
            if (!$operatorRoute && !$workerRoute && !$this->authorized($headers)) {
                return $this->response(401, ['error' => 'unauthorized']);
            }

            if ($method === 'GET' && preg_match('#^/v1/tenants/([A-Za-z0-9_-]{1,64})/site-claims$#D', $path, $match)) {
                return $this->siteClaims->list($match[1]);
            }
            if ($method === 'POST' && preg_match('#^/v1/tenants/([A-Za-z0-9_-]{1,64})/site-claims$#D', $path, $match)) {
                return $this->siteClaims->create($match[1], $rawBody);
            }
            if ($method === 'POST' && preg_match('#^/v1/tenants/([A-Za-z0-9_-]{1,64})/site-claims/([0-9a-f-]{36})/verify$#iD', $path, $match)) {
                return $this->siteClaims->verify($match[1], $match[2]);
            }
            if ($method === 'GET' && preg_match('#^/v1/tenants/([A-Za-z0-9_-]{1,64})/site-claims/([0-9a-f-]{36})$#iD', $path, $match)) {
                return $this->siteClaims->get($match[1], $match[2]);
            }
            if ($method === 'GET' && $path === '/v1/operator/sources/review-queue') {
                return (new SourceReviewService($this->db))->queue($headers);
            }
            if ($method === 'GET' && $path === '/v1/operator/npm/package-files/review-queue') {
                $objectRoot = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
                if ($objectRoot === '') return $this->response(503, ['error'=>'cdn_storage_unavailable']);
                $review = new NpmPackageFileReviewService($this->db, new ContentAddressedFilesystemStore($objectRoot, true));
                return $review->reviewQueue($query, $headers);
            }
            if ($method === 'POST' && preg_match('#^/v1/operator/npm/package-files/([0-9a-f-]{36})/decision$#iD', $path, $match)) {
                $objectRoot = getenv('RESILIENCE_OBJECT_STORE_ROOT') ?: '';
                if ($objectRoot === '') return $this->response(503, ['error'=>'cdn_storage_unavailable']);
                $review = new NpmPackageFileReviewService($this->db, new ContentAddressedFilesystemStore($objectRoot, true));
                return $review->decide($match[1], $rawBody, $headers);
            }
            if ($method === 'GET' && $path === '/v1/operator/cdn/review-queue') {
                return (new CdnArtifactReviewService($this->db))->reviewQueue($headers);
            }
            if ($method === 'POST' && preg_match('#^/v1/operator/cdn/artifacts/([0-9a-f-]{36})/decision$#iD', $path, $match)) {
                return (new CdnArtifactReviewService($this->db))->decide($match[1], $rawBody, $headers);
            }
            if ($method === 'POST' && $path === '/v1/library/catalog-items') {
                return (new LibraryCatalogService($this->db))->ingest($rawBody);
            }
            if ($method === 'GET' && $path === '/v1/operator/library/review-queue') {
                return (new LibraryCatalogService($this->db))->reviewQueue($headers);
            }
            if ($method === 'POST' && preg_match('#^/v1/operator/library/catalog-items/([0-9a-f-]{36})/decision$#iD', $path, $match)) {
                return (new LibraryCatalogService($this->db))->decide($match[1], $rawBody, $headers);
            }
            if ($method === 'POST' && preg_match('#^/v1/operator/sources/([0-9a-f-]{36})/decision$#iD', $path, $match)) {
                return (new SourceReviewService($this->db))->decide($match[1], $rawBody, $headers);
            }
            if ($method === 'POST' && preg_match('#^/v1/operator/sources/([0-9a-f-]{36})/robots-policy$#iD', $path, $match)) {
                return (new RobotsPolicyIngestionService($this->db))->ingest($match[1], $rawBody, $headers);
            }
            if ($workerRoute) {
                $worker = new CaptureLeaseService($this->db);
                if ($method === 'POST' && $path === '/v1/worker/captures/claim') {
                    return $worker->claim($headers, $rawBody);
                }
                if ($method === 'POST' && preg_match('#^/v1/worker/captures/([0-9a-f-]{36})/complete$#iD', $path, $match)) {
                    return $worker->complete($match[1], $headers, $rawBody);
                }
                if ($method === 'POST' && preg_match('#^/v1/worker/captures/([0-9a-f-]{36})/fail$#iD', $path, $match)) {
                    return $worker->fail($match[1], $headers, $rawBody);
                }
            }
            if ($method === 'POST' && $path === '/v1/sources') {
                return $this->registerSource($rawBody);
            }
            if ($method === 'GET' && $path === '/v1/sources') {
                $stmt = $this->db->query('SELECT id, host, status, rights_basis, policy_version, created_at FROM resilience_sources ORDER BY created_at DESC LIMIT 100');
                return $this->response(200, ['data' => $stmt->fetchAll()]);
            }
            if ($method === 'POST' && $path === '/v1/captures') {
                return $this->createCapture($rawBody);
            }
            if ($method === 'GET' && preg_match('#^/v1/tenants/([A-Za-z0-9_-]{1,64})/captures/([0-9a-f-]{36})$#iD', $path, $match)) {
                return $this->getCapture($match[2], $match[1]);
            }
            if ($method === 'GET' && preg_match('#^/v1/captures/([0-9a-f-]{36})$#iD', $path, $match)) {
                return $this->getCapture($match[1], null);
            }
            return $this->response(404, ['error' => 'not_found']);
        } catch (Throwable $e) {
            error_log('Resilience control-plane error: ' . $e->getMessage());
            return $this->response(500, ['error' => 'internal_error']);
        }
    }

    private function authorized(array $headers): bool
    {
        $expected = getenv('RESILIENCE_SERVICE_TOKEN') ?: '';
        $authorization = $headers['authorization'] ?? $headers['Authorization'] ?? '';
        if (strlen($expected) < 32 || !preg_match('/^Bearer ([A-Za-z0-9._~+\/-]{32,512})$/D', $authorization, $m)) {
            return false;
        }
        return hash_equals(hash('sha256', $expected), hash('sha256', $m[1]));
    }

    private function getCapture(string $captureId, ?string $tenantId): array
    {
        $sql = 'SELECT c.id, c.source_id AS "sourceId", c.status, c.path, c.created_at AS "createdAt", c.completed_at AS "completedAt", c.sha256 FROM resilience_captures c INNER JOIN resilience_sources s ON s.id = c.source_id WHERE c.id = :id';
        $params = ['id' => $captureId];
        if ($tenantId === null) {
            $sql .= ' AND s.tenant_id IS NULL';
        } else {
            $sql .= ' AND s.tenant_id = :tenant';
            $params['tenant'] = $tenantId;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $capture = $stmt->fetch();
        return $capture ? $this->response(200, $capture) : $this->response(404, ['error' => 'not_found']);
    }

    private function registerSource(string $rawBody): array
    {
        $data = $this->jsonObject($rawBody);
        if (!$data || array_diff(array_keys($data), ['host', 'policyVersion', 'rightsBasis', 'robotsRequired', 'maxRequestsPerMinute', 'retentionDays'])) {
            return $this->response(422, ['error' => 'invalid_source']);
        }
        $host = strtolower(trim((string) ($data['host'] ?? '')));
        $policy = trim((string) ($data['policyVersion'] ?? ''));
        $rights = (string) ($data['rightsBasis'] ?? '');
        if (!self::validHost($host) || $policy === '' || strlen($policy) > 64 ||
            !in_array($rights, ['public_access_policy', 'open_license', 'explicit_authorization'], true) ||
            (array_key_exists('robotsRequired', $data) && !is_bool($data['robotsRequired']))) {
            return $this->response(422, ['error' => 'invalid_source']);
        }
        $rate = filter_var($data['maxRequestsPerMinute'] ?? 5, FILTER_VALIDATE_INT);
        $retention = filter_var($data['retentionDays'] ?? 365, FILTER_VALIDATE_INT);
        if ($rate === false || $rate < 1 || $rate > 30 || $retention === false || $retention < 1 || $retention > 3650) {
            return $this->response(422, ['error' => 'invalid_limits']);
        }
        $id = self::uuid();
        $created = gmdate('c');
        try {
            $stmt = $this->db->prepare('INSERT INTO resilience_sources (id, host, status, rights_basis, policy_version, robots_required, max_requests_per_minute, retention_days, created_at) VALUES (:id,:host,:status,:rights,:policy,:robots,:rate,:retention,:created)');
            $stmt->execute(['id'=>$id,'host'=>$host,'status'=>'pending_review','rights'=>$rights,'policy'=>$policy,'robots'=>!array_key_exists('robotsRequired',$data) || $data['robotsRequired'] ? 1 : 0,'rate'=>$rate,'retention'=>$retention,'created'=>$created]);
        } catch (\PDOException $e) {
            if ((string) $e->getCode() === '23000' || str_contains(strtolower($e->getMessage()), 'unique')) {
                return $this->response(409, ['error' => 'source_exists']);
            }
            throw $e;
        }
        return $this->response(201, ['id'=>$id,'host'=>$host,'status'=>'pending_review','createdAt'=>$created]);
    }

    private function createCapture(string $rawBody): array
    {
        $data = $this->jsonObject($rawBody);
        if (!$data || array_diff(array_keys($data), ['sourceId', 'path', 'idempotencyKey', 'tenantId'])) {
            return $this->response(422, ['error' => 'invalid_capture']);
        }
        $sourceId = (string) ($data['sourceId'] ?? '');
        $path = (string) ($data['path'] ?? '');
        $key = (string) ($data['idempotencyKey'] ?? '');
        $tenantId = isset($data['tenantId']) ? (string) $data['tenantId'] : null;
        if (!preg_match('/^[0-9a-f-]{36}$/iD', $sourceId) || !self::validRelativePath($path) ||
            !preg_match('/^[A-Za-z0-9._:-]{16,128}$/D', $key) ||
            ($tenantId !== null && !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $tenantId))) {
            return $this->response(422, ['error' => 'invalid_capture']);
        }
        $source = $this->db->prepare('SELECT id, status, tenant_id FROM resilience_sources WHERE id = :id');
        $source->execute(['id' => $sourceId]);
        $sourceRow = $source->fetch();
        if (!$sourceRow) {
            return $this->response(404, ['error' => 'source_not_found']);
        }
        if ($sourceRow['status'] !== 'active') {
            return $this->response(422, ['error' => 'source_not_approved']);
        }
        if (($sourceRow['tenant_id'] !== null && $sourceRow['tenant_id'] !== $tenantId) ||
            ($sourceRow['tenant_id'] === null && $tenantId !== null)) {
            return $this->response(404, ['error' => 'source_not_found']);
        }
        $existing = $this->db->prepare('SELECT id, source_id, path FROM resilience_captures WHERE idempotency_key = :key');
        $existing->execute(['key' => $key]);
        $prior = $existing->fetch();
        if ($prior) {
            if ($prior['source_id'] !== $sourceId || $prior['path'] !== $path) {
                return $this->response(409, ['error' => 'idempotency_conflict']);
            }
            return $this->response(202, ['id'=>$prior['id'],'status'=>'queued']);
        }
        $id = self::uuid();
        $created = gmdate('c');
        $insert = $this->db->prepare('INSERT INTO resilience_captures (id, source_id, path, idempotency_key, status, created_at) VALUES (:id,:source,:path,:key,:status,:created)');
        try {
            $insert->execute(['id'=>$id,'source'=>$sourceId,'path'=>$path,'key'=>$key,'status'=>'queued','created'=>$created]);
        } catch (\PDOException $e) {
            $existing->execute(['key' => $key]);
            $raced = $existing->fetch();
            if ($raced) {
                if ($raced['source_id'] === $sourceId && $raced['path'] === $path) {
                    return $this->response(202, ['id'=>$raced['id'],'status'=>'queued']);
                }
                return $this->response(409, ['error' => 'idempotency_conflict']);
            }
            throw $e;
        }
        return $this->response(202, ['id'=>$id,'status'=>'queued']);
    }

    private function jsonObject(string $raw): ?array
    {
        try {
            $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            return is_array($data) && !array_is_list($data) ? $data : null;
        } catch (\JsonException) {
            return null;
        }
    }

    public static function validHost(string $host): bool
    {
        if ($host === '' || strlen($host) > 253 || filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }
        return (bool) preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $host);
    }

    public static function validRelativePath(string $path): bool
    {
        if ($path === '' || strlen($path) > 2048 || $path[0] !== '/' || str_starts_with($path, '//') ||
            str_contains($path, '\\') || preg_match('/[\x00-\x1F\x7F]/', $path) || preg_match('/%(?:2f|5c|25)/i', $path)) {
            return false;
        }
        $decoded = rawurldecode($path);
        foreach (explode('/', parse_url($decoded, PHP_URL_PATH) ?: '') as $segment) {
            if ($segment === '..' || $segment === '.') {
                return false;
            }
        }
        return true;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
    }

    private function response(int $status, array $body): array
    {
        return ['status'=>$status,'body'=>$body];
    }
}
