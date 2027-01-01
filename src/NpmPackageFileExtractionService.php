<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;
use Throwable;

final class NpmPackageFileExtractionService
{
    private const MAX_COMPRESSED_BYTES=104857600;
    private const MAX_FILE_BYTES=26214400;
    private const MAX_PACKAGE_BYTES=262144000;
    private const MAX_GLOBAL_BYTES=10737418240;
    private const MAX_FILES_PER_PACKAGE=5000;
    private const MAX_ATTEMPTS=5;

    private PDO $db;
    private string $quarantineRoot;
    private $scanner;

    public function __construct(
        PDO $db,
        private ContentAddressedFilesystemStore $store,
        private NpmTarballValidator $validator,
        string $quarantineRoot,
        callable $scanner
    ) {
        if($quarantineRoot==='' || str_contains($quarantineRoot,"\0") || !is_callable($scanner)) {
            throw new RuntimeException('Invalid npm file extraction configuration.');
        }
        $this->db=$db;
        $this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
        $this->scanner=$scanner;
        $this->quarantineRoot=rtrim($quarantineRoot,DIRECTORY_SEPARATOR);
        if(!is_dir($this->quarantineRoot) && !mkdir($this->quarantineRoot,0700,true) && !is_dir($this->quarantineRoot)) {
            throw new RuntimeException('npm extraction quarantine directory cannot be created.');
        }
        if(is_link($this->quarantineRoot) || !is_writable($this->quarantineRoot) || realpath($this->quarantineRoot)===false) {
            throw new RuntimeException('npm extraction quarantine directory is unsafe or not writable.');
        }
    }

