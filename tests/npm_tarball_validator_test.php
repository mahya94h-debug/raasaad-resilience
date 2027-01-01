<?php

declare(strict_types=1);

use Raasaad\Resilience\NpmTarballValidator;

function npmTarballValidatorTests(): void
{
    $root=sys_get_temp_dir().'/raasaad-npm-tar-'.bin2hex(random_bytes(6));
    if(!mkdir($root,0700,true)){throw new RuntimeException('Cannot create npm tarball fixture directory.');}
    $header=static function(string $name,string $body,string $type='0',string $link=''): string {
        $h=str_repeat("\0",512);
        $put=static function(string &$target,int $offset,int $length,string $value): void {
            $target=substr_replace($target,str_pad($value,$length,"\0"),$offset,$length);
        };
        $put($h,0,100,$name);
        $put($h,100,8,sprintf('%07o',0644)."\0");
        $put($h,108,8,sprintf('%07o',0)."\0");
        $put($h,116,8,sprintf('%07o',0)."\0");
        $put($h,124,12,sprintf('%011o',strlen($body))."\0");
        $put($h,136,12,sprintf('%011o',0)."\0");
        $put($h,148,8,'        ');
        $put($h,156,1,$type);
        $put($h,157,100,$link);
        $put($h,257,6,"ustar\0");
        $put($h,263,2,'00');
        $sum=0;for($i=0;$i<512;$i++){$sum+=ord($h[$i]);}
        $put($h,148,8,sprintf('%06o',$sum)."\0 ");
        $padding=(512-(strlen($body)%512))%512;
        return $h.$body.str_repeat("\0",$padding);
    };
    $make=static function(string $name,array $entries) use ($root,$header): string {
        $tar='';
        foreach($entries as $entry){$tar.=$header($entry[0],$entry[1],$entry[2]??'0',$entry[3]??'');}
        $tar.=str_repeat("\0",1024);
        $path=$root.'/'.$name;
        file_put_contents($path,gzencode($tar,6));
        return $path;
    };
    $validator=new NpmTarballValidator();
    $valid=$make('valid.tgz',[
        ['package/','','5'],
        ['package/package.json','{"name":"widget","version":"1.0.0"}'],
        ['package/index.js','module.exports = true;'],
    ]);
    $result=$validator->validate($valid);
    if($result['status']!=='tar_validated' || $result['entries']!==3){
        throw new RuntimeException('valid npm package tarball must pass structural validation');
    }
    $extractRoot=$root.'/extract-quarantine';
    mkdir($extractRoot,0700,true);
    $extracted=[];$temporaryPaths=[];
    $extractResult=$validator->extractFiles($valid,$extractRoot,
        static function(string $relative,string $temporary,int $bytes) use (&$extracted,&$temporaryPaths):void {
            $temporaryPaths[]=$temporary;
            $contents=file_get_contents($temporary);
            if(!is_string($contents) || strlen($contents)!==$bytes) {
                throw new RuntimeException('npm extraction callback received an incomplete temporary file.');
            }
            $extracted[$relative]=$contents;
        },'widget','1.0.0');
    if($extractResult['files']!==2 || !isset($extracted['package.json'],$extracted['index.js']) ||
        $extracted['package.json']!=='{"name":"widget","version":"1.0.0"}' ||
        $extracted['index.js']!=='module.exports = true;' ||
        array_filter($temporaryPaths,static fn(string $p):bool=>file_exists($p))!==[]) {
        throw new RuntimeException('npm safe extraction must stream exact package-relative files and remove temporary files.');
    }
    $failedTemporary=null;
    try {
        $validator->extractFiles($valid,$extractRoot,
            static function(string $relative,string $temporary,int $bytes) use (&$failedTemporary):void {
                $failedTemporary=$temporary;
                throw new RuntimeException('simulated downstream storage failure');
            },'widget','1.0.0');
        throw new RuntimeException('npm extraction callback failure must propagate.');
    } catch(RuntimeException $e) {
        if($e->getMessage()==='npm extraction callback failure must propagate.') throw $e;
        if($e->getMessage()!=='simulated downstream storage failure') throw $e;
    }
    if(!is_string($failedTemporary) || file_exists($failedTemporary)) {
        throw new RuntimeException('npm extraction must remove its temporary file when the callback fails.');
    }
    $traversal=$make('traversal.tgz',[['package/../../outside.js','x']]);
    try{$validator->validate($traversal);throw new RuntimeException('npm tar path traversal must be rejected');}
    catch(RuntimeException $e){if($e->getMessage()==='npm tar path traversal must be rejected'){throw $e;}}
    $link=$make('link.tgz',[['package/link','', '2','../../outside']]);
    try{$validator->validate($link);throw new RuntimeException('npm tar symbolic links must be rejected');}
    catch(RuntimeException $e){if($e->getMessage()==='npm tar symbolic links must be rejected'){throw $e;}}
    $bad=$valid.'.bad';
    $bytes=file_get_contents($valid);$bytes[20]=chr(ord($bytes[20])^1);file_put_contents($bad,$bytes);
    try{$validator->validate($bad);throw new RuntimeException('corrupt npm gzip/tar data must be rejected');}
    catch(RuntimeException $e){if($e->getMessage()==='corrupt npm gzip/tar data must be rejected'){throw $e;}}
    $limited=new NpmTarballValidator(1,1024,1024,200);
    try{$limited->validate($valid);throw new RuntimeException('npm tar entry count ceiling must be enforced');}
    catch(RuntimeException $e){if($e->getMessage()==='npm tar entry count ceiling must be enforced'){throw $e;}}
    $remove=static function(string $path) use (&$remove):void {
        if(is_dir($path) && !is_link($path)) {
            foreach(new DirectoryIterator($path) as $entry) if(!$entry->isDot()) $remove($entry->getPathname());
            @rmdir($path);
        } else {
            @unlink($path);
        }
    };
    $remove($root);
}
