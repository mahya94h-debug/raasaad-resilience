<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;

final class GoogleFontsAvailabilityService
{
    private const CDN_HOST='cdn.raasaad.ir';

    public function __construct(private PDO $db,private ContentAddressedFilesystemStore $store)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
    }

    public function family(array $query,array $headers): array
    {
        if(!$this->cdnHost($headers)) return $this->response(421,['error'=>'cdn_host_required']);
        $family=is_string($query['family']??null)?trim($query['family']):'';
        if(strlen($family)>160 || !preg_match('/^[\\p{L}\\p{N}][\\p{L}\\p{N} ._-]{1,159}$/uD',$family)) {
            return $this->response(422,['error'=>'invalid_font_family']);
        }
        $enabled=$this->db->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='google-fonts'")->fetchColumn();
        if((int)$enabled!==1) return $this->response(404,['error'=>'font_family_not_found']);

        $snapshots=$this->db->prepare(
            "SELECT css_sha256,family_name,weights_json,italic,display_value,metadata_json,fetched_at
             FROM resilience_google_fonts_snapshots
             WHERE family_name=:family ORDER BY fetched_at DESC,css_sha256 DESC LIMIT 10"
        );
        $snapshots->execute(['family'=>$family]);
        $rows=$snapshots->fetchAll();
        if($rows===[]) return $this->response(404,['error'=>'font_family_not_found']);

        $versions=[];
        foreach($rows as $snapshot) {
            $metadata=json_decode((string)$snapshot['metadata_json'],true);
            $faces=$metadata['font_faces']??null;
            if(!is_array($metadata) || ($metadata['family']??null)!==$family ||
                ($metadata['css_sha256']??null)!==$snapshot['css_sha256'] ||
                !is_array($faces) || !array_is_list($faces) || count($faces)<1 || count($faces)>256) {
                continue;
            }
            $faceResults=[];
            $available=0;
            foreach($faces as $face) {
                if(!is_array($face) || ($face['family']??null)!==$family ||
                    ($face['format']??null)!=='woff2' || !is_string($face['source_uri']??null)) {
                    $faceResults[]=['available'=>false];
                    continue;
                }
                $parts=parse_url($face['source_uri']);
                if(!is_array($parts) || strtolower((string)($parts['scheme']??''))!=='https' ||
                    strtolower((string)($parts['host']??''))!=='fonts.gstatic.com' ||
                    isset($parts['port']) || isset($parts['user']) || isset($parts['pass']) ||
                    isset($parts['query']) || isset($parts['fragment']) ||
                    !preg_match('~/((?:v[0-9]{1,12}))/([^/]+\\.woff2)$~D',(string)($parts['path']??''),$match)) {
                    $faceResults[]=['available'=>false];
                    continue;
                }
                $artifactQuery=$this->db->prepare(
                    "SELECT source_uri,sha256,object_key,byte_size,media_type
                     FROM resilience_cdn_artifacts
                     WHERE provider_id='google-fonts' AND package_name=:family AND version=:version AND path=:path
                       AND state='available_verified' AND redistribution_status='approved'
                     LIMIT 1"
                );
                $artifactQuery->execute(['family'=>$family,'version'=>$match[1],'path'=>$match[2]]);
                $artifact=$artifactQuery->fetch();
                $isAvailable=$artifact && hash_equals((string)$face['source_uri'],(string)$artifact['source_uri']) &&
                    $artifact['media_type']==='font/woff2' && (int)$artifact['byte_size']>=4 &&
                    preg_match('/^[a-f0-9]{64}$/D',(string)$artifact['sha256']) &&
                    hash_equals((string)$artifact['sha256'],(string)$artifact['object_key']) &&
                    $this->store->verify((string)$artifact['sha256']) &&
                    $this->store->isPresent((string)$artifact['sha256'],(int)$artifact['byte_size']);
                if($isAvailable) $available++;
                $faceResults[]=[
                    'style'=>is_string($face['style']??null)?$face['style']:'normal',
                    'weight'=>is_string($face['weight']??null)?$face['weight']:'400',
                    'unicodeRange'=>is_string($face['unicode_range']??null)?$face['unicode_range']:null,
                    'available'=>(bool)$isAvailable,
                ];
            }
            $complete=$available===count($faces) && count($faceResults)===count($faces);
            $versions[]=[
                'cssSha256'=>$snapshot['css_sha256'],
                'weights'=>json_decode((string)$snapshot['weights_json'],true)?:[],
                'italic'=>(bool)$snapshot['italic'],
                'display'=>$snapshot['display_value'],
                'faces'=>['total'=>count($faces),'available'=>$available,'complete'=>$complete,'items'=>$faceResults],
                'stylesheetUrl'=>$complete
                    ?'https://cdn.raasaad.ir/fonts/google/'.rawurlencode($family).'/'.$snapshot['css_sha256'].'.css'
                    :null,
                'fetchedAt'=>$snapshot['fetched_at'],
            ];
        }
        if($versions===[]) return $this->response(503,['error'=>'font_metadata_unavailable']);
        return $this->response(200,['family'=>$family,'providerEnabled'=>true,'versions'=>$versions]);
    }

    private function cdnHost(array $headers): bool
    {
        foreach($headers as $key=>$value) {
            if(strtolower((string)$key)==='host' && is_string($value)) {
                return strtolower(trim(explode(':',$value,2)[0]))===self::CDN_HOST;
            }
        }
        return false;
    }

    private function response(int $status,array $body): array
    {
        return ['status'=>$status,'headers'=>['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'no-store'],'body'=>$body];
    }
}