    /** @return array{status:string,files_seen:int,files_stored:int,files_skipped:int,bytes_stored:int} */
    public function extract(string $artifactId): array
    {
        if(!preg_match('/^[0-9a-f-]{36}$/iD',$artifactId)) throw new RuntimeException('Invalid npm tarball artifact identifier.');
        $lockPath=$this->quarantineRoot.DIRECTORY_SEPARATOR.$artifactId.'.extract.lock';
        if(is_link($lockPath)) throw new RuntimeException('npm extraction lock path must not be a symlink.');
        $lock=@fopen($lockPath,'c');
        if($lock===false) throw new RuntimeException('Cannot open npm extraction lock.');
        @chmod($lockPath,0600);
        if(!flock($lock,LOCK_EX|LOCK_NB)) {fclose($lock);throw new RuntimeException('npm package extraction is already running.');}

        $quotaLockPath=$this->quarantineRoot.DIRECTORY_SEPARATOR.'npm-extraction-quota.lock';
        if(is_link($quotaLockPath)) {flock($lock,LOCK_UN);fclose($lock);throw new RuntimeException('npm extraction quota lock path must not be a symlink.');}
        $quotaLock=@fopen($quotaLockPath,'c');
        if($quotaLock===false) {flock($lock,LOCK_UN);fclose($lock);throw new RuntimeException('Cannot open npm extraction quota lock.');}
        @chmod($quotaLockPath,0600);
        if(!flock($quotaLock,LOCK_EX)) {fclose($quotaLock);flock($lock,LOCK_UN);fclose($lock);throw new RuntimeException('Cannot acquire npm extraction quota lock.');}
        $archivePath=null;
        $runStarted=false;
        $parent=null;
        $counters=['files_seen'=>0,'files_stored'=>0,'files_skipped'=>0,'bytes_stored'=>0];
        try {
            $parent=$this->loadEligibleParent($artifactId);
            if(!$parent) throw new RuntimeException('npm tarball must be locally verified, rights-approved and enabled before extraction.');
            if(!$this->store->verify((string)$parent['sha256']) ||
                !hash_equals((string)$parent['sha256'],(string)$parent['object_key']) ||
                !$this->store->isPresent((string)$parent['sha256'],(int)$parent['byte_size'])) {
                $this->quarantineParent($parent,'npm_extraction_parent_object_invalid',
                    'Verified npm tarball object is missing or its content-addressed binding is invalid.');
                throw new RuntimeException('npm parent tarball object failed private-store verification.');
            }
            $existingRun=$this->db->prepare(
                'SELECT status,attempts,files_seen,files_stored,files_skipped,bytes_stored FROM resilience_npm_package_extraction_runs WHERE parent_artifact_id=:id'
            );
            $existingRun->execute(['id'=>$artifactId]);
            $previous=$existingRun->fetch();
            if($previous && $previous['status']==='completed') {
                return ['status'=>'already_extracted','files_seen'=>(int)$previous['files_seen'],
                    'files_stored'=>(int)$previous['files_stored'],'files_skipped'=>(int)$previous['files_skipped'],
                    'bytes_stored'=>(int)$previous['bytes_stored']];
            }
            if($previous && (int)$previous['attempts']>=self::MAX_ATTEMPTS) {
                throw new RuntimeException('npm extraction retry ceiling has been reached.');
            }
            $now=gmdate('c');
            $this->db->prepare(
                "INSERT INTO resilience_npm_package_extraction_runs
                 (parent_artifact_id,status,attempts,files_seen,files_stored,files_skipped,bytes_stored,started_at,created_at,updated_at)
                 VALUES (:id,'processing',1,0,0,0,0,:started,:created,:updated)
                 ON CONFLICT(parent_artifact_id) DO UPDATE SET status='processing',attempts=attempts+1,
                   files_seen=0,files_stored=0,files_skipped=0,bytes_stored=0,error_code=NULL,
                   started_at=excluded.started_at,completed_at=NULL,updated_at=excluded.updated_at"
            )->execute(['id'=>$artifactId,'started'=>$now,'created'=>$now,'updated'=>$now]);
            $runStarted=true;

            $archivePath=$this->materializeParentArchive($parent);
            $globalBytes=(int)$this->db->query('SELECT COALESCE(SUM(byte_size),0) FROM resilience_npm_package_files')->fetchColumn();
            $packageQuery=$this->db->prepare(
                'SELECT COUNT(*) AS files,COALESCE(SUM(byte_size),0) AS bytes FROM resilience_npm_package_files WHERE parent_artifact_id=:id'
            );
            $packageQuery->execute(['id'=>$artifactId]);
            $packageUsage=$packageQuery->fetch();
            $packageFiles=(int)$packageUsage['files'];
            $packageBytes=(int)$packageUsage['bytes'];
            $quotaReached=false;

            $canonicalPackage=(string)$parent['namespace']!==''?
                (string)$parent['namespace'].'/'.(string)$parent['package_name']:(string)$parent['package_name'];
            $this->validator->extractFiles(
                $archivePath,
                $this->quarantineRoot,
                function(string $relativePath,string $temporary,int $size) use (
                    $artifactId,$parent,&$counters,&$globalBytes,&$packageFiles,&$packageBytes,&$quotaReached
                ): void {
                    $counters['files_seen']++;
                    if(!$this->parentStillEligible($artifactId,$parent)) {
                        throw new RuntimeException('npm parent rights or provider eligibility changed during extraction.');
                    }
                    $mediaType=$this->mediaTypeForPath($relativePath);
                    if($mediaType===null || $size<1 || $size>self::MAX_FILE_BYTES) {
                        $counters['files_skipped']++;
                        return;
                    }
                    if($quotaReached || $packageFiles>=self::MAX_FILES_PER_PACKAGE ||
                        $packageBytes+$size>self::MAX_PACKAGE_BYTES || $globalBytes+$size>self::MAX_GLOBAL_BYTES) {
                        $quotaReached=true;
                        $counters['files_skipped']++;
                        return;
                    }
                    $sha=hash_file('sha256',$temporary);
                    if(!is_string($sha) || !preg_match('/^[a-f0-9]{64}$/D',$sha) || filesize($temporary)!==$size) {
                        throw new RuntimeException('Extracted npm file failed its temporary digest/size check.');
                    }
                    $existing=$this->db->prepare(
                        'SELECT id,sha256,byte_size,state FROM resilience_npm_package_files WHERE parent_artifact_id=:parent AND file_path=:path'
                    );
                    $existing->execute(['parent'=>$artifactId,'path'=>$relativePath]);
                    $old=$existing->fetch();
                    if($old) {
                        if(hash_equals((string)$old['sha256'],$sha) && (int)$old['byte_size']===$size) {
                            $counters['files_skipped']++;
                            return;
                        }
                        $this->db->prepare(
                            "UPDATE resilience_npm_package_files SET state='quarantined',redistribution_status='revoked',updated_at=:updated WHERE id=:id"
                        )->execute(['updated'=>gmdate('c'),'id'=>$old['id']]);
                        $this->auditParent($parent,'npm_package_file_conflict',
                            'An extracted package-relative path changed its immutable content digest.',
                            ['file_path'=>$relativePath,'old_sha256'=>$old['sha256'],'new_sha256'=>$sha]);
                        throw new RuntimeException('npm package file path changed its immutable content.');
                    }

                    try {
                        $scan=($this->scanner)($temporary);
                    } catch(Throwable $e) {
                        throw new RuntimeException('npm extracted file malware scan is unavailable.',0,$e);
                    }
                    if(!is_array($scan) || ($scan['status']??null)!=='clean' ||
                        !is_string($scan['engine']??null) || $scan['engine']==='' ||
                        !is_string($scan['version']??null) || $scan['version']==='') {
                        if(is_array($scan) && ($scan['status']??null)==='infected') {
                            $this->quarantineParent($parent,'npm_extracted_file_malware_detected',
                                'An individually extracted npm package file was reported infected by the scanner.');
                        }
                        throw new RuntimeException('npm extracted file did not pass the fail-closed malware scan.');
                    }

                    $stream=fopen($temporary,'rb');
                    if($stream===false) throw new RuntimeException('Cannot reopen extracted npm file for private storage.');
                    try {
                        $stored=$this->store->putStream($stream,self::MAX_FILE_BYTES);
                    } finally {
                        fclose($stream);
                    }
                    if($stored['bytes']!==$size || !hash_equals($sha,$stored['sha256']) || !$this->store->verify($sha)) {
                        throw new RuntimeException('Extracted npm file failed private content-addressed storage verification.');
                    }
                    $id=$this->uuid();
                    $now=gmdate('c');
                    $insert=$this->db->prepare(
                        "INSERT INTO resilience_npm_package_files
                         (id,parent_artifact_id,package_name,version,file_path,sha256,object_key,byte_size,media_type,
                          sri_sha256,sri_sha384,sri_sha512,scan_engine,scan_version,redistribution_status,state,created_at,updated_at)
                         VALUES (:id,:parent,:package,:version,:path,:sha,:object,:bytes,:mime,:sri256,:sri384,:sri512,
                          :engine,:scanner_version,'pending','pending_rights_review',:created,:updated)"
                    );
                    $insert->execute([
                        'id'=>$id,'parent'=>$artifactId,'package'=>((string)$parent['namespace']!==''?(string)$parent['namespace'].'/':'').(string)$parent['package_name'],'version'=>$parent['version'],
                        'path'=>$relativePath,'sha'=>$sha,'object'=>$sha,'bytes'=>$size,'mime'=>$mediaType,
                        'sri256'=>$this->sri('sha256',$temporary),'sri384'=>$this->sri('sha384',$temporary),
                        'sri512'=>$this->sri('sha512',$temporary),'engine'=>$scan['engine'],
                        'scanner_version'=>$scan['version'],'created'=>$now,'updated'=>$now,
                    ]);
                    $packageFiles++;$packageBytes+=$size;$globalBytes+=$size;
                    $counters['files_stored']++;$counters['bytes_stored']+=$size;
                },
                $canonicalPackage,
                (string)$parent['version']
            );

            if(!$this->parentStillEligible($artifactId,$parent)) {
                $this->quarantineFilesIfParentRightsRevoked($artifactId,$parent);
                $this->db->prepare(
                    "UPDATE resilience_npm_package_files SET state='quarantined',redistribution_status='revoked',updated_at=:updated
                     WHERE parent_artifact_id=:id AND state='pending_rights_review'"
                )->execute(['updated'=>gmdate('c'),'id'=>$artifactId]);
                $status='cancelled';
                $error='parent_rights_or_provider_changed';
            } else {
                $status=$quotaReached?'quota_reached':'completed';
                $error=$quotaReached?'extraction_storage_quota_reached':null;
            }
            $now=gmdate('c');
            $this->db->prepare(
                "UPDATE resilience_npm_package_extraction_runs
                 SET status=:status,files_seen=:seen,files_stored=:stored,files_skipped=:skipped,
                     bytes_stored=:bytes,error_code=:error,completed_at=:completed,updated_at=:updated
                 WHERE parent_artifact_id=:id"
            )->execute([
                'status'=>$status,'seen'=>$counters['files_seen'],'stored'=>$counters['files_stored'],
                'skipped'=>$counters['files_skipped'],'bytes'=>$counters['bytes_stored'],
                'error'=>$error,'completed'=>$now,'updated'=>$now,'id'=>$artifactId,
            ]);
            $this->auditParent($parent,'npm_package_files_extracted',
                'Validated npm package files were stored privately as rights-pending file candidates.',
                $counters+['status'=>$status,'quota_reached'=>$quotaReached]);
            return ['status'=>$status]+$counters;
        } catch(Throwable $e) {
            $this->quarantineFilesIfParentRightsRevoked($artifactId,is_array($parent)?$parent:null);
            if($runStarted) {
                $now=gmdate('c');
                $this->db->prepare(
                    "UPDATE resilience_npm_package_extraction_runs SET status='failed',files_seen=:seen,
                     files_stored=:stored,files_skipped=:skipped,bytes_stored=:bytes,error_code='extraction_failed',
                     completed_at=:completed,updated_at=:updated WHERE parent_artifact_id=:id"
                )->execute([
                    'seen'=>$counters['files_seen'],'stored'=>$counters['files_stored'],
                    'skipped'=>$counters['files_skipped'],'bytes'=>$counters['bytes_stored'],
                    'completed'=>$now,'updated'=>$now,'id'=>$artifactId,
                ]);
            }
            error_log('RaaSaaD npm package extraction failed: '.$e->getMessage());
            throw $e;
        } finally {
            if(is_string($archivePath) && is_file($archivePath) && !is_link($archivePath)) @unlink($archivePath);
            flock($quotaLock,LOCK_UN);
            fclose($quotaLock);
            flock($lock,LOCK_UN);
            fclose($lock);
        }
    }

