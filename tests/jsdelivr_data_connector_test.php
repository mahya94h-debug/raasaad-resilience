<?php

declare(strict_types=1);

use Raasaad\Resilience\JsDelivrDataConnector;
use Raasaad\Resilience\SafeHttpFetcher;

function jsDelivrDataConnectorTests(): void
{
    $calls=[];
    $hash=base64_encode(str_repeat("h",32));
    $fetcher=new SafeHttpFetcher(
        static fn(string $host):array=>['1.1.1.1'],
        static function(string $host,string $path,string $ip,int $maxBytes,array $headers=[]) use (&$calls,$hash):array {
            $calls[]=[$host,$path,$ip,$maxBytes,$headers];
            if($path==='/v1/packages/npm/jquery@3.7.1?structure=flat') {
                $body=[
                    'type'=>'npm','name'=>'jquery','version'=>'3.7.1','default'=>'/dist/jquery.min.js',
                    'files'=>[
                        ['name'=>'/dist/jquery.min.js','hash'=>$hash,'size'=>88000],
                        ['name'=>'/dist/jquery.js','hash'=>$hash,'size'=>290000],
                        ['name'=>'/dist/jquery.min.css','hash'=>$hash,'size'=>12000],
                        ['name'=>'/README.md','hash'=>$hash,'size'=>1000],
                    ],
                ];
            } elseif($path==='/v1/packages/npm/jquery@3.7.1/entrypoints') {
                $body=['entrypoints'=>[
                    'js'=>['file'=>'/dist/jquery.min.js','guessed'=>false],
                    'css'=>['file'=>'/dist/jquery.min.css','guessed'=>true],
                ]];
            } elseif($path==='/v1/packages/npm/@scope/core@1.2.3?structure=flat') {
                $body=[
                    'type'=>'npm','name'=>'@scope/core','version'=>'1.2.3','default'=>null,
                    'files'=>[['name'=>'/index.js','hash'=>$hash,'size'=>12]],
                ];
            } elseif($path==='/v1/packages/npm/@scope/core@1.2.3/entrypoints') {
                $body=['entrypoints'=>['js'=>['file'=>'/index.js','guessed'=>false]]];
            } elseif($path==='/v1/packages/gh/twbs/bootstrap@v5.3.3?structure=flat') {
                $body=[
                    'type'=>'gh','name'=>'twbs/bootstrap','version'=>'v5.3.3','default'=>null,
                    'files'=>[['name'=>'/dist/js/bootstrap.js','hash'=>$hash,'size'=>45000]],
                ];
            } elseif($path==='/v1/packages/npm/invalid@1.0.0?structure=flat') {
                $body=[
                    'type'=>'npm','name'=>'invalid','version'=>'1.0.0','default'=>'/../secret',
                    'files'=>[['name'=>'/../secret','hash'=>$hash,'size'=>1]],
                ];
            } else {
                return ['status'=>404,'headers'=>[],'body'=>'{}'];
            }
            return ['status'=>200,'headers'=>['content-type'=>'application/json'],'body'=>json_encode($body,JSON_THROW_ON_ERROR)];
        }
    );
    $connector=new JsDelivrDataConnector($fetcher);
    $npm=$connector->getNpmVersion('jquery','3.7.1');
    if($npm['default']!=='/dist/jquery.min.js' || count($npm['files'])!==3 ||
        ($npm['entrypoints']['js']['file']??null)!=='/dist/jquery.min.js' ||
        ($npm['entrypoints']['css']['guessed']??null)!==true) {
        throw new RuntimeException('jsDelivr npm metadata and entrypoints should be normalized together.');
    }
    $scoped=$connector->getNpmVersion('@scope/core','1.2.3');
    if($scoped['name']!=='@scope/core' || $scoped['files'][0]['name']!=='/index.js') {
        throw new RuntimeException('jsDelivr scoped npm package coordinates must remain exact.');
    }
    $github=$connector->getGitHubVersion('twbs','bootstrap','v5.3.3');
    if($github['type']!=='gh' || $github['name']!=='twbs/bootstrap' || count($github['files'])!==1) {
        throw new RuntimeException('jsDelivr GitHub repository metadata should be normalized.');
    }
    $badVersion=false;
    try{$connector->getNpmVersion('jquery','latest');}catch(RuntimeException){$badVersion=true;}
    if(!$badVersion) throw new RuntimeException('jsDelivr metadata lookup must reject mutable npm tags.');
    $badPath=false;
    try{$connector->getNpmVersion('invalid','1.0.0');}catch(RuntimeException){$badPath=true;}
    if(!$badPath) throw new RuntimeException('jsDelivr metadata must reject traversal paths.');
    if(count($calls)!==5) throw new RuntimeException('invalid coordinates must be rejected before making network requests.');
    foreach($calls as [$host,$path,$ip,$maxBytes,$headers]) {
        if($host!=='data.jsdelivr.com' || $ip!=='1.1.1.1' || $maxBytes!==10485760 ||
            !in_array('Accept: application/json',$headers,true) ||
            !in_array('User-Agent: RaaSaaD-CDN-Mirror/1.0 (+https://raasaad.ir/)',$headers,true)) {
            throw new RuntimeException('jsDelivr metadata must use the pinned official host and identify RaaSaaD in a bounded request.');
        }
    }
}
