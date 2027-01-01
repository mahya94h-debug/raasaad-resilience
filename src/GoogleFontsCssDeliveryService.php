<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use JsonException;

final class GoogleFontsCssDeliveryService
{
    private const CDN_HOST='cdn.raasaad.ir';

    public function __construct(private PDO $db,private ContentAddressedFilesystemStore $store)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
    }

    public function serve(string $family,string $cssHash,string $method,array $headers): array
    {
        $host=strtolower(trim(explode(':',$this->header($headers,'host'),2)[0]));
        if($host!==self::CDN_HOST) return $this->response(421,'cdn_host_required');
        if($method==='OPTIONS') return ['status'=>204,'headers'=>$this->corsHeaders(),'body'=>''];
        if(!in_array($method,['GET','HEAD'],true)) return $this->response(405,'method_not_allowed',['Allow'=>'GET, HEAD, OPTIONS']);
        if(preg_match('/%(?:2f|5c|00)/i',$family)) return $this->response(404,'not_found');
        $family=rawurldecode($family);
        $cssHash=strtolower(rawurldecode($cssHash));
        if(strlen($family)>160 || !preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._-]{0,159}$/uD',$family) ||
            !preg_match('/^[a-f0-9]{64}$/D',$cssHash)) return $this->response(404,'not_found');
        $enabled=$this->db->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='google-fonts'")->fetchColumn();
        if((int)$enabled!==1) return $this->response(404,'not_found');
        $snapshot=$this->db->prepare(
            "SELECT family_name,css_sha256,metadata_json FROM resilience_google_fonts_snapshots
             WHERE family_name=:family AND css_sha256=:hash LIMIT 1"
        );
        $snapshot->execute(['family'=>$family,'hash'=>$cssHash]);
        $row=$snapshot->fetch();
        if(!$row) return $this->response(404,'font_stylesheet_not_found');
        try {
            $metadata=json_decode((string)$row['metadata_json'],true,32,JSON_THROW_ON_ERROR);
        } catch(JsonException) {
            return $this->response(503,'font_metadata_unavailable',['Cache-Control'=>'no-store']);
        }
        $faces=$metadata['font_faces']??null;
        if(($metadata['family']??null)!==$family || ($metadata['css_sha256']??null)!==$cssHash ||
            !is_array($faces) || !array_is_list($faces) || count($faces)<1 || count($faces)>256) {
            return $this->response(503,'font_metadata_unavailable',['Cache-Control'=>'no-store']);
        }

        $css='';
        foreach($faces as $face) {
            if(!is_array($face) || ($face['family']??null)!==$family || ($face['format']??null)!=='woff2' ||
                !is_string($face['source_uri']??null) ||
                !is_string($face['style']??null) || !in_array($face['style'],['normal','italic','oblique'],true) ||
                !is_string($face['weight']??null) || !preg_match('/^[0-9. ]{1,32}$/D',$face['weight']) ||
                !is_string($face['display']??null) || !in_array($face['display'],['auto','block','swap','fallback','optional'],true) ||
                (($face['unicode_range']??null)!==null &&
                    (!is_string($face['unicode_range']) || !preg_match('/^U\+[0-9A-F?,-]+(?:\s*,\s*U\+[0-9A-F?,-]+)*$/iD',$face['unicode_range'])))) {
                return $this->response(503,'font_metadata_unavailable',['Cache-Control'=>'no-store']);
            }
            $parts=parse_url($face['source_uri']);
            if(!is_array($parts) || strtolower((string)($parts['scheme']??''))!=='https' ||
                strtolower((string)($parts['host']??''))!=='fonts.gstatic.com' ||
                isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass']) ||
                isset($parts['port'])) {
                return $this->response(503,'font_metadata_unavailable',['Cache-Control'=>'no-store']);
            }
            $path=(string)($parts['path']??'');
            if(!preg_match('~/((?:v[0-9]{1,12}))/([^/]+\.woff2)$~D',$path,$match) ||
                !App::validRelativePath($path)) {
                return $this->response(503,'font_metadata_unavailable',['Cache-Control'=>'no-store']);
            }
            $version=$match[1];
            $filename=$match[2];
            $artifactQuery=$this->db->prepare(
                "SELECT id,source_uri,sha256,object_key,byte_size,media_type
                 FROM resilience_cdn_artifacts
                 WHERE provider_id='google-fonts' AND package_name=:family AND version=:version AND path=:path
                   AND state='available_verified' AND redistribution_status='approved'
                 LIMIT 1"
            );
            $artifactQuery->execute(['family'=>$family,'version'=>$version,'path'=>$filename]);
            $artifact=$artifactQuery->fetch();
            if(!$artifact) return $this->response(503,'font_assets_not_fully_available',['Cache-Control'=>'no-store','Retry-After'=>'60']);
            $digest=(string)$artifact['sha256'];
            $bytes=(int)$artifact['byte_size'];
            if(!hash_equals((string)$face['source_uri'],(string)$artifact['source_uri']) ||
                !preg_match('/^[a-f0-9]{64}$/D',$digest) || !hash_equals($digest,(string)$artifact['object_key']) ||
                $bytes<4 || $artifact['media_type']!=='font/woff2' ||
                !$this->store->verify($digest) || !$this->store->isPresent($digest,$bytes)) {
                $this->quarantineMissingObject($artifact);
                return $this->response(503,'font_assets_not_fully_available',['Cache-Control'=>'no-store','Retry-After'=>'60']);
            }
            $url='https://cdn.raasaad.ir/fonts/google/'.rawurlencode($family).'/'.$version.'/'.rawurlencode($filename);
            $css.="@font-face {\n";
            $css.="  font-family: '".$family."';\n";
            $css.="  font-style: ".$face['style'].";\n";
            $css.="  font-weight: ".$face['weight'].";\n";
            $css.="  font-display: ".$face['display'].";\n";
            $css.="  src: url('".$url."') format('woff2');\n";
            if(is_string($face['unicode_range']??null) && $face['unicode_range']!=='') {
                $css.="  unicode-range: ".$face['unicode_range'].";\n";
            }
            $css.="}\n";
        }
        if($css==='') return $this->response(503,'font_assets_not_fully_available',['Cache-Control'=>'no-store']);
        $etag='"'.hash('sha256',$css).'"';
        $responseHeaders=$this->corsHeaders()+[
            'Content-Type'=>'text/css; charset=utf-8',
            'Cache-Control'=>'public, max-age=300, must-revalidate',
            'ETag'=>$etag,
            'Content-Length'=>(string)strlen($css),
        ];
        $clientEtags=array_map('trim',explode(',',$this->header($headers,'if-none-match')));
        if(in_array($etag,$clientEtags,true) || in_array('*',$clientEtags,true)) {
            return ['status'=>304,'headers'=>$responseHeaders,'body'=>''];
        }
        return ['status'=>200,'headers'=>$responseHeaders,'body'=>$method==='HEAD'?'':$css];
    }

    private function quarantineMissingObject(array $artifact): void
    {
        $now=gmdate('c');
        $this->db->beginTransaction();
        try {
            $update=$this->db->prepare(
                "UPDATE resilience_cdn_artifacts SET state='quarantined',updated_at=:updated
                 WHERE id=:id AND state='available_verified' AND redistribution_status='approved'"
            );
            $update->execute(['updated'=>$now,'id'=>$artifact['id']]);
            if($update->rowCount()===1) {
                $this->db->prepare(
                    "INSERT INTO resilience_cdn_audit_events
                     (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
                     VALUES (:artifact,'google-fonts','object_missing','google-fonts-css-edge',
                       'Verified WOFF2 object missing or size/digest binding mismatch.',
                       'google-fonts-css-v1','{}',:created)"
                )->execute(['artifact'=>$artifact['id'],'created'=>$now]);
            }
            $this->db->commit();
        } catch(\Throwable $e) {
            if($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function header(array $headers,string $name): string
    {
        foreach($headers as $key=>$value) if(strtolower((string)$key)===strtolower($name) && is_string($value)) return $value;
        return '';
    }

    private function corsHeaders(): array
    {
        return [
            'Access-Control-Allow-Origin'=>'*',
            'Access-Control-Allow-Methods'=>'GET, HEAD, OPTIONS',
            'Access-Control-Allow-Headers'=>'If-None-Match',
            'Access-Control-Expose-Headers'=>'ETag, Content-Length',
            'Cross-Origin-Resource-Policy'=>'cross-origin',
            'X-Content-Type-Options'=>'nosniff',
        ];
    }

    private function response(int $status,string $error,array $headers=[]): array
    {
        return ['status'=>$status,'headers'=>$headers+['Content-Type'=>'application/json','Cache-Control'=>'no-store']+$this->corsHeaders(),
            'body'=>json_encode(['error'=>$error],JSON_UNESCAPED_SLASHES)];
    }
}