    private function loadEligibleParent(string $artifactId): ?array
    {
        $stmt=$this->db->prepare(
            "SELECT a.id,a.namespace,a.package_name,a.version,a.sha256,a.object_key,a.byte_size,a.state,a.redistribution_status,
                    a.license_id,a.license_evidence_uri,a.source_uri,p.policy_revision,p.enabled
             FROM resilience_cdn_artifacts a
             JOIN resilience_cdn_providers p ON p.provider_id=a.provider_id
             WHERE a.id=:id AND a.provider_id='npm' AND a.path='package.tgz'
               AND a.state='available_verified' AND a.redistribution_status='approved'
               AND a.license_id IS NOT NULL AND a.license_evidence_uri IS NOT NULL AND p.enabled=1"
        );
        $stmt->execute(['id'=>$artifactId]);
        $row=$stmt->fetch();
        return $row?:null;
    }

    private function parentStillEligible(string $artifactId,array $original): bool
    {
        $fresh=$this->loadEligibleParent($artifactId);
        if(!$fresh) return false;
        foreach(['namespace','package_name','version','sha256','object_key','byte_size','license_id','license_evidence_uri','source_uri','policy_revision'] as $field) {
            if(!hash_equals((string)($original[$field]??''),(string)($fresh[$field]??''))) return false;
        }
        return true;
    }

