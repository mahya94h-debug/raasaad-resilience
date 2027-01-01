<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final class CdnDependencyAuditService
{
    private const MAX_FILES=50000;
    private const MAX_FILE_BYTES=2097152;
    private const MAX_TOTAL_BYTES=104857600;
    private const TEXT_EXTENSIONS=['html','htm','css','js','mjs','cjs','json','map','xml','svg','txt'];
    private const SKIP_DIRECTORIES=['.git','.svn','.hg','node_modules','.cache','.next','.nuxt'];

    public function auditDirectory(string $directory): array
    {
        $root=realpath($directory);
        if($root===false||!is_dir($root)||is_link($directory)) {
            throw new RuntimeException('Audit root must be an existing real directory, not a symlink.');
        }
        $scanned=0;$skipped=0;$totalBytes=0;$dependencies=[];
        $directoryIterator=new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS);
        $filtered=new RecursiveCallbackFilterIterator($directoryIterator,static function(SplFileInfo $entry):bool {
            if($entry->isLink()) return false;
            if($entry->isDir()&&in_array($entry->getBasename(),self::SKIP_DIRECTORIES,true)) return false;
            return true;
        });
        $iterator=new RecursiveIteratorIterator($filtered,RecursiveIteratorIterator::LEAVES_ONLY);
        foreach($iterator as $entry) {
            if(!$entry instanceof SplFileInfo||$entry->isLink()||!$entry->isFile()) {$skipped++;continue;}
            $extension=strtolower(pathinfo($entry->getFilename(),PATHINFO_EXTENSION));
            if(!in_array($extension,self::TEXT_EXTENSIONS,true)) continue;
            $size=$entry->getSize();
            if($size===false||$size<1||$size>self::MAX_FILE_BYTES||$totalBytes+$size>self::MAX_TOTAL_BYTES||
                $scanned>=self::MAX_FILES) {$skipped++;continue;}
            $path=$entry->getPathname();
            $real=realpath($path);
            if($real===false||!str_starts_with($real,$root.DIRECTORY_SEPARATOR)) {$skipped++;continue;}
            $content=file_get_contents($real);
            if(!is_string($content)) {$skipped++;continue;}
            $scanned++;$totalBytes+=$size;
            $content=str_replace('\\/','/',$content);
            $matches=preg_match_all("~https?://[^[:space:]\"'<>]+~i",$content,$found,PREG_OFFSET_CAPTURE);
            if($matches===false||$matches===0) continue;
            $relative=str_replace(DIRECTORY_SEPARATOR,'/',substr($real,strlen($root)+1));
            foreach($found[0] as [$rawUrl,$offset]) {
                $url=rtrim($rawUrl, ".,;:!?)\\]}\"");
                if($url==='') continue;
                $line=substr_count(substr($content,0,$offset),"\n")+1;
                $dependency=$this->classify($url);
                if($dependency===null) continue;
                $key=$dependency['provider'].'|'.$url;
                if(!isset($dependencies[$key])) {
                    $dependencies[$key]=$dependency+[
                        'sourceUrl'=>$url,'references'=>[],'referenceCount'=>0,
                    ];
                }
                $reference=$relative.':'.$line;
                if(!in_array($reference,$dependencies[$key]['references'],true)) {
                    $dependencies[$key]['references'][]=$reference;
                    $dependencies[$key]['referenceCount']++;
                }
            }
        }
        $items=array_values($dependencies);
        usort($items,static fn(array $a,array $b):int=>strcmp($a['provider'].'|'.$a['sourceUrl'],$b['provider'].'|'.$b['sourceUrl']));
        $graph=(new CdnDependencyGraphService())->analyze($root,$items);
        $items=$graph['dependencies'];
        unset($graph['dependencies']);
        $byProvider=[];$candidateMappings=0;$requiresCheck=0;$unsupported=0;
        foreach($items as $item) {
            $byProvider[$item['provider']]=($byProvider[$item['provider']]??0)+1;
            if($item['candidateLocalUrl']!==null) $candidateMappings++;
            elseif(in_array($item['status'],['requires_availability_check','needs_google_fonts_context'],true)) $requiresCheck++;
            else $unsupported++;
        }
        ksort($byProvider);
        return [
            'reportVersion'=>1,
            'generatedAt'=>gmdate('c'),
            'rootName'=>basename($root),
            'scannedFiles'=>$scanned,
            'skippedFiles'=>$skipped,
            'scannedBytes'=>$totalBytes,
            'summary'=>[
                'uniqueDependencies'=>count($items),
                'byProvider'=>$byProvider,
                'candidateMappings'=>$candidateMappings,
                'requiresAvailabilityOrContext'=>$requiresCheck,
                'unsupportedOrUnpinned'=>$unsupported,
            ],
            'dependencies'=>$items,
            'graph'=>$graph,
            'networkRequests'=>0,
            'automaticRewrites'=>0,
        ];
    }

    private function classify(string $url): ?array
    {
        $parts=parse_url($url);
        if(!is_array($parts)||!isset($parts['host'])||isset($parts['user'])||isset($parts['pass'])) return null;
        $host=strtolower((string)$parts['host']);
        $path=(string)($parts['path']??'');
        if($host==='cdnjs.cloudflare.com') return $this->cdnjs($path);
        if($host==='cdn.jsdelivr.net') return $this->jsdelivr($path);
        if($host==='unpkg.com') return $this->unpkg($path);
        if($host==='fonts.googleapis.com') return $this->googleFonts($parts);
        if($host==='fonts.gstatic.com') {
            return ['provider'=>'google-fonts','status'=>'needs_google_fonts_context',
                'candidateLocalUrl'=>null,'availabilityCheckUrl'=>null,
                'reason'=>'A direct WOFF2 URL needs its family/style CSS2 context and a rights-approved local snapshot.'];
        }
        return null;
    }

    private function cdnjs(string $path): ?array
    {
        $parts=explode('/',trim($path,'/'));
        if(count($parts)<5||$parts[0]!=='ajax'||$parts[1]!=='libs') {
            return ['provider'=>'cdnjs','status'=>'unsupported_path','candidateLocalUrl'=>null,'availabilityCheckUrl'=>null,
                'reason'=>'Only exact /ajax/libs/{library}/{version}/{file} URLs are mappable.'];
        }
        $library=rawurldecode($parts[2]);$version=rawurldecode($parts[3]);
        $file=$this->safePath(array_slice($parts,4));
        if(!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,199}$/D',$library)||$file===null) {
            return ['provider'=>'cdnjs','status'=>'unsafe_coordinate','candidateLocalUrl'=>null,'availabilityCheckUrl'=>null,
                'reason'=>'The library or file path is not a safe immutable coordinate.'];
        }
        if(!$this->exactVersion($version)) return ['provider'=>'cdnjs','status'=>'unpinned_version',
            'candidateLocalUrl'=>null,'availabilityCheckUrl'=>null,'reason'=>'Pin an exact version before migration.'];
        $segments=array_merge(['cdnjs',$library,$version],explode('/',$file));
        return ['provider'=>'cdnjs','status'=>'candidate_not_verified',
            'candidateLocalUrl'=>'https://cdn.raasaad.ir/'.implode('/',array_map('rawurlencode',$segments)),
            'availabilityCheckUrl'=>'https://cdn.raasaad.ir/v1/cdn/availability',
            'availabilityRequest'=>['provider'=>'cdnjs','package'=>$library,'version'=>$version,'path'=>$file],
            'reason'=>'Candidate mapping only; submit this exact coordinate to the batch artifact-availability API.'];
    }

    private function jsdelivr(string $path): ?array
    {
        if(!str_starts_with($path,'/npm/')) return ['provider'=>'jsdelivr','status'=>'unsupported_provider_path',
            'candidateLocalUrl'=>null,'availabilityCheckUrl'=>null,'reason'=>'Only jsDelivr npm package URLs are mapped by this audit.'];
        return $this->npmPath(substr($path,5),'jsdelivr');
    }

    private function unpkg(string $path): ?array
    {
        return $this->npmPath(ltrim($path,'/'),'unpkg');
    }

    private function npmPath(string $path,string $provider): array
    {
        if(!preg_match('#^((?:@[^/]+/)?[^/@]+)@([^/]+)/(.+)$#D',$path,$match)) {
            return ['provider'=>$provider,'status'=>'unpinned_or_implicit_entrypoint',
                'candidateLocalUrl'=>null,'availabilityCheckUrl'=>null,
                'reason'=>'An exact package version and explicit file path are required.'];
        }
        $package=rawurldecode($match[1]);$version=rawurldecode($match[2]);
        $file=$this->safePath(explode('/',$match[3]));
        if(!$this->validPackage($package)||$file===null) {
            return ['provider'=>$provider,'status'=>'unsafe_coordinate','candidateLocalUrl'=>null,'availabilityCheckUrl'=>null,
                'reason'=>'The package or file path is not a safe coordinate.'];
        }
        if(!$this->exactVersion($version)) return ['provider'=>$provider,'status'=>'unpinned_version',
            'candidateLocalUrl'=>null,'availabilityCheckUrl'=>null,'reason'=>'Pin an exact semantic version before migration.'];
        $packageParts=explode('/',$package);
        $localPackage=str_starts_with($package,'@')
            ?'@'.rawurlencode(substr($packageParts[0],1)).'/'.rawurlencode($packageParts[1])
            :rawurlencode($package);
        $localPath=implode('/',array_map('rawurlencode',explode('/',$file)));
        $url='https://cdn.raasaad.ir/npm/'.$localPackage.'@'.rawurlencode($version).'/'.$localPath;
        $availability='https://cdn.raasaad.ir/v1/cdn/npm/files/availability';
        return ['provider'=>$provider,'status'=>'candidate_not_verified','candidateLocalUrl'=>$url,
            'availabilityCheckUrl'=>$availability,'availabilityRequest'=>[
                'package'=>$package,'version'=>$version,'path'=>$file,
            ],'reason'=>'Candidate mapping only; submit this exact coordinate to the batch file-availability API.'];
    }

    private function googleFonts(array $parts): array
    {
        parse_str((string)($parts['query']??''),$query);
        $family=is_string($query['family']??null)?$query['family']:'';
        if($family===''||str_contains($family,'|')) return [
            'provider'=>'google-fonts','status'=>'unsupported_multi_family_or_query',
            'candidateLocalUrl'=>null,'availabilityCheckUrl'=>null,
            'reason'=>'Inspect each Google Fonts family separately; multi-family CSS2 requests need manual splitting.',
        ];
        $name=trim(explode(':',$family,2)[0]);
        if($name===''||strlen($name)>160) return [
            'provider'=>'google-fonts','status'=>'invalid_family',
            'candidateLocalUrl'=>null,'availabilityCheckUrl'=>null,'reason'=>'Family name could not be normalized safely.',
        ];
        return [
            'provider'=>'google-fonts','status'=>'requires_availability_check',
            'candidateLocalUrl'=>null,
            'availabilityCheckUrl'=>'https://cdn.raasaad.ir/v1/cdn/fonts/google/availability?family='.rawurlencode($name),
            'availabilityRequest'=>['family'=>$name],
            'reason'=>'Check the exact family snapshot; use only a non-null stylesheetUrl with faces.complete=true.',
        ];
    }

    private function safePath(array $parts): ?string
    {
        if($parts===[]||count($parts)>32) return null;
        $decoded=[];
        foreach($parts as $part) {
            $value=rawurldecode((string)$part);
            if($value===''||$value==='.'||$value==='..'||str_contains($value,'/')||str_contains($value,'\\')||
                preg_match('/[\x00-\x20\x7F?#]/',$value)) return null;
            $decoded[]=$value;
        }
        return implode('/',$decoded);
    }

    private function validPackage(string $package): bool
    {
        if($package===''||strlen($package)>214||preg_match('/[\x00-\x20\x7F]/',$package)) return false;
        $segment='[a-z0-9][a-z0-9._~-]*';
        return (bool)(preg_match('#^'.$segment.'$#D',$package)||
            preg_match('#^@[a-z0-9][a-z0-9._~-]*/'.$segment.'$#D',$package));
    }

    private function exactVersion(string $version): bool
    {
        return strlen($version)<=160&&(bool)preg_match(
            '#^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$#D',
            $version
        );
    }
}
