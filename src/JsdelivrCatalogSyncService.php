<?php
declare(strict_types=1);
namespace Raasaad\Resilience;
use PDO;
use RuntimeException;
use Throwable;

final class JsdelivrCatalogSyncService
{
    private const MAX_VERSIONS=3, MAX_FILES=100, MAX_FILE_BYTES=10485760;
    private const EXTENSIONS=['js','mjs','cjs','css','woff','woff2','ttf','otf','eot','png','jpg','jpeg','gif','webp','avif','wasm','map','json'];

    public function __construct(private PDO $db,private CdnProviderRegistry $providers=new CdnProviderRegistry())
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
    }

    /** @return array{package:string,versions_processed:int,candidates_created:int,files_seen:int,files_skipped:int} */
    public function syncPackage(string $package,int $maxVersions=3,int $maxFilesPerVersion=50): array
    {
        if($maxVersions<1||$maxVersions>self::MAX_VERSIONS||$maxFilesPerVersion<1||$maxFilesPerVersion>self::MAX_FILES)
            throw new RuntimeException('jsDelivr sync limits are outside permitted bounds.');

        $p=$this->db->query("SELECT provider_id,enabled,policy_revision FROM resilience_cdn_providers WHERE provider_id IN ('npm','jsdelivr')");
        $providers=[];foreach($p->fetchAll() as $row)$providers[$row['provider_id']]=$row;
        if(!isset($providers['npm'],$providers['jsdelivr'])||(int)$providers['npm']['enabled']!==1||(int)$providers['jsdelivr']['enabled']!==1)
            throw new RuntimeException('npm and jsDelivr providers must both be enabled under reviewed policy.');

        $q=$this->db->prepare('SELECT payload_sha256,metadata_json FROM resilience_npm_package_metadata WHERE package_name=:package');
        $q->execute(['package'=>$package]);$npmSnapshot=$q->fetch();
        if(!$npmSnapshot||!is_string($npmSnapshot['metadata_json'])||
            !hash_equals((string)$npmSnapshot['payload_sha256'],hash('sha256',(string)$npmSnapshot['metadata_json'])))
            throw new RuntimeException('A verified npm package metadata snapshot is required.');
        try{$npm=json_decode((string)$npmSnapshot['metadata_json'],true,64,JSON_THROW_ON_ERROR);}
        catch(\JsonException){throw new RuntimeException('Stored npm package metadata is invalid.');}
        if(!is_array($npm)||($npm['name']??null)!==$package||!is_array($npm['versions']??null))
            throw new RuntimeException('Stored npm package metadata does not match the requested package.');

        $q=$this->db->prepare(
            "SELECT m.version,m.file_count,m.default_path,m.metadata_sha256,m.metadata_json
             FROM resilience_jsdelivr_package_metadata m
             JOIN resilience_cdn_artifacts a ON a.id=m.artifact_id
             WHERE m.package_name=:package AND a.provider_id='npm' AND a.path='package.tgz'
               AND ((a.state='discovered' AND a.redistribution_status='pending')
                 OR (a.state IN ('eligible_pending_ingestion','available_verified') AND a.redistribution_status='approved'))
             ORDER BY m.version DESC"
        );
        $q->execute(['package'=>$package]);$snapshots=[];
        foreach($q->fetchAll() as $row){
            if(!is_string($row['metadata_json'])||!hash_equals((string)$row['metadata_sha256'],hash('sha256',(string)$row['metadata_json'])))
                throw new RuntimeException('Stored jsDelivr metadata snapshot failed SHA-256 integrity verification.');
            try{$meta=json_decode((string)$row['metadata_json'],true,64,JSON_THROW_ON_ERROR);}
            catch(\JsonException){throw new RuntimeException('Stored jsDelivr metadata JSON is invalid.');}
            if(!is_array($meta)||($meta['type']??null)!=='npm'||($meta['name']??null)!==$package||
                ($meta['version']??null)!==$row['version']||!is_array($meta['files']??null)||!array_is_list($meta['files'])||count($meta['files'])!==(int)$row['file_count']||($meta['default']??null)!==$row['default_path'])
                throw new RuntimeException('Stored jsDelivr metadata does not match its exact package/version.');
            $snapshots[(string)$row['version']]=$meta;
        }
        if($snapshots===[])throw new RuntimeException('No durable jsDelivr metadata snapshots exist; run the metadata worker first.');

        $versions=$this->selectVersions($npm,array_keys($snapshots),$maxVersions);
        if($versions===[])throw new RuntimeException('No eligible exact versions have durable jsDelivr metadata snapshots.');
        [$namespace,$packageName]=$this->coordinate($package);
        $now=gmdate('c');$created=0;$seen=0;$skipped=0;$processed=0;

        foreach($versions as $version){
            $meta=$snapshots[$version];$remoteFiles=[];
            foreach($meta['files'] as $file){
                if(!is_array($file)||!is_string($file['name']??null))continue;
                if(!str_starts_with($file['name'],'/')||str_starts_with($file['name'],'//'))throw new RuntimeException('Stored jsDelivr file path is not a canonical package-relative path.');
                $remoteFiles[]=['path'=>substr($file['name'],1),'hash'=>(string)($file['sha256_base64']??''),'size'=>(int)($file['size']??-1)];
            }
            foreach(['js','css'] as $kind){
                $entryFile=$meta['entrypoints'][$kind]['file']??null;
                if($entryFile!==null&&(!is_string($entryFile)||!str_starts_with($entryFile,'/')||str_starts_with($entryFile,'//')))
                    throw new RuntimeException('Stored jsDelivr entrypoint path is not canonical.');
            }
            $entrypoints=[
                'js'=>isset($meta['entrypoints']['js']['file'])?substr((string)$meta['entrypoints']['js']['file'],1):null,
                'css'=>isset($meta['entrypoints']['css']['file'])?substr((string)$meta['entrypoints']['css']['file'],1):null,
            ];
            if(is_string($meta['default']??null)&&(!str_starts_with($meta['default'],'/')||str_starts_with($meta['default'],'//')))throw new RuntimeException('Stored jsDelivr default path is not canonical.');
            $default=is_string($meta['default']??null)?substr($meta['default'],1):null;
            $files=$this->selectStaticFiles($remoteFiles,$default,$entrypoints,$maxFilesPerVersion);
            $manifest=$npm['versions'][$version]??[];$license=$manifest['license']??null;
            $licenseId=is_string($license)&&strlen($license)<=120?$license:null;

            $this->db->beginTransaction();
            try{
                foreach($files as $file){
                    $source=$this->sourceUri($package,$version,$file['path']);
                    if(!$this->providers->allowsSourceUri('jsdelivr',$source))throw new RuntimeException('Generated jsDelivr source URI failed provider allowlist validation.');
                    $sri='sha256-'.$file['hash'];
                    $q=$this->db->prepare(
                        "SELECT id,source_uri,sri_sha256,state FROM resilience_cdn_artifacts
                         WHERE provider_id='jsdelivr' AND namespace=:namespace AND package_name=:package
                           AND version=:version AND path=:path LIMIT 1"
                    );
                    $q->execute(['namespace'=>$namespace,'package'=>$packageName,'version'=>$version,'path'=>$file['path']]);
                    $existing=$q->fetch();
                    if($existing){
                        if(!hash_equals((string)$existing['source_uri'],$source)||!hash_equals((string)($existing['sri_sha256']??''),$sri)){
                            $u=$this->db->prepare("UPDATE resilience_cdn_artifacts SET state='quarantined',updated_at=:now WHERE id=:id AND state IN ('discovered','eligible_pending_ingestion','available_verified')");
                            $u->execute(['now'=>$now,'id'=>$existing['id']]);
                            if($u->rowCount()===1){
                                $a=$this->db->prepare("INSERT INTO resilience_cdn_audit_events (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at) VALUES (:id,'jsdelivr','immutable_file_changed','provider-sync:jsdelivr','Upstream SHA-256 or source changed for an exact version; quarantined.',:policy,:metadata,:created)");
                                $a->execute(['id'=>$existing['id'],'policy'=>$providers['jsdelivr']['policy_revision'],'metadata'=>json_encode(['package'=>$package,'version'=>$version,'path'=>$file['path']],JSON_THROW_ON_ERROR),'created'=>$now]);
                            }
                        }else{
                            $this->db->prepare('UPDATE resilience_cdn_artifacts SET last_seen_upstream_at=:now,updated_at=:now WHERE id=:id')->execute(['now'=>$now,'id'=>$existing['id']]);
                        }
                        $seen++;continue;
                    }
                    $insert=$this->db->prepare(
                        "INSERT INTO resilience_cdn_artifacts
                         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
                          license_evidence_uri,attribution_text,redistribution_status,state,media_type,byte_size,
                          sha256,sri_sha256,sri_sha384,sri_sha512,object_key,retrieved_at,verified_at,
                          last_seen_upstream_at,created_at,updated_at)
                         VALUES (:id,'jsdelivr',:namespace,:package,:version,:path,:version,:source,:license,
                          NULL,NULL,'pending','discovered',NULL,NULL,NULL,:sri,NULL,NULL,NULL,NULL,NULL,:now,:now,:now)"
                    );
                    $insert->execute(['id'=>self::uuid(),'namespace'=>$namespace,'package'=>$packageName,'version'=>$version,
                        'path'=>$file['path'],'source'=>$source,'license'=>$licenseId,'sri'=>$sri,'now'=>$now]);
                    $created+=$insert->rowCount();$seen++;
                }
                $audit=$this->db->prepare(
                    "INSERT INTO resilience_cdn_audit_events (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
                     VALUES (NULL,'jsdelivr','catalog_version_synced','provider-sync:jsdelivr',:reason,:policy,:metadata,:created)"
                );
                $audit->execute(['reason'=>'Durable jsDelivr npm metadata converted to rights-pending static-file candidates.',
                    'policy'=>$providers['jsdelivr']['policy_revision'],
                    'metadata'=>json_encode(['package'=>$package,'version'=>$version,'files_seen'=>count($remoteFiles),
                        'static_candidates'=>count($files),'default'=>$default,'entrypoints'=>$entrypoints],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
                    'created'=>$now]);
                $this->db->commit();
            }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
            $processed++;$skipped+=max(0,count($remoteFiles)-count($files));
        }
        return ['package'=>$package,'versions_processed'=>$processed,'candidates_created'=>$created,'files_seen'=>$seen,'files_skipped'=>$skipped];
    }

    private function selectVersions(array $npm,array $available,int $limit): array
    {
        $set=array_fill_keys($available,true);$selected=[];$latest=$npm['dist-tags']['latest']??null;
        if(is_string($latest)&&isset($set[$latest],$npm['versions'][$latest])&&$this->validVersion($latest))$selected[]=$latest;
        $versions=[];
        foreach(array_keys($npm['versions']) as $v)if(is_string($v)&&isset($set[$v])&&$this->validVersion($v)&&!str_contains($v,'-'))$versions[]=$v;
        usort($versions,static fn(string $a,string $b):int=>version_compare($b,$a));
        foreach($versions as $v){if(!in_array($v,$selected,true))$selected[]=$v;if(count($selected)>=$limit)break;}
        return array_slice($selected,0,$limit);
    }

    private function selectStaticFiles(array $files,?string $default,array $entrypoints,int $limit): array
    {
        $map=[];$caseSeen=[];
        foreach($files as $f){
            if(!is_string($f['path']??null)||!$this->validFilePath($f['path'])||!is_string($f['hash']??null)||
                !is_int($f['size']??null)||$f['size']<1||$f['size']>self::MAX_FILE_BYTES)continue;
            if(!in_array(strtolower(pathinfo($f['path'],PATHINFO_EXTENSION)),self::EXTENSIONS,true))continue;
            $hash=base64_decode($f['hash'],true);if($hash===false||strlen($hash)!==32)continue;
            $fold=strtolower($f['path']);
            if(isset($caseSeen[$fold])&&$caseSeen[$fold]!==$f['path'])throw new RuntimeException('jsDelivr static file manifest contains case-colliding paths.');
            $caseSeen[$fold]=$f['path'];$map[$f['path']]=$f;
        }
        $priority=[];foreach([$entrypoints['js']??null,$entrypoints['css']??null,$default] as $p)if(is_string($p)&&isset($map[$p]))$priority[]=$p;
        $paths=array_values(array_unique(array_merge($priority,array_keys($map))));
        return array_slice(array_map(static fn(string $p):array=>$map[$p],$paths),0,$limit);
    }

    private function sourceUri(string $package,string $version,string $file): string
    {
        [$scope,$name]=$this->coordinate($package);
        $pkg=$scope!==''?rawurlencode($scope).'/'.rawurlencode($name).'@'.rawurlencode($version):rawurlencode($name).'@'.rawurlencode($version);
        return 'https://cdn.jsdelivr.net/npm/'.$pkg.'/'.implode('/',array_map('rawurlencode',explode('/',$file)));
    }

    private function coordinate(string $package): array
    {
        if(str_starts_with($package,'@')){[$scope,$name]=explode('/',$package,2);return [$scope,$name];}
        return ['',$package];
    }

    private function validFilePath(string $p): bool
    {
        if($p===''||strlen($p)>1024||str_starts_with($p,'/')||str_contains($p,'\\')||
            preg_match('/[\\x00-\\x1F\\x7F]/',$p)||preg_match('/%(?:2f|5c|25)/i',$p))return false;
        foreach(explode('/',$p) as $s)if($s===''||$s==='.'||$s==='..')return false;
        return true;
    }

    private function validVersion(string $v): bool
    {
        return strlen($v)<=160&&(bool)preg_match('#^(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)(?:-[0-9A-Za-z.-]+)?(?:\\+[0-9A-Za-z.-]+)?$#D',$v);
    }

    private static function uuid(): string
    {
        $b=random_bytes(16);$b[6]=chr((ord($b[6])&15)|64);$b[8]=chr((ord($b[8])&63)|128);$h=bin2hex($b);
        return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20);
    }
}
