<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;

final class SourceReviewService
{
    public function __construct(private PDO $db) {}

    /** @return array{status:int,body:array<string,mixed>} */
    public function queue(array $headers): array
    {
        if (!$this->authorized($headers)) {
            return ['status'=>401, 'body'=>['error'=>'operator_unauthorized']];
        }
        $stmt = $this->db->query(
            "SELECT id, host, tenant_id AS tenantId, rights_basis AS rightsBasis,
                    policy_version AS policyVersion, robots_required AS robotsRequired,
                    max_requests_per_minute AS maxRequestsPerMinute,
                    retention_days AS retentionDays, created_at AS createdAt
             FROM resilience_sources WHERE status = 'pending_review'
             ORDER BY created_at ASC LIMIT 100"
        );
        return ['status'=>200, 'body'=>['data'=>$stmt->fetchAll()]];
    }

    /** @return array{status:int,body:array<string,mixed>} */
    public function decide(string $sourceId, string $rawBody, array $headers): array
    {
        if (!$this->authorized($headers)) {
            return ['status'=>401, 'body'=>['error'=>'operator_unauthorized']];
        }
        $authorization = $headers['authorization'] ?? $headers['Authorization'] ?? '';
        preg_match('/^Bearer (.+)$/D', $authorization, $credential);
        $operatorId = 'credential-' . substr(hash('sha256', $credential[1]), 0, 16);
        try {
            $data = json_decode($rawBody, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }
        if (!is_array($data) || array_is_list($data) ||
            array_diff(array_keys($data), ['action','reason']) ||
            !is_string($data['action'] ?? null) || !is_string($data['reason'] ?? null)) {
            return ['status'=>422, 'body'=>['error'=>'invalid_review_decision']];
        }
        $action = $data['action'];
        $reason = trim($data['reason']);
        if (strlen($reason) < 10 || strlen($reason) > 500) {
            return ['status'=>422, 'body'=>['error'=>'invalid_review_reason']];
        }
        $transitions = [
            'approve'=>['pending_review','active'],
            'reject'=>['pending_review','rejected'],
            'pause'=>['active','paused'],
            'resume'=>['paused','active'],
        ];
        if (!isset($transitions[$action])) {
            return ['status'=>422, 'body'=>['error'=>'unsupported_review_action']];
        }
        [$from, $to] = $transitions[$action];
        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare('SELECT id, status FROM resilience_sources WHERE id = :id');
            $find->execute(['id'=>$sourceId]);
            $source = $find->fetch();
            if (!$source) {
                $this->db->rollBack();
                return ['status'=>404, 'body'=>['error'=>'source_not_found']];
            }
            if ($source['status'] !== $from) {
                $this->db->rollBack();
                return ['status'=>409, 'body'=>['error'=>'invalid_source_state','currentStatus'=>$source['status']]];
            }
            $now = gmdate('c');
            $update = $this->db->prepare('UPDATE resilience_sources SET status = :to WHERE id = :id AND status = :from');
            $update->execute(['to'=>$to,'id'=>$sourceId,'from'=>$from]);
            if ($update->rowCount() !== 1) {
                $this->db->rollBack();
                return ['status'=>409, 'body'=>['error'=>'source_state_changed']];
            }
            $audit = $this->db->prepare(
                'INSERT INTO resilience_source_review_events
                 (source_id, from_status, to_status, action, reason, operator_id, created_at)
                 VALUES (:source,:from,:to,:action,:reason,:operator,:created)'
            );
            $audit->execute([
                'source'=>$sourceId,'from'=>$from,'to'=>$to,'action'=>$action,
                'reason'=>$reason,'operator'=>$operatorId,'created'=>$now,
            ]);
            $eventId = (int) $this->db->lastInsertId();
            $this->db->commit();
            return ['status'=>200, 'body'=>[
                'sourceId'=>$sourceId,'status'=>$to,'eventId'=>$eventId,
                'operatorId'=>$operatorId,'reviewedAt'=>$now,
            ]];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            throw $e;
        }
    }

    private function authorized(array $headers): bool
    {
        $expected = getenv('RESILIENCE_OPERATOR_TOKEN') ?: '';
        $authorization = $headers['authorization'] ?? $headers['Authorization'] ?? '';
        if (strlen($expected) < 32 ||
            !preg_match('/^Bearer ([A-Za-z0-9._~+\\/-]{32,512})$/D', $authorization, $match)) {
            return false;
        }
        $serviceToken = getenv('RESILIENCE_SERVICE_TOKEN') ?: '';
        if ($serviceToken !== '' && hash_equals(hash('sha256', $expected), hash('sha256', $serviceToken))) {
            return false;
        }
        return hash_equals(hash('sha256', $expected), hash('sha256', $match[1]));
    }
}
