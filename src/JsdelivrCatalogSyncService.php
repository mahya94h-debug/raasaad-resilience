<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;
use Throwable;

final class JsdelivrCatalogSyncService
{
    private const MAX_VERSIONS=3;
    private const MAX_FILES_PER_VERSION=100;
    private const MAX_FILE_BYTES=10485760;
    private const STATIC_EXTENSIONS=[
        'js','mjs','cjs','css','woff','woff2','ttf','otf','eot',
        'png','jpg','jpeg','gif','webp','avif','wasm','map','json',
    ];

    public function __construct(
        private PDO $db,
        private JsDelivrDataConnector $connector,
        private CdnProviderRegistry $providers=new CdnProviderRegistry()
    ) {
        $this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
    }

    /** @return array{package:string,versions_processed:int,candidates_created:int,files_seen:int,files_skipped:int} */
    public function syncPackage(string $package,int $maxVersions=3,int $maxFilesPerVersion=50): array
    {
        if($maxVersions<1 || $maxVersions>self::MAX_VERSIONS ||
            $maxFilesPerVersion<1 || $maxFilesPerVersion>self::MAX_FILES_PER_VERSION) {
            throw new RuntimeException('jsDelivr sync limits are outside permitted bounds.');
        }
        $provider=$this->db->prepare('SELECT enabled,policy_revision FROM resilience_cdn_providers WHERE provider_id=:id');
        $provider->execute(['id'=>'jsdelivr']);
        $providerRow=$provider->fetch();
        if(!$providerRow || (int)$providerRow['enabled']!==1) {
            throw new RuntimeException('jsDelivr provider is disabled pending explicit operator policy approval.');
        }

        $snapshotQuery=$this->db->prepare(
            'SELECT payload_sha256,metadata_json FROM resilience_npm_package_metadata WHERE package_name=:package'
        );
        $snapshotQuery->execute(['package'=>$package]);
        $snapshot=$snapshotQuery->fetch();
        if(!$snapshot || !is_string($snapshot['metadata_json']) ||
            !hash_equals((string)$snapshot['payload_sha256'],hash('sha256',(string)$snapshot['metadata_json']))) {
            throw new RuntimeException('A verified npm package metadata snapshot is required before jsDelivr discovery.');
        }
        try {
            $npmMetadata=json_decode((string)$snapshot['metadata_json'],true,64,JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('Stored npm package metadata is invalid.');
        }
        if(!is_array($npmMetadata) || ($npmMetadata['name']??null)!==$package ||
            !is_array($npmMetadata['versions']??null)) {
            throw new RuntimeException('Stored npm package metadata does not match the requested package.');
        }

        $selected=$this->selectVersions($npmMetadata,$maxVersions);
        if($selected===[]) {
            throw new RuntimeException('No stable exact versions are available in the verified npm metadata snapshot.');
        }

        [$namespace,$packageName]=$this->coordinate($package);
        $now=gmdate('c');
        $created=0;
        $seen=0;
        $skipped=0;
        $processed=0;
        foreach($selected as $version) {
            if(!isset($npmMetadata['versions'][$version]) || !is_array($npmMetadata['versions'][$version])) {
                continue;
            }
            $manifest=$npmMetadata['versions'][$version];
            $remote=$this->connector->getNpmVersion($package,$version);
            $remoteFiles=[];
            foreach($remote['files'] as $file) {
                $remoteFiles[]=[
                    'path'=>ltrim((string)$file['name'],'/'),
                    'hash'=>(string)$file['sha256_base64'],
                    'size'=>(int)$file['size'],
                ];
            }
            $entrypoints=[
                'js'=>isset($remote['entrypoints']['js']['file'])?ltrim($remote['entrypoints']['js']['file'],'/'):null,
                'css'=>isset($remote['entrypoints']['css']['file'])?ltrim($remote['entrypoints']['css']['file'],'/'):null,
            ];
            $default=is_string($remote['default'])?ltrim($remote['default'],'/'):null;
            $files=$this->selectStaticFiles($remoteFiles,$default,$entrypoints,$maxFilesPerVersion);
            $license=$manifest['license']??null;
            $licenseId=is_string($license) && strlen($license)<=120?$license:null;

            $this->db->beginTransaction();
            try {
                foreach($files as $file) {
                    $sourceUri=$this->sourceUri($package,$version,$file['path']);
                    if(!$this->providers->allowsSourceUri('jsdelivr',$sourceUri)) {
                        throw new RuntimeException('Generated jsDelivr source URI failed provider allowlist validation.');
                    }
                    $sri='sha256-'.$file['hash'];
                    $existingQuery=$this->db->prepare(
                        'SELECT id,source_uri,sri_sha256,state,redistribution_status
                         FROM resilience_cdn_artifacts
                         WHERE provider_id=\'jsdelivr\' AND namespace=:namespace AND package_name=:package
                           AND version=:version AND path=:path LIMIT 1'
                    );
                    $existingQuery->execute([
                        'namespace'=>$namespace,'package'=>$packageName,'version'=>$version,'path'=>$file['path'],
                    ]);
                    $existing=$existingQuery->fetch();
                    if($existing) {
                        if(!hash_equals((string)$existing['source_uri'],$sourceUri) ||
                            !hash_equals((string)($existing['sri_sha256']??''),$sri)) {
                            $update=$this->db->prepare(
                                "UPDATE resilience_cdn_artifacts SET state='quarantined',updated_at=:updated
                                 WHERE id=:id AND state IN ('discovered','eligible_pending_ingestion','available_verified')"
                            );
                            $update->execute(['updated'=>$now,'id'=>$existing['id']]);
                            if($update->rowCount()===1) {
                                $audit=$this->db->prepare(
                                    "INSERT INTO resilience_cdn_audit_events
                                     (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
                                     VALUES (:id,'jsdelivr','immutable_file_changed','provider-sync:jsdelivr',
                                      'jsDelivr changed the source URI or SHA-256 for an exact package version; artifact quarantined.',
                                      :policy,:metadata,:created)"
                                );
                                $audit->execute([
                                    'id'=>$existing['id'],'policy'=>$providerRow['policy_revision'],
                                    'metadata'=>json_encode(['package'=>$package,'version'=>$version,'path'=>$file['path']],JSON_THROW_ON_ERROR),
                                    'created'=>$now,
                                ]);
                            }
                        } else {
                            $this->db->prepare(
                                'UPDATE resilience_cdn_artifacts SET last_seen_upstream_at=:seen,updated_at=:updated WHERE id=:id'
                            )->execute(['seen'=>$now,'updated'=>$now,'id'=>$existing['id']]);
                        }
                        $seen++;
                        continue;
                    }
                    $insert=$this->db->prepare(
                        "INSERT INTO resilience_cdn_artifacts
                         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
                          license_evidence_uri,attribution_text,redistribution_status,state,media_type,byte_size,
                          sha256,sri_sha256,sri_sha384,sri_sha512,object_key,retrieved_at,verified_at,
                          last_seen_upstream_at,created_at,updated_at)
                         VALUES (:id,'jsdelivr',:namespace,:package,:version,:path,:immutable,:source,:license,
                          NULL,NULL,'pending','discovered',NULL,NULL,NULL,:sri,NULL,NULL,NULL,NULL,NULL,:seen,:created,:updated)"
                    );
                    $insert->execute([
                        'id'=>self::uuid(),'namespace'=>$namespace,'package'=>$packageName,'version'=>$version,
                        'path'=>$file['path'],'immutable'=>$version,'source'=>$sourceUri,'license'=>$licenseId,
                        'sri'=>$sri,'seen'=>$now,'created'=>$now,'updated'=>$now,
                    ]);
                    $created+=$insert->rowCount();
                    $seen++;
                }
                $audit=$this->db->prepare(
                    "INSERT INTO resilience_cdn_audit_events
                     (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
                     VALUES (NULL,'jsdelivr','catalog_version_synced','provider-sync:jsdelivr',:reason,:policy,:metadata,:created)"
                );
                $audit->execute([
                    'reason'=>'Official jsDelivr npm file metadata synchronized; redistribution remains pending operator review.',
                    'policy'=>$providerRow['policy_revision'],
                    'metadata'=>json_encode([
                        'package'=>$package,'version'=>$version,'files_seen'=>count($remoteFiles),
                        'static_candidates'=>count($files),'default'=>$default,'entrypoints'=>$entrypoints,
                    ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
                    'created'=>$now,
                ]);
                $this->db->commit();
            } catch(Throwable $e) {
                if($this->db->inTransaction()) { $this->db->rollBack(); }
                throw $e;
            }
            $processed++;
            $skipped+=max(0,count($remoteFiles)-count($files));
        }

        return [
            'package'=>$package,'versions_processed'=>$processed,
            'candidates_created'=>$created,'files_seen'=>$seen,'files_skipped'=>$skipped,
        ];
    }

    /** @return list<string> */
    private function selectVersions(array $npmMetadata,int $limit): array
    {
        $selected=[];
        $latest=$npmMetadata['dist-tags']['latest']??null;
        if(is_string($latest) && isset($npmMetadata['versions'][$latest]) && $this->validVersion($latest)) {
            $selected[]=$latest;
        }
        $versions=[];
        foreach(array_keys($npmMetadata['versions']) as $version) {
            if(is_string($version) && $this->validVersion($version) && !str_contains($version,'-')) {
                $versions[]=$version;
            }
        }
        usort($versions,static fn(string $a,string $b):int=>version_compare($b,$a));
        foreach($versions as $version) {
            if(!in_array($version,$selected,true)) { $selected[]=$version; }
            if(count($selected)>=$limit) { break; }
        }
        return array_slice($selected,0,$limit);
    }

    /** @param list<array{path:string,hash:string,size:int}> $files
     *  @return list<array{path:string,hash:string,size:int}>
     */
    private function selectStaticFiles(array $files,?string $default,array $entrypoints,int $limit): array
    {
        $byPath=[];
        foreach($files as $file) {
            if(!is_array($file) || !is_string($file['path']??null) ||
                !$this->validFilePath($file['path']) || !is_string($file['hash']??null) ||
                !is_int($file['size']??null) || $file['size']<1 || $file['size']>self::MAX_FILE_BYTES) {
                continue;
            }
            $extension=strtolower(pathinfo($file['path'],PATHINFO_EXTENSION));
            if(!in_array($extension,self::STATIC_EXTENSIONS,true)) { continue; }
            $hash=base64_decode($file['hash'],true);
            if($hash===false || strlen($hash)!==32) { continue; }
            $byPath[$file['path']]=$file;
        }
        $priority=[];
        foreach([$entrypoints['js']??null,$entrypoints['css']??null,$default] as $path) {
            if(is_string($path) && isset($byPath[$path])) { $priority[]=$path; }
        }
        $paths=array_values(array_unique(array_merge($priority,array_keys($byPath))));
        return array_slice(array_map(static fn(string $path):array=>$byPath[$path],$paths),0,$limit);
    }

    private function sourceUri(string $package,string $version,string $file): string
    {
        [$namespace,$name]=$this->coordinate($package);
        $packagePath=$namespace!==''?rawurlencode($namespace).'/'.rawurlencode($name).'@'.rawurlencode($version):rawurlencode($name).'@'.rawurlencode($version);
        $filePath=implode('/',array_map('rawurlencode',explode('/',$file)));
        return 'https://cdn.jsdelivr.net/npm/'.$packagePath.'/'.$filePath;
    }

    /** @return array{string,string} */
    private function coordinate(string $package): array
    {
        if(str_starts_with($package,'@')) {
            [$scope,$name]=explode('/',$package,2);
            return [$scope,$name];
        }
        return ['',$package];
    }

    private function validFilePath(string $path): bool
    {
        if($path==='' || strlen($path)>1024 || str_starts_with($path,'/') ||
            str_contains($path,'\\') || preg_match('/[\\x00-\\x1F\\x7F]/',$path) ||
            preg_match('/%(?:2f|5c|25)/i',$path)) { return false; }
        foreach(explode('/',$path) as $segment) {
            if($segment==='' || $segment==='.' || $segment==='..') { return false; }
        }
        return true;
    }

    private function validVersion(string $version): bool
    {
        return strlen($version)<=160 && (bool)preg_match(
            '#^(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)(?:-[0-9A-Za-z.-]+)?(?:\\+[0-9A-Za-z.-]+)?$#D',
            $version
        );
    }

    private static function uuid(): string
    {
        $bytes=random_bytes(16);
        $bytes[6]=chr((ord($bytes[6])&0x0f)|0x40);
        $bytes[8]=chr((ord($bytes[8])&0x3f)|0x80);
        $hex=bin2hex($bytes);
        return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
    }
}
