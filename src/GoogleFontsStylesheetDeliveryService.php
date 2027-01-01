<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;

final class GoogleFontsStylesheetDeliveryService
{
    private const CDN_HOST='cdn.raasaad.ir';
    private const DISPLAYS=['auto','block','swap','fallback','optional'];

    public function __construct(private PDO $db,private ContentAddressedFilesystemStore $store)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
    }

    public function serve(string $encodedFamily,string $cssHash,string $method,array $headers): array
    {
        if(!$this->validHost($headers)) return $this->json(421,['error'=>'cdn_host_required']);
        if($method==='OPTIONS') return ['status'=>204,'headers'=>$this->corsHeaders(),'body'=>''];
        if(!in_array($method,['GET','HEAD'],true)) return $this->json(405,['error'=>'method_not_allowed'],['Allow'=>'GET, HEAD, OPTIONS']);
        if(preg_match('/%(?:2f|5c|00)/i',$encodedFamily)) return $this->json(404,['error'=>'not_found']);
        $family=rawurldecode($encodedFamily);
        if(!$this->validFamily($family)||!preg_match('/^[a-f0-9]{64}$/D',$cssHash)) return $this->json(404,['error'=>'not_found']);
        $enabled=$this->db->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='google-fonts'")->fetchColumn();
        if((int)$enabled!==1) return $this->json(404,['error'=>'font_stylesheet_not_available']);

        $snapshotQuery=$this->db->prepare(
            "SELECT family_name,css_sha256,weights_json,italic,display_value,metadata_json
             FROM resilience_google_fonts_snapshots WHERE family_name=:family AND css_sha256=:sha LIMIT 1"
        );
        $snapshotQuery->execute(['family'=>$family,'sha'=>$cssHash]);
        $snapshot=$snapshotQuery->fetch();
        if(!$snapshot) return $this->json(404,['error'=>'font_stylesheet_not_available']);
        $metadata=json_decode((string)$snapshot['metadata_json'],true);
        $faces=$metadata['font_faces']??null;
        if(!is_array($metadata)||($metadata['family']??null)!==$family||
            ($metadata['css_sha256']??null)!==$cssHash||!is_array($faces)||!array_is_list($faces)||
            count($faces)<1||count($faces)>256||!in_array($snapshot['display_value'],self::DISPLAYS,true)) {
            return $this->json(503,['error'=>'font_stylesheet_metadata_invalid']);
        }
        $css=$this->renderCss($family,$faces,(string)$snapshot['display_value']);
        if($css===null) return $this->json(404,['error'=>'font_stylesheet_not_complete']);
        $etag='"'.hash('sha256',$css).'"';
        $responseHeaders=$this->corsHeaders()+[
            'Content-Type'=>'text/css; charset=utf-8',
            'Content-Length'=>(string)strlen($css),
            'ETag'=>$etag,
            'Cache-Control'=>'public, max-age=300, must-revalidate',
            'X-Content-Type-Options'=>'nosniff',
            'Referrer-Policy'=>'no-referrer',
        ];
        if($this->etagMatches($this->header($headers,'if-none-match'),$etag)) {
            unset($responseHeaders['Content-Length']);
            return ['status'=>304,'headers'=>$responseHeaders,'body'=>''];
        }
        return ['status'=>200,'headers'=>$responseHeaders,'body'=>$method==='HEAD'?'':$css];
    }

    private function renderCss(string $family,array $faces,string $defaultDisplay): ?string
    {
        $blocks=[];
        $artifactQuery=$this->db->prepare(
            "SELECT source_uri,sha256,object_key,byte_size,media_type
             FROM resilience_cdn_artifacts
             WHERE provider_id='google-fonts' AND namespace='' AND package_name=:family
               AND version=:version AND path=:path
               AND state='available_verified' AND redistribution_status='approved'
             LIMIT 1"
        );
        foreach($faces as $face) {
            if(!is_array($face)||($face['family']??null)!==$family||($face['format']??null)!=='woff2'||
                !is_string($face['source_uri']??null)) return null;
            $style=strtolower((string)($face['style']??''));
            $weight=(string)($face['weight']??'');
            $display=strtolower((string)($face['display']??$defaultDisplay));
            $unicode=$face['unicode_range']??null;
            if(!in_array($style,['normal','italic','oblique'],true)||
                !preg_match('/^[0-9. ]{1,32}$/D',$weight)||!in_array($display,self::DISPLAYS,true)||
                ($unicode!==null&&(!is_string($unicode)||
                    !preg_match('/^U\+[0-9A-F?,-]+(?:\s*,\s*U\+[0-9A-F?,-]+)*$/iD',$unicode)))) return null;
            $parts=parse_url($face['source_uri']);
            if(!is_array($parts)||strtolower((string)($parts['scheme']??''))!=='https'||
                strtolower((string)($parts['host']??''))!=='fonts.gstatic.com'||
                isset($parts['port'])||isset($parts['user'])||isset($parts['pass'])||
                isset($parts['query'])||isset($parts['fragment'])||
                !preg_match('~/((?:v[0-9]{1,12}))/([^/]+\.woff2)$~D',(string)($parts['path']??''),$match)) return null;
            $version=$match[1];$filename=$match[2];
            $artifactQuery->execute(['family'=>$family,'version'=>$version,'path'=>$filename]);
            $artifact=$artifactQuery->fetch();
            if(!$artifact||!hash_equals((string)$face['source_uri'],(string)$artifact['source_uri'])||
                $artifact['media_type']!=='font/woff2'||(int)$artifact['byte_size']<4||
                !preg_match('/^[a-f0-9]{64}$/D',(string)$artifact['sha256'])||
                !hash_equals((string)$artifact['sha256'],(string)$artifact['object_key'])||
                !$this->store->verify((string)$artifact['sha256'])||
                !$this->store->isPresent((string)$artifact['sha256'],(int)$artifact['byte_size'])) return null;
            $localUrl='https://cdn.raasaad.ir/fonts/google/'.rawurlencode($family).'/'.$version.'/'.rawurlencode($filename);
            $block="@font-face {\n".
                "  font-family: '".$family."';\n".
                "  font-style: ".$style.";\n".
                "  font-weight: ".$weight.";\n".
                "  font-display: ".$display.";\n".
                "  src: url('".$localUrl."') format('woff2');\n";
            if(is_string($unicode)&&$unicode!=='') $block.="  unicode-range: ".$unicode.";\n";
            $block.="}";
            $blocks[]=$block;
        }
        if($blocks===[]) return null;
        return implode("\n\n",$blocks)."\n";
    }

    private function validFamily(string $family): bool
    {
        return strlen($family)<=160&&(bool)preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._-]{1,159}$/uD',$family);
    }

    private function etagMatches(string $header,string $etag): bool
    {
        foreach(explode(',',$header) as $candidate) {
            $candidate=trim($candidate);
            if($candidate==='*'||$candidate===$etag||$candidate==='W/'.$etag) return true;
        }
        return false;
    }

    private function validHost(array $headers): bool
    {
        foreach($headers as $key=>$value) if(strtolower((string)$key)==='host'&&is_string($value)) {
            return strtolower(trim(explode(':',$value,2)[0]))===self::CDN_HOST;
        }
        return false;
    }

    private function header(array $headers,string $name): string
    {
        foreach($headers as $key=>$value) if(strtolower((string)$key)===strtolower($name)&&is_string($value)) return $value;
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

    private function json(int $status,array $body,array $headers=[]): array
    {
        return ['status'=>$status,'headers'=>$headers+['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'no-store'],
            'body'=>$body];
    }
}
