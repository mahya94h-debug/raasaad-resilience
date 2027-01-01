<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final class CdnDependencyGraphService
{
    private const MAX_FILES=50000;
    private const MAX_FILE_BYTES=2097152;
    private const MAX_TOTAL_BYTES=104857600;
    private const TEXT_EXTENSIONS=['html','htm','css','js','mjs','cjs','json','map','xml','svg','txt'];
    private const SKIP_DIRECTORIES=['.git','.svn','.hg','node_modules','.cache','.next','.nuxt'];

    public function analyze(string $directory,array $dependencies): array
    {
        $root=realpath($directory);
        if($root===false||!is_dir($root)||is_link($directory)) throw new RuntimeException('Dependency graph root is invalid.');
        $index=[];$contents=[];$totalBytes=0;
        $base=new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS);
        $filter=new RecursiveCallbackFilterIterator($base,static function(SplFileInfo $entry):bool {
            return !$entry->isLink()&&(!$entry->isDir()||!in_array($entry->getBasename(),self::SKIP_DIRECTORIES,true));
        });
        $iterator=new RecursiveIteratorIterator($filter,RecursiveIteratorIterator::LEAVES_ONLY);
        foreach($iterator as $entry) {
            if(!$entry instanceof SplFileInfo||$entry->isLink()||!$entry->isFile()) continue;
            $real=realpath($entry->getPathname());
            if($real===false||!str_starts_with($real,$root.DIRECTORY_SEPARATOR)) continue;
            $relative=str_replace(DIRECTORY_SEPARATOR,'/',substr($real,strlen($root)+1));
            $index[$relative]=strtolower(pathinfo($relative,PATHINFO_EXTENSION));
            if(count($index)>self::MAX_FILES) throw new RuntimeException('Dependency graph file index exceeds the configured bound.');
            $extension=$index[$relative];
            if(!in_array($extension,self::TEXT_EXTENSIONS,true)) continue;
            $size=$entry->getSize();
            if($size===false||$size<1||$size>self::MAX_FILE_BYTES||$totalBytes+$size>self::MAX_TOTAL_BYTES) continue;
            $text=file_get_contents($real);
            if(!is_string($text)) continue;
            $contents[$relative]=$text;
            $totalBytes+=$size;
        }
        $entrypoints=[];
        foreach($index as $path=>$extension) if(in_array($extension,['html','htm'],true)) $entrypoints[]=$path;
        if($entrypoints===[]) {
            foreach($index as $path=>$extension) {
                if(in_array($extension,['js','mjs','cjs','css'],true)&&dirname($path)==='.') $entrypoints[]=$path;
            }
        }
        sort($entrypoints,SORT_STRING);
        $reachable=[];$queue=$entrypoints;$unresolved=0;$dynamic=0;
        while($queue!==[]) {
            $current=array_shift($queue);
            if(isset($reachable[$current])) continue;
            $reachable[$current]=true;
            $text=$contents[$current]??null;
            if(!is_string($text)) continue;
            $extension=$index[$current]??'';
            $dynamic+= $this->dynamicReferenceCount($text,$extension);
            foreach($this->localReferences($text,$extension) as $reference) {
                $target=$this->resolveReference($current,$reference,$index);
                if($target===null) {
                    if($this->looksLikeLocalAsset($reference)) $unresolved++;
                    continue;
                }
                if(!isset($reachable[$target])) $queue[]=$target;
            }
        }
        $reachableDependencies=0;
        foreach($dependencies as &$dependency) {
            $reachableCount=0;
            foreach(($dependency['references']??[]) as $reference) {
                $separator=strrpos((string)$reference,':');
                $file=$separator===false?(string)$reference:substr((string)$reference,0,$separator);
                if(isset($reachable[$file])) $reachableCount++;
            }
            $dependency['reachableReferenceCount']=$reachableCount;
            $dependency['unreachableReferenceCount']=max(0,(int)($dependency['referenceCount']??0)-$reachableCount);
            if($reachableCount>0) $reachableDependencies++;
        }
        unset($dependency);
        return [
            'dependencies'=>$dependencies,
            'entrypointCount'=>count($entrypoints),
            'entrypoints'=>$entrypoints,
            'indexedFiles'=>count($index),
            'reachableFiles'=>count($reachable),
            'unreachableFiles'=>max(0,count($index)-count($reachable)),
            'reachableDependencies'=>$reachableDependencies,
            'unresolvedLocalReferences'=>$unresolved,
            'dynamicReferences'=>$dynamic,
            'closureComplete'=>$entrypoints!==[]&&$unresolved===0&&$dynamic===0,
            'limitations'=>[
                'Static analysis only; runtime-generated imports, computed URLs, service-worker caches and server-rendered routes may be missed.',
                'All HTML files are treated as entrypoints; projects without HTML use top-level JS/CSS files.',
                'Unreachable external URLs remain in the inventory but are marked with zero reachable references.',
            ],
        ];
    }

    private function localReferences(string $content,string $extension): array
    {
        $references=[];
        $patterns=[];
        if(in_array($extension,['html','htm','svg','xml'],true)) {
            $patterns[]="~(?:src|href|poster|data-src)\\s*=\\s*([\"'])(.*?)\\1~is";
            $patterns[]="~\\bsrcset\\s*=\\s*([\"'])(.*?)\\1~is";
        }
        if($extension==='css') {
            $patterns[]="~url\\(\\s*([\"']?)(.*?)\\1\\s*\\)~is";
            $patterns[]="~@import\\s+(?:url\\()?\\s*([\"'])(.*?)\\1~is";
        }
        if(in_array($extension,['js','mjs','cjs'],true)) {
            $patterns[]="~\\b(?:import|export)\\s+(?:[^\"']*?\\s+from\\s+)?[\"']([^\"']+)[\"']~";
            $patterns[]="~\\bimport\\s*\\(\\s*[\"']([^\"']+)[\"']\\s*\\)~";
            $patterns[]="~\\brequire\\s*\\(\\s*[\"']([^\"']+)[\"']\\s*\\)~";
            $patterns[]="~\\bnew\\s+URL\\(\\s*[\"']([^\"']+)[\"']\\s*,\\s*import\\.meta\\.url\\s*\\)~";
        }
        foreach($patterns as $pattern) {
            if(preg_match_all($pattern,$content,$matches,PREG_SET_ORDER)) {
                foreach($matches as $match) {
                    $value=(string)($match[2]??$match[1]??'');
                    if($extension==='html'&&str_contains($pattern,'srcset')) {
                        foreach(explode(',',$value) as $candidate) {
                            $candidate=trim((string)(preg_split('/\\s+/',trim($candidate))[0]??''));
                            if($candidate!=='') $references[]=$candidate;
                        }
                    } elseif($value!=='') {
                        $references[]=$value;
                    }
                }
            }
        }
        return array_values(array_unique($references));
    }

    private function resolveReference(string $from,string $reference,array $index): ?string
    {
        $reference=html_entity_decode(trim($reference),ENT_QUOTES|ENT_HTML5,'UTF-8');
        if($reference===''||str_starts_with($reference,'//')||str_starts_with($reference,'#')) return null;
        $parts=parse_url($reference);
        if(!is_array($parts)||isset($parts['scheme'])||isset($parts['host'])) return null;
        $path=(string)($parts['path']??'');
        if($path===''||preg_match('/[\\\\x00-\\\\x1F\\\\x7F]/',$path)) return null;
        $base=str_starts_with($path,'/')?'':dirname($from);
        $combined=trim(($base==='.'?'':$base.'/').ltrim($path,'/'),'/');
        $segments=[];
        foreach(explode('/',$combined) as $segment) {
            $segment=rawurldecode($segment);
            if($segment===''||$segment==='.') continue;
            if($segment==='..') {
                if($segments===[]) return null;
                array_pop($segments);
                continue;
            }
            if(str_contains($segment,'/')||str_contains($segment,'\\')) return null;
            $segments[]=$segment;
        }
        if($segments===[]) return null;
        $candidate=implode('/',$segments);
        $choices=[$candidate];
        if(pathinfo($candidate,PATHINFO_EXTENSION)==='') {
            foreach(['.js','.mjs','.cjs','.css','.json','.svg','.png','.jpg','.webp','.woff2','.woff'] as $suffix) {
                $choices[]=$candidate.$suffix;
            }
            $choices[]=$candidate.'/index.js';
            $choices[]=$candidate.'/index.css';
        }
        foreach($choices as $choice) if(isset($index[$choice])) return $choice;
        return null;
    }

    private function looksLikeLocalAsset(string $reference): bool
    {
        if($reference===''||str_starts_with($reference,'#')||str_starts_with($reference,'data:')||
            str_starts_with($reference,'blob:')||str_starts_with($reference,'//')) return false;
        $parts=parse_url($reference);
        if(!is_array($parts)||isset($parts['scheme'])||isset($parts['host'])) return false;
        $path=(string)($parts['path']??'');
        return str_starts_with($path,'./')||str_starts_with($path,'../')||str_starts_with($path,'/')||
            pathinfo($path,PATHINFO_EXTENSION)!=='';
    }

    private function dynamicReferenceCount(string $content,string $extension): int
    {
        if(!in_array($extension,['js','mjs','cjs'],true)) return 0;
        $count=preg_match_all("~\\b(?:import|require)\\s*\\(\\s*(?![\"'])~",$content,$matches);
        return $count===false?0:$count;
    }
}
