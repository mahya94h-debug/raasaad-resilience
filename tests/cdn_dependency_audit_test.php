<?php

declare(strict_types=1);

use Raasaad\Resilience\CdnDependencyAuditService;

function cdnDependencyAuditTests(): void
{
    $root=sys_get_temp_dir().'/raasaad-cdn-audit-'.bin2hex(random_bytes(6));
    $dist=$root.'/dist';
    mkdir($dist.'/assets',0700,true);
    file_put_contents($dist.'/index.html',<<<'HTML'
<!doctype html>
<link rel="stylesheet" href="./assets/site.css">
<link rel="stylesheet" href="./assets/fonts.css">
<script src="./assets/app.js"></script>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.7.1/jquery.min.js">
<script src="https://cdn.jsdelivr.net/npm/lodash@4.17.21/lodash.min.js"></script>
<script src="https://unpkg.com/@scope/widget@1.2.3/dist/index.js"></script>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Roboto:wght@400;700&display=swap">
<script src="https://cdn.jsdelivr.net/npm/vue@latest/dist/vue.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.7.1/jquery.min.js"></script>
HTML
    );
    file_put_contents($dist.'/assets/site.css',<<<'CSS'
@import url("https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css");
@import url("./theme.css");
CSS
    );
    file_put_contents($dist.'/assets/fonts.css',<<<'CSS'
@font-face { src: url("https://fonts.gstatic.com/s/roboto/v30/Roboto-Regular.woff2") format("woff2"); }
CSS
    );
    file_put_contents($dist.'/assets/app.js',<<<'JS'
import './module.js';
import 'https://cdn.jsdelivr.net/npm/axios@1.6.0/dist/axios.min.js';
import(moduleName);
JS
    );
    file_put_contents($dist.'/assets/module.js',<<<'JS'
import 'https://unpkg.com/@scope/extra@2.0.0/index.js';
JS
    );
    file_put_contents($dist.'/assets/theme.css','body { color: #333; }');
    file_put_contents($dist.'/assets/unused.js',<<<'JS'
import 'https://cdnjs.cloudflare.com/ajax/libs/unused-lib/1.0.0/unused.js';
JS
    );
    mkdir($dist.'/node_modules',0700,true);
    file_put_contents($dist.'/node_modules/ignored.html','https://cdnjs.cloudflare.com/ajax/libs/ignored/1.0.0/ignored.js');
    $service=new CdnDependencyAuditService();
    $report=$service->auditDirectory($dist);
    if($report['scannedFiles']!==7||$report['summary']['uniqueDependencies']!==10||
        $report['networkRequests']!==0||$report['automaticRewrites']!==0) {
        throw new RuntimeException('offline CDN audit must scan bounded static files without network or automatic rewrites.');
    }
    $byProvider=$report['summary']['byProvider'];
    if(($byProvider['cdnjs']??0)!==2||($byProvider['jsdelivr']??0)!==4||
        ($byProvider['unpkg']??0)!==2||($byProvider['google-fonts']??0)!==2) {
        throw new RuntimeException('offline CDN audit must classify supported providers and deduplicate exact URLs.');
    }
    $jquery=null;$scoped=null;$google=null;$unpinned=null;
    foreach($report['dependencies'] as $dependency) {
        if(str_contains($dependency['sourceUrl'],'jquery.min.js')) $jquery=$dependency;
        if(str_contains($dependency['sourceUrl'],'@scope/widget')) $scoped=$dependency;
        if(str_contains($dependency['sourceUrl'],'fonts.googleapis.com')) $google=$dependency;
        if(str_contains($dependency['sourceUrl'],'vue@latest')) $unpinned=$dependency;
    }
    if(!$jquery||$jquery['referenceCount']!==2||
        $jquery['candidateLocalUrl']!=='https://cdn.raasaad.ir/cdnjs/jquery/3.7.1/jquery.min.js'||
        $jquery['availabilityCheckUrl']!=='https://cdn.raasaad.ir/v1/cdn/availability'||
        $jquery['availabilityRequest']!==['provider'=>'cdnjs','package'=>'jquery','version'=>'3.7.1','path'=>'jquery.min.js']) {
        throw new RuntimeException('cdnjs URLs must map to exact versioned RaaSaaD candidate URLs with reference counts.');
    }
    if(!$scoped||$scoped['candidateLocalUrl']!=='https://cdn.raasaad.ir/npm/@scope/widget@1.2.3/dist/index.js') {
        throw new RuntimeException('scoped npm package URLs must retain their exact package coordinate.');
    }
    if(!$google||$google['status']!=='requires_availability_check'||
        !str_contains($google['availabilityCheckUrl'],'family=Roboto')) {
        throw new RuntimeException('Google Fonts URLs must be mapped to a family availability check, not an assumed local stylesheet.');
    }
    if(!$unpinned||$unpinned['status']!=='unpinned_version'||$unpinned['candidateLocalUrl']!==null) {
        throw new RuntimeException('floating npm versions must never receive a candidate local URL.');
    }
    $unused=null;
    foreach($report['dependencies'] as $dependency) {
        if(str_contains($dependency['sourceUrl'],'unused-lib')) $unused=$dependency;
    }
    $graph=$report['graph'];
    if($graph['entrypointCount']!==1||$graph['reachableFiles']!==6||$graph['unreachableFiles']!==1||
        $graph['unresolvedLocalReferences']!==0||$graph['dynamicReferences']!==1||
        $graph['closureComplete']!==false||$graph['reachableDependencies']!==9||
        !$unused||$unused['reachableReferenceCount']!==0||$unused['unreachableReferenceCount']!==1) {
        throw new RuntimeException('offline audit must distinguish reachable assets, unreferenced files and dynamic imports without claiming complete closure.');
    }
    $outside=$root.'/outside.html';
    file_put_contents($outside,'https://cdnjs.cloudflare.com/ajax/libs/ignored/1.0.0/ignored.js');
    if(function_exists('symlink')&&@symlink($outside,$dist.'/linked.html')) {
        $withLink=$service->auditDirectory($dist);
        if($withLink['scannedFiles']!==7) throw new RuntimeException('offline audit must not follow symlinked site files.');
    }
    $remove=static function(string $path) use (&$remove):void {
        if(is_dir($path)&&!is_link($path)) {
            foreach(new DirectoryIterator($path) as $entry) if(!$entry->isDot()) $remove($entry->getPathname());
            @rmdir($path);
        } else @unlink($path);
    };
    $remove($root);
}
