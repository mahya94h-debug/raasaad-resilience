<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use Throwable;

final class CdnArtifactIngestionWorker
{
    public function __construct(
        private CdnArtifactIngestionQueueService $queue,
        private $ingest,
        private string $owner
    ) {
        if (!preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $owner) || !is_callable($ingest)) {
            throw new \InvalidArgumentException('Invalid CDN ingestion worker configuration.');
        }
    }

    /** @return array{status:string,job_id:?string,artifact_id:?string,attempts?:int,retry_status?:string} */
    public function runOnce(): array
    {
        $job = $this->queue->claim($this->owner);
        if ($job === null) {
            return ['status'=>'empty','job_id'=>null,'artifact_id'=>null];
        }
        try {
            ($this->ingest)($job['artifact_id']);
            if (!$this->queue->complete($job['id'],$job['lease_token'])) {
                return [
                    'status'=>'lease_lost_after_ingestion','job_id'=>$job['id'],
                    'artifact_id'=>$job['artifact_id'],'attempts'=>$job['attempts'],
                ];
            }
            return [
                'status'=>'stored','job_id'=>$job['id'],'artifact_id'=>$job['artifact_id'],
                'attempts'=>$job['attempts'],
            ];
        } catch (Throwable $e) {
            $retry = $this->queue->fail($job['id'],$job['lease_token'],'ingestion_failed');
            error_log('RaaSaaD CDN ingestion job failed: ' . $e->getMessage());
            return [
                'status'=>'failed','job_id'=>$job['id'],'artifact_id'=>$job['artifact_id'],
                'attempts'=>$job['attempts'],'retry_status'=>$retry['status'],
            ];
        }
    }
}