    private function quarantineFilesIfParentRightsRevoked(string $artifactId,?array $original): void
    {
        if($original===null) return;
        $query=$this->db->prepare(
            "SELECT a.state,a.redistribution_status,a.namespace,a.package_name,a.version,a.sha256,a.object_key,a.license_id,
                    a.license_evidence_uri,a.source_uri,p.policy_revision,p.enabled
             FROM resilience_cdn_artifacts a JOIN resilience_cdn_providers p ON p.provider_id=a.provider_id
             WHERE a.id=:id"
        );
        $query->execute(['id'=>$artifactId]);
        $current=$query->fetch();
        if(!$current) return;
        $rightsValid=$current['state']==='available_verified' && $current['redistribution_status']==='approved';
        $metadataChanged=false;
        foreach(['namespace','package_name','version','sha256','object_key','license_id','license_evidence_uri','source_uri','policy_revision'] as $field) {
            if(!hash_equals((string)($original[$field]??''),(string)($current[$field]??''))) $metadataChanged=true;
        }
        if($rightsValid && !$metadataChanged) return;
        $redistribution=$rightsValid?'pending':'revoked';
        $this->db->prepare(
            "UPDATE resilience_npm_package_files SET state='quarantined',redistribution_status=:rights,updated_at=:updated
             WHERE parent_artifact_id=:id AND state='pending_rights_review'"
        )->execute(['rights'=>$redistribution,'updated'=>gmdate('c'),'id'=>$artifactId]);
    }

