<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;
use Throwable;

final class GoogleFontsDiscoveryService
{
    public function __construct(private PDO $db,private GoogleFontsCssConnector $connector)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
    }

    /** @param list<int> $weights
     * @return array{status:string,family:string,css_sha256:?string,assets_created:int,conflicts:int,assets_seen:int}
     */
    public function discover(string $family,array $weights=[400],bool $italic=false,string $display='swap'): array
    {
        $enabled=$this->db->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='google-fonts'")->fetchColumn();
        if((int)$enabled!==1) {
            return ['status'=>'disabled','family'=>$family,'css_sha256'=>null,'assets_created'=>0,'conflicts'=>0,'assets_seen'=>0];
        }
        $metadata=$this->connector->fetchFamily($family,$weights,$italic,$display);
        $json=json_encode($metadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        if(strlen($json)>2097152) throw new RuntimeException('Google Fonts normalized metadata exceeds its storage limit.');
        $now=gmdate('c');
        $created=0;$conflicts=0;$seen=0;
        $this->db->beginTransaction();
        try {
            $snapshot=$this->db->prepare(
                "INSERT OR IGNORE INTO resilience_google_fonts_snapshots
                 (css_sha256,family_name,weights_json,italic,display_value,css_bytes,metadata_json,fetched_at,created_at,updated_at)
                 VALUES (:sha,:family,:weights,:italic,:display,:bytes,:metadata,:fetched,:created,:updated)"
            );
            $snapshot->execute([
                'sha'=>$metadata['css_sha256'],'family'=>$family,
                'weights'=>json_encode($metadata['weights'],JSON_THROW_ON_ERROR),
                'italic'=>$italic?1:0,'display'=>$display,'bytes'=>$metadata['css_bytes'],
                'metadata'=>$json,'fetched'=>$now,'created'=>$now,'updated'=>$now,
            ]);
            $policy=(string)$this->db->query("SELECT policy_revision FROM resilience_cdn_providers WHERE provider_id='google-fonts'")->fetchColumn();
            foreach($metadata['font_faces'] as $face) {
                $parts=parse_url($face['source_uri']);
                $path=(string)($parts['path']??'');
                if(!preg_match('~/((?:v[0-9]+))/([^/]+\.woff2)$~D',$path,$match)) {
                    throw new RuntimeException('Google Fonts source path lacks an immutable family version and WOFF2 filename.');
                }
                $version=$match[1];
                $filename=$match[2];
                if(strlen($filename)+strlen($version)+1>240) throw new RuntimeException('Google Fonts immutable reference exceeds the artifact coordinate limit.');
                $id=$this->uuid();
                $insert=$this->db->prepare(
                    "INSERT OR IGNORE INTO resilience_cdn_artifacts
                     (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,
                      redistribution_status,state,last_seen_upstream_at,created_at,updated_at)
                     VALUES (:id,'google-fonts','',:family,:version,:path,:ref,:source,
                      'pending','discovered',:seen,:created,:updated)"
                );
                $insert->execute([
                    'id'=>$id,'family'=>$family,'version'=>$version,'path'=>$filename,
                    'ref'=>$version.'/'.$filename,'source'=>$face['source_uri'],
                    'seen'=>$now,'created'=>$now,'updated'=>$now,
                ]);
                if($insert->rowCount()===1) {
                    $created++;
                    $audit=$this->db->prepare(
                        "INSERT INTO resilience_cdn_audit_events
                         (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
                         VALUES (:artifact,'google-fonts','google_font_asset_discovered','google-fonts-css2',
                           'Explicit Google Fonts CSS2 request yielded a WOFF2 candidate; rights remain pending.',
                           :policy,:metadata,:created)"
                    );
                    $audit->execute([
                        'artifact'=>$id,'policy'=>$policy,
                        'metadata'=>json_encode([
                            'family'=>$family,'version'=>$version,'path'=>$filename,
                            'style'=>$face['style'],'weight'=>$face['weight'],'unicode_range'=>$face['unicode_range'],
                            'css_sha256'=>$metadata['css_sha256'],
                        ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
                        'created'=>$now,
                    ]);
                } else {
                    $existingQuery=$this->db->prepare(
                        "SELECT id,source_uri,state,redistribution_status FROM resilience_cdn_artifacts
                         WHERE provider_id='google-fonts' AND namespace='' AND package_name=:family
                           AND version=:version AND path=:path"
                    );
                    $existingQuery->execute(['family'=>$family,'version'=>$version,'path'=>$filename]);
                    $existing=$existingQuery->fetch();
                    if($existing && !hash_equals((string)$existing['source_uri'],(string)$face['source_uri'])) {
                        $nextState=in_array($existing['state'],['discovered','eligible_pending_ingestion'],true)
                            ?'quarantined':($existing['state']==='available_verified'?'stale':$existing['state']);
                        if($nextState!==$existing['state']) {
                            $this->db->prepare("UPDATE resilience_cdn_artifacts SET state=:state,updated_at=:updated WHERE id=:id")
                                ->execute(['state'=>$nextState,'updated'=>$now,'id'=>$existing['id']]);
                        }
                        $this->db->prepare(
                            "INSERT INTO resilience_cdn_audit_events
                             (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
                             VALUES (:artifact,'google-fonts','google_font_source_conflict','google-fonts-css2',
                               'An existing Google Fonts family/version/file coordinate changed its upstream source URI.',
                               :policy,:metadata,:created)"
                        )->execute([
                            'artifact'=>$existing['id'],'policy'=>$policy,
                            'metadata'=>json_encode(['family'=>$family,'version'=>$version,'path'=>$filename,
                                'new_source'=>$face['source_uri'],'state_after'=>$nextState],
                                JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
                            'created'=>$now,
                        ]);
                        $conflicts++;
                    }
                }
                $seen++;
            }
            $this->db->commit();
        } catch(Throwable $e) {
            if($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        return [
            'status'=>'ok','family'=>$family,'css_sha256'=>$metadata['css_sha256'],
            'assets_created'=>$created,'conflicts'=>$conflicts,'assets_seen'=>$seen,
        ];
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
