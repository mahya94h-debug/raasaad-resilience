<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;

final class RobotsPolicyIngestionService
{
    private const MAX_ROBOTS_BYTES = 12000;
    private const USER_AGENT = 'raasaad-crawler';

    public function __construct(private PDO $db) {}

    /** @return array{status:int,body:array<string,mixed>} */
    public function ingest(string $sourceId, string $rawBody, array $headers): array
    {
        if (!$this->authorized($headers)) {
            return $this->response(401, ['error'=>'operator_unauthorized']);
        }
        try {
            $data = json_decode($rawBody, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }
        if (!$data instanceof \stdClass ||
            array_diff(array_keys(get_object_vars($data)), ['robotsTxt','fetchStatus']) ||
            !is_string($data->fetchStatus ?? null)) {
            return $this->response(422, ['error'=>'invalid_robots_policy_payload']);
        }

        $fetchStatus = $data->fetchStatus;
        if ($fetchStatus === 'available') {
            if (!is_string($data->robotsTxt ?? null) || strlen($data->robotsTxt) > self::MAX_ROBOTS_BYTES) {
                return $this->response(422, ['error'=>'invalid_robots_document']);
            }
            $source = $this->db->prepare('SELECT id FROM resilience_sources WHERE id = :id');
            $source->execute(['id'=>$sourceId]);
            if (!$source->fetch()) {
                return $this->response(404, ['error'=>'source_not_found']);
            }
            $policy = new RobotsPolicy($data->robotsTxt, self::USER_AGENT);
            $delay = $policy->crawlDelaySeconds() ?? 0.0;
            $digest = hash('sha256', $data->robotsTxt);
        } elseif ($fetchStatus === 'unavailable') {
            if (isset($data->robotsTxt)) {
                return $this->response(422, ['error'=>'robots_document_not_allowed_on_failure']);
            }
            $source = $this->db->prepare('SELECT id FROM resilience_sources WHERE id = :id');
            $source->execute(['id'=>$sourceId]);
            if (!$source->fetch()) {
                return $this->response(404, ['error'=>'source_not_found']);
            }
            $delay = 0.0;
            $digest = null;
        } else {
            return $this->response(422, ['error'=>'invalid_fetch_status']);
        }

        $checkedAt = gmdate('Y-m-d\\TH:i:s\\Z');
        $nextRefreshAt = gmdate('Y-m-d\\TH:i:s\\Z', time() + ($fetchStatus === 'available' ? 86400 : 3600));
        $update = $this->db->prepare(
            'UPDATE resilience_sources
             SET robots_policy_status = :status, robots_policy_sha256 = :digest,
                 robots_checked_at = :checked, robots_next_refresh_at = :next_refresh,
                 robots_crawl_delay_seconds = :delay, robots_policy_content = :content
             WHERE id = :id'
        );
        $update->execute([
            'status'=>$fetchStatus, 'digest'=>$digest, 'checked'=>$checkedAt, 'next_refresh'=>$nextRefreshAt,
            'delay'=>$delay, 'content'=>$fetchStatus === 'available' ? $data->robotsTxt : null, 'id'=>$sourceId,
        ]);
        return $this->response(200, [
            'sourceId'=>$sourceId, 'robotsPolicyStatus'=>$fetchStatus,
            'crawlDelaySeconds'=>$delay, 'sha256'=>$digest, 'checkedAt'=>$checkedAt,
        ]);
    }

    private function authorized(array $headers): bool
    {
        $expected = getenv('RESILIENCE_OPERATOR_TOKEN') ?: '';
        $authorization = $headers['authorization'] ?? $headers['Authorization'] ?? '';
        if (strlen($expected) < 32 ||
            !preg_match('/^Bearer ([A-Za-z0-9._~+\\/-]{32,512})$/D', $authorization, $match)) {
            return false;
        }
        $service = getenv('RESILIENCE_SERVICE_TOKEN') ?: '';
        $worker = getenv('RESILIENCE_WORKER_TOKEN') ?: '';
        $provided = hash('sha256', $match[1]);
        if (($service !== '' && hash_equals(hash('sha256', $service), $provided)) ||
            ($worker !== '' && hash_equals(hash('sha256', $worker), $provided))) {
            return false;
        }
        return hash_equals(hash('sha256', $expected), $provided);
    }

    private function response(int $status, array $body): array
    {
        return ['status'=>$status, 'body'=>$body];
    }
}
