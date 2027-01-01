<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;
use Throwable;

final class NpmTarballCandidateService
{
    private const MAX_VERSIONS_PER_PACKAGE = 25;

    public function __construct(private PDO $db)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    /** @return array{status:string,packages:int,candidates:int,skipped:int,remaining:int} */
    public function syncBatch(int $limit = 10, int $maxVersionsPerPackage = self::MAX_VERSIONS_PER_PACKAGE): array
    {
        if ($limit < 1 || $limit > 100 || $maxVersionsPerPackage < 1 || $maxVersionsPerPackage > self::MAX_VERSIONS_PER_PACKAGE) {
            throw new RuntimeException('npm candidate batch limits are outside the allowed bounds.');
        }
        $enabled = $this->db->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='npm'")->fetchColumn();
        if ((int) $enabled !== 1) {
            return ['status'=>'disabled','packages'=>0,'candidates'=>0,'conflicts'=>0,'skipped'=>0,'remaining'=>0];
        }
        $query = $this->db->prepare(
            "SELECT m.package_name,m.last_change_seq,m.payload_sha256,m.metadata_json
             FROM resilience_npm_package_metadata m
             JOIN resilience_npm_change_queue q ON q.package_name=m.package_name
             LEFT JOIN resilience_npm_candidate_sync s ON s.package_name=m.package_name
             WHERE q.is_deleted=0 AND q.status='metadata_fetched'
               AND (s.package_name IS NULL OR s.metadata_sha256<>m.payload_sha256)
             ORDER BY m.fetched_at ASC,m.package_name ASC LIMIT :limit"
        );
        $query->bindValue(':limit',$limit,PDO::PARAM_INT);
        $query->execute();
        $packages=$query->fetchAll();
        $candidateCount=0;
        $conflicts=0;
        $skipped=0;
        foreach ($packages as $package) {
            try {
                $metadata=json_decode((string)$package['metadata_json'],true,64,JSON_THROW_ON_ERROR);
                if (!is_array($metadata) || ($metadata['name']??null)!==$package['package_name'] ||
                    !isset($metadata['versions']) || !is_array($metadata['versions'])) {
                    throw new RuntimeException('Stored npm metadata has an invalid shape.');
                }
                $versions=$metadata['versions'];
                $latest=$metadata['dist-tags']['latest']??null;
                $versionNames=array_keys($versions);
                usort($versionNames,static function(string $a,string $b) use ($latest): int {
                    if ($a===$latest) { return -1; }
                    if ($b===$latest) { return 1; }
                    return version_compare($b,$a);
                });
                $versionNames=array_slice($versionNames,0,$maxVersionsPerPackage);
                $now=gmdate('c');
                $this->db->beginTransaction();
                try {
                    $fresh=$this->db->prepare(
                        "SELECT 1 FROM resilience_npm_change_queue
                         WHERE package_name=:name AND last_change_seq=:seq AND is_deleted=0 AND status='metadata_fetched'"
                    );
                    $fresh->execute(['name'=>$package['package_name'],'seq'=>$package['last_change_seq']]);
                    if (!$fresh->fetchColumn()) {
                        $this->db->commit();
                        continue;
                    }
                    $createdForPackage=0;
                    $skippedForPackage=0;
                    foreach ($versionNames as $version) {
                        $manifest=$versions[$version]??null;
                        if (!is_array($manifest) || !is_string($version) || !$this->validVersion($version) ||
                            ($manifest['name']??null)!==$package['package_name'] || ($manifest['version']??null)!==$version) {
                            $skippedForPackage++;
                            continue;
                        }
                        $dist=$manifest['dist']??null;
                        if (!is_array($dist) || !is_string($dist['tarball']??null) ||
                            !$this->validTarballUri($dist['tarball'])) {
                            $skippedForPackage++;
                            continue;
                        }
                        $sri=$this->strongestSri($dist['integrity']??null);
                        if ($sri===null) {
                            $skippedForPackage++;
                            continue;
                        }
                        [$namespace,$name]=$this->coordinate((string)$package['package_name']);
                        $id=$this->uuid();
                        $insert=$this->db->prepare(
                            "INSERT OR IGNORE INTO resilience_cdn_artifacts
                             (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,
                              redistribution_status,state,sri_sha256,sri_sha384,sri_sha512,
                              last_seen_upstream_at,created_at,updated_at)
                             VALUES (:id,'npm',:namespace,:name,:version,'package.tgz',:ref,:source,
                              'pending','discovered',:sri256,:sri384,:sri512,:seen,:created,:updated)"
                        );
                        $insert->execute([
                            'id'=>$id,'namespace'=>$namespace,'name'=>$name,'version'=>$version,'ref'=>$version,
                            'source'=>$dist['tarball'],'sri256'=>$sri['sha256'],'sri384'=>$sri['sha384'],
                            'sri512'=>$sri['sha512'],'seen'=>$now,'created'=>$now,'updated'=>$now,
                        ]);
                        if ($insert->rowCount()===0) {
                            $existingQuery=$this->db->prepare(
                                "SELECT id,source_uri,sri_sha256,sri_sha384,sri_sha512,state
                                 FROM resilience_cdn_artifacts
                                 WHERE provider_id='npm' AND namespace=:namespace AND package_name=:name
                                   AND version=:version AND path='package.tgz'"
                            );
                            $existingQuery->execute(['namespace'=>$namespace,'name'=>$name,'version'=>$version]);
                            $existing=$existingQuery->fetch();
                            if ($existing && ((string)$existing['source_uri']!==$dist['tarball'] ||
                                ($existing['sri_sha256']??null)!==$sri['sha256'] ||
                                ($existing['sri_sha384']??null)!==$sri['sha384'] ||
                                ($existing['sri_sha512']??null)!==$sri['sha512'])) {
                                if (in_array($existing['state'],['discovered','eligible_pending_ingestion'],true)) {
                                    $this->db->prepare(
                                        "UPDATE resilience_cdn_artifacts SET state='quarantined',updated_at=:updated
                                         WHERE id=:id AND state IN ('discovered','eligible_pending_ingestion')"
                                    )->execute(['updated'=>$now,'id'=>$existing['id']]);
                                }
                                $conflictAudit=$this->db->prepare(
                                    "INSERT INTO resilience_cdn_audit_events
                                     (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
                                     VALUES (:artifact,'npm','npm_version_metadata_conflict','npm-metadata-worker',
                                      'An immutable npm version changed its source URI or upstream integrity metadata.',
                                      (SELECT policy_revision FROM resilience_cdn_providers WHERE provider_id='npm'),
                                      :metadata,:created)"
                                );
                                $conflictAudit->execute([
                                    'artifact'=>$existing['id'],
                                    'metadata'=>json_encode([
                                        'package'=>$package['package_name'],'version'=>$version,
                                        'metadata_sha256'=>$package['payload_sha256'],
                                        'previous_state'=>$existing['state'],
                                        'previous_source_uri'=>$existing['source_uri'],
                                        'observed_source_uri'=>$dist['tarball'],
                                        'downloaded'=>false,
                                    ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
                                    'created'=>$now,
                                ]);
                                $conflicts++;
                            }
                        }
                        if ($insert->rowCount()===1) {
                            $createdForPackage++;
                            $audit=$this->db->prepare(
                                "INSERT INTO resilience_cdn_audit_events
                                 (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
                                 VALUES (:artifact,'npm','tarball_candidate_discovered','npm-metadata-worker',
                                  'Exact npm version metadata passed coordinate, source and strong-integrity checks.',
                                  (SELECT policy_revision FROM resilience_cdn_providers WHERE provider_id='npm'),
                                  :metadata,:created)"
                            );
                            $audit->execute([
                                'artifact'=>$id,
                                'metadata'=>json_encode([
                                    'package'=>$package['package_name'],'version'=>$version,
                                    'metadata_sha256'=>$package['payload_sha256'],
                                    'upstream_integrity'=>$sri['selected'],
                                    'rights_status'=>'pending','downloaded'=>false,
                                ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
                                'created'=>$now,
                            ]);
                        }
                    }
                    $save=$this->db->prepare(
                        "INSERT INTO resilience_npm_candidate_sync
                         (package_name,last_change_seq,metadata_sha256,versions_considered,candidates_created,versions_skipped,created_at,updated_at)
                         VALUES (:name,:seq,:sha,:considered,:created_count,:skipped,:created,:updated)
                         ON CONFLICT(package_name) DO UPDATE SET
                           last_change_seq=excluded.last_change_seq,metadata_sha256=excluded.metadata_sha256,
                           versions_considered=excluded.versions_considered,candidates_created=excluded.candidates_created,
                           versions_skipped=excluded.versions_skipped,updated_at=excluded.updated_at"
                    );
                    $save->execute([
                        'name'=>$package['package_name'],'seq'=>$package['last_change_seq'],
                        'sha'=>$package['payload_sha256'],'considered'=>count($versionNames),
                        'created_count'=>$createdForPackage,'skipped'=>$skippedForPackage,
                        'created'=>$now,'updated'=>$now,
                    ]);
                    $this->db->commit();
                    $candidateCount+=$createdForPackage;
                    $skipped+=$skippedForPackage;
                } catch (Throwable $e) {
                    if ($this->db->inTransaction()) { $this->db->rollBack(); }
                    throw $e;
                }
            } catch (Throwable $e) {
                $skipped++;
            }
        }
        $remaining=(int)$this->db->query(
            "SELECT COUNT(*) FROM resilience_npm_package_metadata m
             JOIN resilience_npm_change_queue q ON q.package_name=m.package_name
             LEFT JOIN resilience_npm_candidate_sync s ON s.package_name=m.package_name
             WHERE q.is_deleted=0 AND q.status='metadata_fetched'
               AND (s.package_name IS NULL OR s.metadata_sha256<>m.payload_sha256)"
        )->fetchColumn();
        return ['status'=>'ok','packages'=>count($packages),'candidates'=>$candidateCount,'conflicts'=>$conflicts,'skipped'=>$skipped,'remaining'=>$remaining];
    }

    /** @return array{sha256:?string,sha384:?string,sha512:?string,selected:string}|null */
    private function strongestSri(mixed $integrity): ?array
    {
        if (!is_string($integrity) || strlen($integrity)>4096) { return null; }
        $found=[];
        foreach (preg_split('/\\s+/',trim($integrity)) ?: [] as $token) {
            if (!preg_match('/^(sha256|sha384|sha512)-([A-Za-z0-9+\\/]+={0,2})(?:\\?[A-Za-z0-9._~-]+)?$/D',$token,$match)) { continue; }
            $raw=base64_decode($match[2],true);
            $length=['sha256'=>32,'sha384'=>48,'sha512'=>64][$match[1]];
            if ($raw===false || strlen($raw)!==$length) { continue; }
            $found[$match[1]]=$match[1].'-'.base64_encode($raw);
        }
        foreach (['sha512','sha384','sha256'] as $algorithm) {
            if (isset($found[$algorithm])) {
                return ['sha256'=>$found['sha256']??null,'sha384'=>$found['sha384']??null,
                    'sha512'=>$found['sha512']??null,'selected'=>$found[$algorithm]];
            }
        }
        return null;
    }

    private function validTarballUri(string $uri): bool
    {
        if (strlen($uri)>2048 || trim($uri)!==$uri) { return false; }
        $parts=parse_url($uri);
        if (!is_array($parts) || strtolower((string)($parts['scheme']??''))!=='https' ||
            strtolower((string)($parts['host']??''))!=='registry.npmjs.org' ||
            (isset($parts['port']) && $parts['port']!==443) || isset($parts['user']) ||
            isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) { return false; }
        $path=(string)($parts['path']??'');
        return $path!=='' && str_starts_with($path,'/') && !preg_match('/%(?!2f)/i',$path) &&
            App::validRelativePath(str_ireplace('%2f','/',$path));
    }

    private function validVersion(string $version): bool
    {
        return strlen($version)<=160 && (bool)preg_match(
            '/^(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)(?:-[0-9A-Za-z.-]+)?(?:\\+[0-9A-Za-z.-]+)?$/D',
            $version
        );
    }

    /** @return array{string,string} */
    private function coordinate(string $package): array
    {
        if (str_starts_with($package,'@')) {
            [$scope,$name]=explode('/',$package,2);
            return [$scope,$name];
        }
        return ['', $package];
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
