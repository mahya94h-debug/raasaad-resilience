<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use RuntimeException;

final class GoogleFontsCssConnector
{
    private const CSS_HOST='fonts.googleapis.com';
    private const FONT_HOST='fonts.gstatic.com';
    private const MAX_CSS_BYTES=2097152;
    private const MAX_FACES=256;

    public function __construct(private SafeHttpFetcher $fetcher) {}

    /** @param list<int> $weights
     *  @return array{family:string,weights:list<int>,italic:bool,display:string,css_sha256:string,css_bytes:int,font_faces:list<array{family:string,style:string,weight:string,display:string,unicode_range:?string,source_uri:string,format:string}>}
     */
    public function fetchFamily(string $family,array $weights=[400],bool $italic=false,string $display='swap'): array
    {
        $this->assertFamily($family);
        $weights=$this->normalizeWeights($weights);
        if(!in_array($display,['auto','block','swap','fallback','optional'],true)) {
            throw new RuntimeException('Invalid Google Fonts font-display value.');
        }
        $axis=[];
        foreach($weights as $weight) {
            $axis[]=$weight;
            if($italic) $axis[]=$weight;
        }
        if($italic) {
            $tuples=[];
            foreach($weights as $weight) {$tuples[]='0,'.$weight;$tuples[]='1,'.$weight;}
            $familySpec=$family.':ital,wght@'.implode(';',$tuples);
        } else {
            $familySpec=$family.':wght@'.implode(';',$weights);
        }
        $query=http_build_query(['family'=>$familySpec,'display'=>$display],'','&',PHP_QUERY_RFC3986);
        $path='/css2?'.$query;
        $response=$this->fetcher->fetch(self::CSS_HOST,$path,self::MAX_CSS_BYTES,false,[
            'Accept: text/css',
            'User-Agent: Mozilla/5.0 (compatible; RaaSaaD-CDN-Mirror/1.0; +https://raasaad.ir/)',
        ]);
        if($response['status']!==200) throw new RuntimeException('Google Fonts CSS API returned a non-success status.',(int)$response['status']);
        $contentType='';
        foreach($response['headers'] as $name=>$value) {
            if(strtolower((string)$name)==='content-type' && is_string($value)) {
                $contentType=strtolower(trim(explode(';',$value,2)[0]));
                break;
            }
        }
        if($contentType!=='text/css' || strlen($response['body'])<1 || strlen($response['body'])>self::MAX_CSS_BYTES) {
            throw new RuntimeException('Google Fonts CSS response type or size is invalid.');
        }
        $faces=$this->parseFontFaces($response['body'],$family);
        if($faces===[]) throw new RuntimeException('Google Fonts CSS response contains no supported WOFF2 font faces.');
        return [
            'family'=>$family,'weights'=>$weights,'italic'=>$italic,'display'=>$display,
            'css_sha256'=>hash('sha256',$response['body']),'css_bytes'=>strlen($response['body']),
            'font_faces'=>$faces,
        ];
    }

    private function parseFontFaces(string $css,string $expectedFamily): array
    {
        $count=preg_match_all('/@font-face\s*\{([^{}]*)\}/i',$css,$matches);
        if($count===false || $count<1 || $count>self::MAX_FACES) {
            throw new RuntimeException('Google Fonts CSS has no font faces or exceeds the face limit.');
        }
        $faces=[];$seen=[];
        foreach($matches[1] as $block) {
            $family=$this->property($block,'font-family');
            $style=strtolower($this->property($block,'font-style'));
            $weight=$this->property($block,'font-weight');
            $fontDisplay=strtolower($this->property($block,'font-display'));
            $unicode=$this->property($block,'unicode-range',false);
            $src=$this->property($block,'src');
            $family=trim($family," \t\n\r\0\x0B\"'");
            if($family!==$expectedFamily || !in_array($style,['normal','italic','oblique'],true) ||
                !preg_match('/^[0-9. ]{1,32}$/D',$weight) ||
                ($fontDisplay!=='' && !in_array(strtolower($fontDisplay),['auto','block','swap','fallback','optional'],true)) ||
                ($unicode!=='' && !preg_match('/^U\+[0-9A-F?,-]+(?:\s*,\s*U\+[0-9A-F?,-]+)*$/iD',$unicode))) {
                throw new RuntimeException('Google Fonts CSS contains unexpected font-face descriptors.');
            }
            if(!preg_match('/format\(\s*[\"\']woff2[\"\']\s*\)/i',$src)) {
                throw new RuntimeException('Google Fonts response did not provide a WOFF2 source.');
            }
            preg_match_all('/url\(\s*([\"\']?)(https:\/\/fonts\.gstatic\.com\/[^\"\'\s)]+)\1\s*\)/i',$src,$urlMatches);
            if(count($urlMatches[2]??[])!==1) {
                throw new RuntimeException('Google Fonts font-face must contain exactly one approved font URL.');
            }
            $uri=$urlMatches[2][0];
            $this->assertFontUri($uri);
            if(isset($seen[$uri])) continue;
            $seen[$uri]=true;
            $faces[]=[
                'family'=>$family,'style'=>$style,'weight'=>$weight,
                'display'=>$fontDisplay!==''?strtolower($fontDisplay):$display,
                'unicode_range'=>$unicode!==''?$unicode:null,
                'source_uri'=>$uri,'format'=>'woff2',
            ];
        }
        return $faces;
    }

    private function property(string $block,string $name,bool $required=true): string
    {
        if(!preg_match('/(?:^|;)\s*'.preg_quote($name,'/').'\s*:\s*([^;}]*)(?:;|$)/i',$block,$match)) {
            if($required) throw new RuntimeException('Google Fonts CSS is missing a required font-face descriptor.');
            return '';
        }
        return trim($match[1]);
    }

    private function assertFontUri(string $uri): void
    {
        $parts=parse_url($uri);
        if(!is_array($parts) || strtolower((string)($parts['scheme']??''))!=='https' ||
            strtolower((string)($parts['host']??''))!==self::FONT_HOST ||
            isset($parts['port']) || isset($parts['user']) || isset($parts['pass']) ||
            isset($parts['query']) || isset($parts['fragment']) ||
            !str_ends_with(strtolower((string)($parts['path']??'')),'.woff2') ||
            !App::validRelativePath((string)($parts['path']??''))) {
            throw new RuntimeException('Google Fonts returned a non-canonical or unsafe font URL.');
        }
    }

    private function assertFamily(string $family): void
    {
        if(strlen($family)>160 || !preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._-]{0,79}$/uD',$family)) {
            throw new RuntimeException('Invalid Google Fonts family name.');
        }
    }

    private function normalizeWeights(array $weights): array
    {
        if($weights===[] || count($weights)>9) throw new RuntimeException('Google Fonts weight list is outside its bounds.');
        $result=[];
        foreach($weights as $weight) {
            if(!is_int($weight) || $weight<100 || $weight>900 || $weight%100!==0) {
                throw new RuntimeException('Google Fonts weights must be integers from 100 through 900 in steps of 100.');
            }
            $result[$weight]=$weight;
        }
        sort($result,SORT_NUMERIC);
        return array_values($result);
    }
}
