<?php

declare(strict_types=1);

use Raasaad\Resilience\GoogleFontsCssConnector;
use Raasaad\Resilience\SafeHttpFetcher;

function googleFontsCssConnectorTests(): void
{
    $calls=[];
    $css=<<<'CSS'
/* latin */
@font-face {
  font-family: 'Roboto';
  font-style: normal;
  font-weight: 400;
  font-display: swap;
  src: url(https://fonts.gstatic.com/s/roboto/v30/KFOmCnqEu92Fr1Mu4mxK.woff2) format('woff2');
  unicode-range: U+0000-00FF, U+0131;
}
@font-face {
  font-family: 'Roboto';
  font-style: normal;
  font-weight: 700;
  font-display: swap;
  src: url('https://fonts.gstatic.com/s/roboto/v30/KFOlCnqEu92Fr1MmEU9fBBc4.woff2') format('woff2');
  unicode-range: U+0000-00FF;
}
CSS;
    $fetcher=new SafeHttpFetcher(
        static fn(string $host):array=>['1.1.1.1'],
        static function(string $host,string $path,string $ip,int $maxBytes,array $headers=[]) use (&$calls,$css):array {
            $calls[]=[$host,$path,$ip,$maxBytes,$headers];
            return ['status'=>200,'headers'=>['content-type'=>'text/css; charset=utf-8'],'body'=>$css];
        }
    );
    $connector=new GoogleFontsCssConnector($fetcher);
    $result=$connector->fetchFamily('Roboto',[700,400,400],false,'swap');
    if($result['family']!=='Roboto' || $result['weights']!==[400,700] || count($result['font_faces'])!==2 ||
        $result['font_faces'][0]['source_uri']!=='https://fonts.gstatic.com/s/roboto/v30/KFOmCnqEu92Fr1Mu4mxK.woff2' ||
        $result['font_faces'][0]['unicode_range']!=='U+0000-00FF, U+0131' ||
        $result['css_sha256']!==hash('sha256',$css)) {
        throw new RuntimeException('Google Fonts CSS2 response should normalize WOFF2 faces and unicode subsets.');
    }
    if(($calls[0][0]??null)!=='fonts.googleapis.com' ||
        ($calls[0][1]??null)!=='/css2?family=Roboto%3Awght%40400%3B700&display=swap' ||
        ($calls[0][3]??null)!==2097152 ||
        !in_array('Accept: text/css',$calls[0][4]??[],true) ||
        !str_contains(implode(' ',$calls[0][4]??[]),'RaaSaaD-CDN-Mirror')) {
        throw new RuntimeException('Google Fonts CSS requests must be bounded and identify the RaaSaaD client.');
    }

    $italicCss=str_replace("font-style: normal;","font-style: italic;",$css);
    $italicFetcher=new SafeHttpFetcher(
        static fn(string $host):array=>['1.1.1.1'],
        static fn(string $host,string $path,string $ip,int $maxBytes,array $headers=[]):array=>[
            'status'=>200,'headers'=>['content-type'=>'text/css'],'body'=>$italicCss,
        ]
    );
    $italic=(new GoogleFontsCssConnector($italicFetcher))->fetchFamily('Roboto',[400],true);
    if($italic['italic']!==true || $italic['font_faces'][0]['style']!=='italic') {
        throw new RuntimeException('Google Fonts CSS2 italic axis must be parsed without losing style.');
    }

    $badCalls=0;
    $badFetcher=new SafeHttpFetcher(
        static fn(string $host):array=>['1.1.1.1'],
        static function(string $host,string $path,string $ip,int $maxBytes,array $headers=[]) use (&$badCalls):array {
            $badCalls++;
            $badCss="@font-face { font-family: 'Roboto'; font-style: normal; font-weight: 400; src: url(https://evil.example/font.woff2) format('woff2'); }";
            return ['status'=>200,'headers'=>['content-type'=>'text/css'],'body'=>$badCss];
        }
    );
    $badConnector=new GoogleFontsCssConnector($badFetcher);
    $unsafe=false;
    try{$badConnector->fetchFamily('Roboto',[400]);}catch(RuntimeException){$unsafe=true;}
    if(!$unsafe) throw new RuntimeException('Google Fonts CSS must reject font URLs outside fonts.gstatic.com.');

    $before=$badCalls;
    $invalid=false;
    try{$badConnector->fetchFamily('Roboto&family=evil',[400]);}catch(RuntimeException){$invalid=true;}
    if(!$invalid || $badCalls!==$before) throw new RuntimeException('Google Fonts family input must not permit query injection.');
    $invalidWeights=false;
    try{$badConnector->fetchFamily('Roboto',[999]);}catch(RuntimeException){$invalidWeights=true;}
    if(!$invalidWeights || $badCalls!==$before) throw new RuntimeException('Google Fonts weights must be bounded before network access.');
}
