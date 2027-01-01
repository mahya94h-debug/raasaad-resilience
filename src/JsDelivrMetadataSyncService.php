<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;
use Throwable;

final class JsDelivrMetadataSyncService
{
    private const MAX_ATTEMPTS = 5;
    private const LEASE_SECONDS = 300;
    private const MAX_PENDING_JOBS = 5000;
    private const MAX_METADATA_STORAGE_BYTES = 1073741824;

    public function __construct(private PDO $db,private JsDelivrDataConnector $connector)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
    }

    /** @return array{status:string,queued:int,processed:int,fetched:int,unsupported:int,retried:int,failed:int,cancelled:int,remaining:int,backpressure:bool} */
    public function syncBatch(int $limit=5): array
    {
        if($limit<1 || $limit>20) throw new RuntimeException('jsDelivr metadata batch must be between 1 and 20 candidates.');
        $providers=$this->db->query(
            "SELECT provider_id,enabled FROM resilience_cdn_providers WHERE provider_id IN ('npm','jsdelivr')"
        )->fetchAll();
        $enabled=[];
        foreach($providers as $provider) $enabled[$provider['provider_id']]=(int)$provider['enabled']===1;
        if(!($enabled['npm']??false) || !($enabled['jsdelivr']??false)) {
            return ['status'=>'disabled','queued'=>0,'processed'=>0,'fetched'=>0,'unsupported'=>0,'retried'=>0,'failed'=>0,'cancelled'=>0,'remaining'=>0,'backpressure'=>false];
        }

        $now=gmdate('c');
        $pendingCount=(int)$this->db->query(
            "SELECT COUNT(*) FROM resilience_jsdelivr_metadata_queue WHERE status IN ('pending','processing')"
        )->fetchColumn();
        $enqueueLimit=min($limit,max(0,self::MAX_PENDING_JOBS-$pendingCount));
        $enqueue=$this->db->prepare(
            "INSERT OR IGNORE INTO resilience_jsdelivr_metadata_queue
             (artifact_id,package_name,version,status,attempts,available_at,created_at,updated_at)
             SELECT a.id,
               CASE WHEN a.namespace='' THEN a.package_name ELSE a.namespace || '/' || a.package_name END,
               a.version,'pending',0,:available,:created,:updated
             FROM resilience_cdn_artifacts a
             WHERE a.provider_id='npm' AND a.path='package.tgz'
               AND ((a.state='discovered' AND a.redistribution_status='pending')
                 OR (a.state IN ('eligible_pending_ingestion','available_verified') AND a.redistribution_status='approved'))
               AND NOT EXISTS (SELECT 1 FROM resilience_jsdelivr_metadata_queue q WHERE q.artifact_id=a.id)
             ORDER BY a.created_at ASC,a.id ASC LIMIT :limit"
        );
        $enqueue->bindValue(':available',$now);
        $enqueue->bindValue(':created',$now);
        $enqueue->bindValue(':updated',$now);
        $enqueue->bindValue(':limit',$enqueueLimit,PDO::PARAM_INT);
        if($enqueueLimit>0) $enqueue->execute();
        $queued=$enqueueLimit>0?$enqueue->rowCount():0;

        $result=['status'=>'ok','queued'=>$queued,'processed'=>0,'fetched'=>0,'unsupported'=>0,'retried'=>0,'failed'=>0,'remaining'=>0];
        for($i=0;$i<$limit;$i++) {
            $job=$this->claim();
            if($job===null) break;
            $result['processed']++;
            try {
                $metadata=$this->connector->getNpmVersion($job['package_name'],$job['version']);
                if(!$this->complete($job,$metadata)) {
                    $result['cancelled']++;
                    continue;
                }
                $result['fetched']++;
            } catch(Throwable $e) {
                $state=$this->fail($job,$e);
                if($state==='unsupported') $result['unsupported']++;
                elseif($state==='pending') $result['retried']++;
                elseif($state==='failed') $result['failed']++;
                elseif($state==='cancelled') $result['cancelled']++;
            }
        }
        $result['remaining']=(int)$this->db->query(
            "SELECT COUNT(*) FROM resilience_jsdelivr_metadata_queue WHERE status IN ('pending','processing')"
        )->fetchColumn();
        return $result;
    }

    private function claim(): ?array
    {
        $now=gmdate('c');
        $this->db->prepare(
            "UPDATE resilience_jsdelivr_metadata_queue
             SET status='failed',lease_until=NULL,lease_token=NULL,last_error_code='attempt_limit_reached',updated_at=:updated
             WHERE status='processing' AND lease_until<=:now AND attempts>=:max"
        )->execute(['updated'=>$now,'now'=>$now,'max'=>self::MAX_ATTEMPTS]);
        $this->db->prepare(
            "UPDATE resilience_jsdelivr_metadata_queue
             SET status='cancelled',lease_until=NULL,lease_token=NULL,last_error_code='candidate_no_longer_eligible',updated_at=:updated
             WHERE status='pending' AND NOT EXISTS (
               SELECT 1 FROM resilience_cdn_artifacts a
               WHERE a.id=resilience_jsdelivr_metadata_queue.artifact_id AND a.provider_id='npm' AND a.path='package.tgz'
                 AND ((a.state='discovered' AND a.redistribution_status='pending')
                   OR (a.state IN ('eligible_pending_ingestion','available_verified') AND a.redistribution_status='approved'))
             )"
        )->execute(['updated'=>$now]);

        $this->db->beginTransaction();
        try {
            $query=$this->db->prepare(
                "SELECT q.artifact_id,q.package_name,q.version,q.attempts
                 FROM resilience_jsdelivr_metadata_queue q
                 JOIN resilience_cdn_artifacts a ON a.id=q.artifact_id
                 JOIN resilience_cdn_providers npm ON npm.provider_id='npm'
                 JOIN resilience_cdn_providers jsd ON jsd.provider_id='jsdelivr'
                 WHERE npm.enabled=1 AND jsd.enabled=1
                   AND ((a.state='discovered' AND a.redistribution_status='pending')
                     OR (a.state IN ('eligible_pending_ingestion','available_verified') AND a.redistribution_status='approved'))
                   AND q.attempts<:max
                   AND ((q.status='pending' AND q.available_at<=:now)
                     OR (q.status='processing' AND q.lease_until<=:now))
                 ORDER BY q.available_at ASC,q.created_at ASC,q.package_name ASC,q.version ASC,q.artifact_id ASC LIMIT 1"
            );
            $query->execute(['max'=>self::MAX_ATTEMPTS,'now'=>$now]);
            $row=$query->fetch();
            if(!$row) { $this->db->commit(); return null; }
            $token=bin2hex(random_bytes(32));
            $lease=gmdate('c',time()+self::LEASE_SECONDS);
            $update=$this->db->prepare(
                "UPDATE resilience_jsdelivr_metadata_queue
                 SET status='processing',attempts=attempts+1,lease_until=:lease,lease_token=:token,updated_at=:updated
                 WHERE artifact_id=:id AND attempts=:attempts
                   AND ((status='pending' AND available_at<=:now) OR (status='processing' AND lease_until<=:now))"
            );
            $update->execute([
                'lease'=>$lease,'token'=>$token,'updated'=>$now,'id'=>$row['artifact_id'],
                'attempts'=>$row['attempts'],'now'=>$now,
            ]);
            if($update->rowCount()!==1) { $this->db->rollBack(); return null; }
            $this->db->commit();
            return [
                'artifact_id'=>(string)$row['artifact_id'],'package_name'=>(string)$row['package_name'],
                'version'=>(string)$row['version'],'attempts'=>(int)$row['attempts']+1,'lease_token'=>$token,
            ];
        } catch(Throwable $e) {
            if($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function complete(array $job,array $metadata): bool
    {
        $json=json_encode($metadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $sha=hash('sha256',$json);
        $files=$metadata['files']??[];
        $fileCount=count($files);
        $totalBytes=0;
        foreach($files as $file) $totalBytes+=(int)$file['size'];
        $now=gmdate('c');
        $this->db->beginTransaction();
        try {
            $fresh=$this->db->prepare(
                "SELECT q.package_name,q.version,a.state,a.redistribution_status,npm.enabled AS npm_enabled,
                        jsd.enabled AS jsdelivr_enabled,jsd.policy_revision
                 FROM resilience_jsdelivr_metadata_queue q
                 JOIN resilience_cdn_artifacts a ON a.id=q.artifact_id
                 JOIN resilience_cdn_providers npm ON npm.provider_id='npm'
                 JOIN resilience_cdn_providers jsd ON jsd.provider_id='jsdelivr'
                 WHERE q.artifact_id=:id AND q.status='processing' AND q.lease_token=:token"
            );
            $fresh->execute(['id'=>$job['artifact_id'],'token'=>$job['lease_token']]);
            $row=$fresh->fetch();
            if(!$row || $row['package_name']!==$job['package_name'] || $row['version']!==$job['version'] ||
                (int)$row['npm_enabled']!==1 || (int)$row['jsdelivr_enabled']!==1 ||
                !(($row['state']==='discovered' && $row['redistribution_status']==='pending') ||
                  (in_array($row['state'],['eligible_pending_ingestion','available_verified'],true) && $row['redistribution_status']==='approved'))) {
                $this->db->prepare(
                    "UPDATE resilience_jsdelivr_metadata_queue SET status='cancelled',lease_until=NULL,lease_token=NULL,
                     last_error_code='candidate_no_longer_eligible',updated_at=:updated
                     WHERE artifact_id=:id AND status='processing' AND lease_token=:token"
                )->execute(['updated'=>$now,'id'=>$job['artifact_id'],'token'=>$job['lease_token']]);
                $this->db->commit();
                return false;
            }
            $storedBytes=(int)$this->db->query(
                "SELECT COALESCE(SUM(length(metadata_json)),0) FROM resilience_jsdelivr_package_metadata"
            )->fetchColumn();
            $existingBytesQuery=$this->db->prepare(
                "SELECT COALESCE(length(metadata_json),0) FROM resilience_jsdelivr_package_metadata WHERE artifact_id=:id"
            );
            $existingBytesQuery->execute(['id'=>$job['artifact_id']]);
            $existingBytes=(int)$existingBytesQuery->fetchColumn();
            if($storedBytes-$existingBytes+strlen($json)>self::MAX_METADATA_STORAGE_BYTES) {
                throw new RuntimeException('jsDelivr metadata storage quota reached.',507);
            }
            $save=$this->db->prepare(
                "INSERT INTO resilience_jsdelivr_package_metadata
                 (artifact_id,package_name,version,file_count,total_bytes,default_path,metadata_sha256,metadata_json,fetched_at,updated_at)
                 VALUES (:id,:package,:version,:count,:bytes,:default,:sha,:json,:fetched,:updated)
                 ON CONFLICT(artifact_id) DO UPDATE SET file_count=excluded.file_count,total_bytes=excluded.total_bytes,
                   default_path=excluded.default_path,metadata_sha256=excluded.metadata_sha256,
                   metadata_json=excluded.metadata_json,fetched_at=excluded.fetched_at,updated_at=excluded.updated_at"
            );
            $save->execute([
                'id'=>$job['artifact_id'],'package'=>$job['package_name'],'version'=>$job['version'],
                'count'=>$fileCount,'bytes'=>$totalBytes,'default'=>$metadata['default'],'sha'=>$sha,
                'json'=>$json,'fetched'=>$now,'updated'=>$now,
            ]);
            $audit=$this->db->prepare(
                "INSERT INTO resilience_cdn_audit_events
                 (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
                 VALUES (:artifact,'jsdelivr','jsdelivr_metadata_fetched','jsdelivr-metadata-worker',
                   'Exact npm package file manifest and entrypoint metadata fetched; no artifact bytes or redistribution rights were approved.',
                   :policy,:metadata,:created)"
            );
            $audit->execute([
                'artifact'=>$job['artifact_id'],'policy'=>$row['policy_revision'],
                'metadata'=>json_encode(['package'=>$job['package_name'],'version'=>$job['version'],
                    'file_count'=>$fileCount,'total_bytes'=>$totalBytes,'metadata_sha256'=>$sha],
                    JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
                'created'=>$now,
            ]);
            $update=$this->db->prepare(
                "UPDATE resilience_jsdelivr_metadata_queue
                 SET status='fetched',lease_until=NULL,lease_token=NULL,last_error_code=NULL,updated_at=:updated
                 WHERE artifact_id=:id AND status='processing' AND lease_token=:token"
            );
            $update->execute(['updated'=>$now,'id'=>$job['artifact_id'],'token'=>$job['lease_token']]);
            if($update->rowCount()!==1) throw new RuntimeException('jsDelivr metadata lease changed before commit.');
            $this->db->commit();
            return true;
        } catch(Throwable $e) {
            if($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function fail(array $job,Throwable $error): string
    {
        $now=gmdate('c');
        $this->db->beginTransaction();
        try {
            $query=$this->db->prepare(
                "SELECT q.attempts,a.state,a.redistribution_status,npm.enabled AS npm_enabled,jsd.enabled AS jsdelivr_enabled
                 FROM resilience_jsdelivr_metadata_queue q
                 JOIN resilience_cdn_artifacts a ON a.id=q.artifact_id
                 JOIN resilience_cdn_providers npm ON npm.provider_id='npm'
                 JOIN resilience_cdn_providers jsd ON jsd.provider_id='jsdelivr'
                 WHERE q.artifact_id=:id AND q.status='processing' AND q.lease_token=:token"
            );
            $query->execute(['id'=>$job['artifact_id'],'token'=>$job['lease_token']]);
            $row=$query->fetch();
            if(!$row) { $this->db->rollBack(); return 'lease_lost'; }
            $eligible=(int)$row['npm_enabled']===1 && (int)$row['jsdelivr_enabled']===1 &&
                (($row['state']==='discovered' && $row['redistribution_status']==='pending') ||
                 (in_array($row['state'],['eligible_pending_ingestion','available_verified'],true) && $row['redistribution_status']==='approved'));
            $httpStatus=$error->getCode();
            if(!$eligible) { $status='cancelled'; $available=null; $code='candidate_no_longer_eligible'; }
            elseif(in_array($httpStatus,[403,404],true)) { $status='unsupported'; $available=null; $code=$httpStatus===403?'package_over_provider_limit':'package_not_available'; }
            elseif($httpStatus===507) { $status='failed'; $available=null; $code='metadata_storage_quota'; }
            elseif((int)$row['attempts']>=self::MAX_ATTEMPTS) { $status='failed'; $available=null; $code='metadata_fetch_failed'; }
            else {
                $status='pending';
                $delay=min(3600,30*(2**max(0,(int)$row['attempts']-1)));
                $available=gmdate('c',time()+$delay);
                $code='metadata_fetch_failed';
            }
            $update=$this->db->prepare(
                "UPDATE resilience_jsdelivr_metadata_queue SET status=:status,available_at=COALESCE(:available,available_at),
                 lease_until=NULL,lease_token=NULL,last_error_code=:code,updated_at=:updated
                 WHERE artifact_id=:id AND status='processing' AND lease_token=:token"
            );
            $update->execute([
                'status'=>$status,'available'=>$available,'code'=>$code,'updated'=>$now,
                'id'=>$job['artifact_id'],'token'=>$job['lease_token'],
            ]);
            $this->db->commit();
            return $status;
        } catch(Throwable $e) {
            if($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