    private function materializeParentArchive(array $parent): string
    {
        $path=tempnam($this->quarantineRoot,'npm-archive-');
        if($path===false) throw new RuntimeException('Cannot allocate private npm archive copy.');
        if(realpath(dirname($path))!==realpath($this->quarantineRoot)) {if(is_file($path))@unlink($path);throw new RuntimeException('Private npm archive copy escaped its quarantine directory.');}
        @chmod($path,0600);
        $input=$this->store->open((string)$parent['sha256']);
        $output=@fopen($path,'wb');
        if($output===false) { fclose($input); @unlink($path); throw new RuntimeException('Cannot open private npm archive copy.'); }
        $hash=hash_init('sha256');$bytes=0;
        try {
            while(!feof($input)) {
                $chunk=fread($input,65536);
                if($chunk===false) throw new RuntimeException('Cannot read private npm tarball object.');
                if($chunk==='') break;
                $bytes+=strlen($chunk);
                if($bytes>self::MAX_COMPRESSED_BYTES) throw new RuntimeException('npm tarball exceeds extraction compressed size ceiling.');
                hash_update($hash,$chunk);
                $offset=0;$length=strlen($chunk);
                while($offset<$length) {
                    $written=fwrite($output,substr($chunk,$offset));
                    if($written===false || $written===0) throw new RuntimeException('Cannot write private npm archive copy.');
                    $offset+=$written;
                }
            }
            if(!fflush($output) || $bytes!==(int)$parent['byte_size'] ||
                !hash_equals((string)$parent['sha256'],hash_final($hash)) || filesize($path)!==$bytes) {
                throw new RuntimeException('Private npm archive copy failed digest or size verification.');
            }
        } catch(Throwable $e) {
            @unlink($path);
            throw $e;
        } finally {
            fclose($input);fclose($output);
        }
        return $path;
    }

    private function mediaTypeForPath(string $path): ?string
    {
        $base=strtoupper(basename($path));
        if(in_array($base,['LICENSE','LICENSE.TXT','NOTICE','NOTICE.TXT','COPYING','OFL.TXT'],true)) return 'text/plain';
        $extension=strtolower(pathinfo($path,PATHINFO_EXTENSION));
        return [
            'js'=>'application/javascript','mjs'=>'application/javascript','cjs'=>'application/javascript',
            'css'=>'text/css','json'=>'application/json','map'=>'application/json',
            'html'=>'text/html','htm'=>'text/html','svg'=>'image/svg+xml',
            'png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','gif'=>'image/gif',
            'webp'=>'image/webp','avif'=>'image/avif','bmp'=>'image/bmp','ico'=>'image/x-icon',
            'woff'=>'font/woff','woff2'=>'font/woff2','ttf'=>'font/ttf','otf'=>'font/otf',
            'wasm'=>'application/wasm','txt'=>'text/plain','xml'=>'application/xml',
            'webmanifest'=>'application/manifest+json','pdf'=>'application/pdf',
        ][$extension]??null;
    }

    private function quarantineParent(array $parent,string $action,string $reason): void
    {
        $now=gmdate('c');
        $this->db->beginTransaction();
        try {
            $this->db->prepare(
                "UPDATE resilience_cdn_artifacts SET state='quarantined',updated_at=:updated
                 WHERE id=:id AND state='available_verified'"
            )->execute(['updated'=>$now,'id'=>$parent['id']]);
            $this->db->prepare(
                "UPDATE resilience_npm_package_files SET state='quarantined',redistribution_status='revoked',updated_at=:updated
                 WHERE parent_artifact_id=:id AND state='pending_rights_review'"
            )->execute(['updated'=>$now,'id'=>$parent['id']]);
            $this->auditParent($parent,$action,$reason,[]);
            $this->db->commit();
        } catch(Throwable $e) {
            if($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function auditParent(array $parent,string $action,string $reason,array $metadata): void
    {
        $this->db->prepare(
            "INSERT INTO resilience_cdn_audit_events
             (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
             VALUES (:artifact,'npm',:action,'npm-package-extractor',:reason,:policy,:metadata,:created)"
        )->execute([
            'artifact'=>$parent['id'],'action'=>$action,'reason'=>$reason,
            'policy'=>$parent['policy_revision'],
            'metadata'=>json_encode($metadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
            'created'=>gmdate('c'),
        ]);
    }

    private function sri(string $algorithm,string $path): string
    {
        $digest=hash_file($algorithm,$path,true);
        if(!is_string($digest)) throw new RuntimeException('Cannot calculate extracted npm file integrity.');
        return $algorithm.'-'.base64_encode($digest);
    }

    private function uuid(): string
    {
        $bytes=random_bytes(16);
        $bytes[6]=chr((ord($bytes[6])&0x0f)|0x40);
        $bytes[8]=chr((ord($bytes[8])&0x3f)|0x80);
        $hex=bin2hex($bytes);
        return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
    }
}
