<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;
use Throwable;

final class CdnArtifactIngestionQueueService
{
    private PDO $db;
    private int $maxAttempts;
    private int $leaseSeconds;

    public function __construct(PDO $db, int $maxAttempts = 5, int $leaseSeconds = 300)
    {
        if ($maxAttempts < 1 || $maxAttempts > 10 || $leaseSeconds < 30 || $leaseSeconds > 1800) {
            throw new RuntimeException('Invalid CDN ingestion queue retry or lease limits.');
        }
        $this->db = $db;
        $this->maxAttempts = $maxAttempts;
        $this->leaseSeconds = $leaseSeconds;
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    /** @return array{id:string,artifact_id:string,lease_token:string,attempts:int}|null */
    public function claim(string $owner): ?array
    {
        if (!preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $owner)) {
            throw new RuntimeException('Invalid CDN ingestion worker identity.');
        }
        $now = gmdate('c');
        $this->db->prepare(
            "UPDATE resilience_cdn_ingestion_jobs
             SET status='cancelled',lease_until=NULL,lease_token=NULL,lease_owner=NULL,
                 last_error_code='artifact_no_longer_eligible',updated_at=:updated
             WHERE status='processing' AND lease_until<=:now AND EXISTS (
                 SELECT 1 FROM resilience_cdn_artifacts a
                 WHERE a.id=resilience_cdn_ingestion_jobs.artifact_id
                   AND (a.state!='eligible_pending_ingestion' OR a.redistribution_status!='approved')
             )"
        )->execute(['updated'=>$now,'now'=>$now]);

        $this->db->prepare(
            "UPDATE resilience_cdn_ingestion_jobs
             SET status='failed',lease_until=NULL,lease_token=NULL,lease_owner=NULL,
                 last_error_code='lease_expired_max_attempts',updated_at=:updated
             WHERE status='processing' AND lease_until<=:now AND attempts>=:max_attempts"
        )->execute(['updated'=>$now,'now'=>$now,'max_attempts'=>$this->maxAttempts]);

        $this->db->prepare(
            "UPDATE resilience_cdn_ingestion_jobs
             SET status='cancelled',lease_until=NULL,lease_token=NULL,lease_owner=NULL,
                 last_error_code='artifact_no_longer_eligible',updated_at=:updated
             WHERE status='pending' AND EXISTS (
                 SELECT 1 FROM resilience_cdn_artifacts a
                 WHERE a.id=resilience_cdn_ingestion_jobs.artifact_id
                   AND (a.state!='eligible_pending_ingestion' OR a.redistribution_status!='approved')
             )"
        )->execute(['updated'=>$now]);

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "SELECT j.id,j.artifact_id,j.attempts
                 FROM resilience_cdn_ingestion_jobs j
                 JOIN resilience_cdn_artifacts a ON a.id=j.artifact_id
                 JOIN resilience_cdn_providers p ON p.provider_id=a.provider_id
                 WHERE a.provider_id IN ('cdnjs','jsdelivr') AND a.state='eligible_pending_ingestion'
                   AND a.redistribution_status='approved' AND a.license_evidence_uri IS NOT NULL
                   AND p.enabled=1 AND j.attempts<:max_attempts
                   AND ((j.status='pending' AND j.available_at<=:now)
                     OR (j.status='processing' AND j.lease_until<=:now))
                 ORDER BY j.available_at ASC,j.created_at ASC,j.id ASC LIMIT 1"
            );
            $stmt->execute(['max_attempts'=>$this->maxAttempts,'now'=>$now]);
            $job = $stmt->fetch();
            if (!$job) {
                $this->db->commit();
                return null;
            }
            $token = bin2hex(random_bytes(32));
            $leaseUntil = gmdate('c', time() + $this->leaseSeconds);
            $update = $this->db->prepare(
                "UPDATE resilience_cdn_ingestion_jobs
                 SET status='processing',attempts=attempts+1,lease_until=:lease,
                     lease_token=:token,lease_owner=:owner,updated_at=:updated
                 WHERE id=:id AND attempts=:attempts
                   AND ((status='pending' AND available_at<=:now)
                     OR (status='processing' AND lease_until<=:now))"
            );
            $update->execute([
                'lease'=>$leaseUntil,'token'=>$token,'owner'=>$owner,'updated'=>$now,
                'id'=>$job['id'],'attempts'=>$job['attempts'],'now'=>$now,
            ]);
            if ($update->rowCount() !== 1) {
                $this->db->rollBack();
                return null;
            }
            $this->db->commit();
            return [
                'id'=>(string)$job['id'],'artifact_id'=>(string)$job['artifact_id'],
                'lease_token'=>$token,'attempts'=>(int)$job['attempts']+1,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function complete(string $jobId, string $leaseToken): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE resilience_cdn_ingestion_jobs
             SET status='done',lease_until=NULL,lease_token=NULL,lease_owner=NULL,
                 last_error_code=NULL,updated_at=:updated
             WHERE id=:id AND status='processing' AND lease_token=:token"
        );
        $stmt->execute(['updated'=>gmdate('c'),'id'=>$jobId,'token'=>$leaseToken]);
        return $stmt->rowCount() === 1;
    }

    /** @return array{status:string,available_at:?string,attempts:int} */
    public function fail(string $jobId, string $leaseToken, string $errorCode = 'ingestion_failed'): array
    {
        if (!in_array($errorCode,['network_error','scanner_unavailable','storage_error','ingestion_failed'],true)) {
            $errorCode = 'ingestion_failed';
        }
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "SELECT j.id,j.artifact_id,j.attempts,a.state,a.redistribution_status,p.enabled
                 FROM resilience_cdn_ingestion_jobs j
                 JOIN resilience_cdn_artifacts a ON a.id=j.artifact_id
                 JOIN resilience_cdn_providers p ON p.provider_id=a.provider_id
                 WHERE j.id=:id AND j.status='processing' AND j.lease_token=:token"
            );
            $stmt->execute(['id'=>$jobId,'token'=>$leaseToken]);
            $row = $stmt->fetch();
            if (!$row) {
                $this->db->rollBack();
                return ['status'=>'lease_lost','available_at'=>null,'attempts'=>0];
            }
            $attempts = (int)$row['attempts'];
            $eligible = $row['state']==='eligible_pending_ingestion' &&
                $row['redistribution_status']==='approved' && (int)$row['enabled']===1;
            if (!$eligible) {
                $status = 'cancelled';
                $availableAt = null;
            } elseif ($attempts >= $this->maxAttempts) {
                $status = 'failed';
                $availableAt = null;
            } else {
                $status = 'pending';
                $delay = min(21600, 30 * (2 ** max(0,$attempts-1)));
                $availableAt = gmdate('c', time() + $delay);
            }
            $update = $this->db->prepare(
                'UPDATE resilience_cdn_ingestion_jobs
                 SET status=:status,available_at=COALESCE(:available,available_at),
                     lease_until=NULL,lease_token=NULL,lease_owner=NULL,
                     last_error_code=:error,updated_at=:updated
                 WHERE id=:id AND status=\'processing\' AND lease_token=:token'
            );
            $update->execute([
                'status'=>$status,'available'=>$availableAt,'error'=>$errorCode,
                'updated'=>gmdate('c'),'id'=>$jobId,'token'=>$leaseToken,
            ]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('CDN ingestion lease changed during failure handling.');
            }
            $this->db->commit();
            return ['status'=>$status,'available_at'=>$availableAt,'attempts'=>$attempts];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }
}
