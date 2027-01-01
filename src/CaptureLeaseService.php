<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;

final class CaptureLeaseService
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(private PDO $db) {}

    public function claim(array $headers, string $rawBody): array
    {
        if (!$this->authorized($headers)) {
            return $this->response(401, ['error'=>'worker_unauthorized']);
        }
        $data = $this->jsonObject($rawBody);
        if ($data === null || array_diff(array_keys($data), ['leaseSeconds'])) {
            return $this->response(422, ['error'=>'invalid_claim_request']);
        }
        $leaseSeconds = filter_var($data['leaseSeconds'] ?? 300, FILTER_VALIDATE_INT);
        if ($leaseSeconds === false || $leaseSeconds < 30 || $leaseSeconds > 900) {
            return $this->response(422, ['error'=>'invalid_lease_duration']);
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $expires = gmdate('Y-m-d\TH:i:s\Z', time() + $leaseSeconds);
        $this->db->beginTransaction();
        try {
            $terminalize = $this->db->prepare(
                "UPDATE resilience_captures
                 SET status = 'failed', completed_at = :now,
                     lease_token_hash = NULL, lease_expires_at = NULL,
                     last_error_code = 'lease_expired_max_attempts'
                 WHERE status = 'fetching' AND lease_expires_at <= :now
                   AND attempt_count >= :max_attempts"
            );
            $terminalize->execute(['now'=>$now,'max_attempts'=>self::MAX_ATTEMPTS]);

            $candidate = $this->db->prepare(
                "SELECT c.id, c.source_id, c.path, c.attempt_count, s.host, s.tenant_id, s.max_requests_per_minute, s.robots_crawl_delay_seconds,
                        s.robots_required, s.robots_policy_content
                 FROM resilience_captures c
                 INNER JOIN resilience_sources s ON s.id = c.source_id
                 WHERE s.status = 'active'
                   AND (s.robots_required = 0 OR (s.robots_policy_status = 'available' AND s.robots_policy_content IS NOT NULL))
                   AND (s.next_request_at IS NULL OR s.next_request_at <= :now)
                   AND (c.status = 'queued' OR (c.status = 'fetching' AND c.lease_expires_at <= :now))
                   AND c.attempt_count < :max_attempts
                 ORDER BY c.created_at ASC, c.id ASC LIMIT 100"
            );
            $candidate->execute(['now'=>$now, 'max_attempts'=>self::MAX_ATTEMPTS]);
            $jobs = $candidate->fetchAll();
            $job = null;
            foreach ($jobs as $candidateJob) {
                if ((int) $candidateJob['robots_required'] === 1) {
                    $robots = new RobotsPolicy((string) $candidateJob['robots_policy_content'], 'RaaSaaD-Crawler/1.0');
                    if (!$robots->allows((string) $candidateJob['path'])) {
                        $reject = $this->db->prepare(
                            "UPDATE resilience_captures
                             SET status = 'rejected', completed_at = :now,
                                 lease_token_hash = NULL, lease_expires_at = NULL,
                                 last_error_code = 'robots_disallowed'
                             WHERE id = :id AND status IN ('queued','fetching')"
                        );
                        $reject->execute(['now'=>$now, 'id'=>$candidateJob['id']]);
                        continue;
                    }
                }
                $job = $candidateJob;
                break;
            }
            if (!$job) {
                $this->db->commit();
                return $this->response(204, ['status'=>'empty']);
            }

            $leaseToken = bin2hex(random_bytes(32));
            $leaseHash = hash('sha256', $leaseToken);
            $update = $this->db->prepare(
                "UPDATE resilience_captures
                 SET status = 'fetching', lease_token_hash = :lease_hash,
                     lease_expires_at = :expires, attempt_count = attempt_count + 1,
                     last_error_code = NULL
                 WHERE id = :id
                   AND attempt_count < :max_attempts
                   AND (status = 'queued' OR (status = 'fetching' AND lease_expires_at <= :now))
                   AND EXISTS (SELECT 1 FROM resilience_sources s
                               WHERE s.id = resilience_captures.source_id AND s.status = 'active'
                                 AND (s.robots_required = 0 OR s.robots_policy_status = 'available'))"
            );
            $update->execute([
                'lease_hash'=>$leaseHash, 'expires'=>$expires, 'id'=>$job['id'],
                'max_attempts'=>self::MAX_ATTEMPTS, 'now'=>$now,
            ]);
            if ($update->rowCount() !== 1) {
                $this->db->rollBack();
                return $this->response(409, ['error'=>'claim_race_retry']);
            }
            $sourceInterval = 60 / max(1, (int) $job['max_requests_per_minute']);
            $robotsDelay = max(0.0, (float) ($job['robots_crawl_delay_seconds'] ?? 0));
            $interval = (int) ceil(max($sourceInterval, $robotsDelay));
            $nextAllowed = gmdate('Y-m-d\\TH:i:s\\Z', time() + $interval);
            $reserve = $this->db->prepare(
                "UPDATE resilience_sources SET next_request_at = :next_allowed
                 WHERE id = :source AND status = 'active'
                   AND (next_request_at IS NULL OR next_request_at <= :now)"
            );
            $reserve->execute(['next_allowed'=>$nextAllowed,'source'=>$job['source_id'],'now'=>$now]);
            if ($reserve->rowCount() !== 1) {
                $this->db->rollBack();
                return $this->response(409, ['error'=>'source_rate_slot_race_retry']);
            }
            $this->db->commit();
            return $this->response(200, [
                'id'=>$job['id'], 'sourceId'=>$job['source_id'], 'host'=>$job['host'],
                'path'=>$job['path'], 'tenantId'=>$job['tenant_id'], 'attempt'=>(int)$job['attempt_count'] + 1,
                'leaseToken'=>$leaseToken, 'leaseExpiresAt'=>$expires,
            ]);
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            if ($e instanceof \PDOException && str_contains(strtolower($e->getMessage()), 'locked')) {
                return $this->response(409, ['error'=>'claim_race_retry']);
            }
            throw $e;
        }
    }

    public function complete(string $captureId, array $headers, string $rawBody): array
    {
        if (!$this->authorized($headers)) {
            return $this->response(401, ['error'=>'worker_unauthorized']);
        }
        $data = $this->jsonObject($rawBody);
        if ($data === null || array_diff(array_keys($data), ['leaseToken','sha256']) ||
            !is_string($data['leaseToken'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $data['leaseToken']) ||
            !is_string($data['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $data['sha256'])) {
            return $this->response(422, ['error'=>'invalid_completion']);
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $stmt = $this->db->prepare(
            "UPDATE resilience_captures
             SET status = 'stored', sha256 = :sha, completed_at = :now,
                 lease_token_hash = NULL, lease_expires_at = NULL, last_error_code = NULL
             WHERE id = :id AND status = 'fetching'
               AND lease_token_hash = :lease_hash AND lease_expires_at > :now
               AND EXISTS (SELECT 1 FROM resilience_sources s
                           WHERE s.id = resilience_captures.source_id AND s.status = 'active')"
        );
        $stmt->execute(['sha'=>$data['sha256'],'now'=>$now,'id'=>$captureId,'lease_hash'=>hash('sha256',$data['leaseToken'])]);
        if ($stmt->rowCount() !== 1) {
            return $this->response(409, ['error'=>'lease_invalid_expired_or_source_paused']);
        }
        return $this->response(200, ['id'=>$captureId,'status'=>'stored','sha256'=>$data['sha256'],'completedAt'=>$now]);
    }

    public function fail(string $captureId, array $headers, string $rawBody): array
    {
        if (!$this->authorized($headers)) {
            return $this->response(401, ['error'=>'worker_unauthorized']);
        }
        $data = $this->jsonObject($rawBody);
        if ($data === null || array_diff(array_keys($data), ['leaseToken','errorCode']) ||
            !is_string($data['leaseToken'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $data['leaseToken']) ||
            !is_string($data['errorCode'] ?? null) || !preg_match('/^[a-z][a-z0-9_]{2,63}$/D', $data['errorCode'])) {
            return $this->response(422, ['error'=>'invalid_failure']);
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $stmt = $this->db->prepare(
            "UPDATE resilience_captures
             SET status = CASE WHEN attempt_count >= :max_attempts THEN 'failed' ELSE 'queued' END,
                 lease_token_hash = NULL, lease_expires_at = NULL, last_error_code = :error,
                 completed_at = CASE WHEN attempt_count >= :max_attempts THEN :now ELSE NULL END
             WHERE id = :id AND status = 'fetching'
               AND lease_token_hash = :lease_hash AND lease_expires_at > :now
               AND EXISTS (SELECT 1 FROM resilience_sources s
                           WHERE s.id = resilience_captures.source_id AND s.status = 'active')"
        );
        $stmt->execute([
            'max_attempts'=>self::MAX_ATTEMPTS,'error'=>$data['errorCode'],'now'=>$now,
            'id'=>$captureId,'lease_hash'=>hash('sha256',$data['leaseToken']),
        ]);
        if ($stmt->rowCount() !== 1) {
            return $this->response(409, ['error'=>'lease_invalid_expired_or_source_paused']);
        }
        $read = $this->db->prepare('SELECT status, attempt_count FROM resilience_captures WHERE id = :id');
        $read->execute(['id'=>$captureId]);
        $row = $read->fetch();
        return $this->response(200, ['id'=>$captureId,'status'=>$row['status'],'attempt'=>(int)$row['attempt_count']]);
    }

    private function authorized(array $headers): bool
    {
        $expected = getenv('RESILIENCE_WORKER_TOKEN') ?: '';
        $authorization = $headers['authorization'] ?? $headers['Authorization'] ?? '';
        if (strlen($expected) < 32 ||
            !preg_match('/^Bearer ([A-Za-z0-9._~+\\/-]{32,512})$/D', $authorization, $match)) {
            return false;
        }
        $service = getenv('RESILIENCE_SERVICE_TOKEN') ?: '';
        $operator = getenv('RESILIENCE_OPERATOR_TOKEN') ?: '';
        $providedHash = hash('sha256', $match[1]);
        if (($service !== '' && hash_equals(hash('sha256',$service), $providedHash)) ||
            ($operator !== '' && hash_equals(hash('sha256',$operator), $providedHash))) {
            return false;
        }
        return hash_equals(hash('sha256',$expected), $providedHash);
    }

    private function jsonObject(string $raw): ?array
    {
        try {
            $data = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
            return $data instanceof \stdClass ? (array) $data : null;
        } catch (\JsonException) {
            return null;
        }
    }

    private function response(int $status, array $body): array
    {
        return ['status'=>$status,'body'=>$body];
    }
}
