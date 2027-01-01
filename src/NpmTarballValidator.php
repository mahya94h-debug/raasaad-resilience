<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use RuntimeException;

final class NpmTarballValidator
{
    public function __construct(
        private int $maxEntries=20000,
        private int $maxExpandedBytes=524288000,
        private int $maxEntryBytes=104857600,
        private float $maxCompressionRatio=200.0
    ){
        if($maxEntries<1 || $maxEntries>50000 || $maxExpandedBytes<1024 ||
            $maxExpandedBytes>1073741824 || $maxEntryBytes<1024 ||
            $maxEntryBytes>$maxExpandedBytes || $maxCompressionRatio<1 || $maxCompressionRatio>1000){
            throw new RuntimeException('Invalid npm tarball validation limits.');
        }
    }

    /** @return array{status:string,entries:int,expanded_bytes:int,compressed_bytes:int} */
    public function validate(string $path, ?string $expectedPackageName = null, ?string $expectedVersion = null): array
    {
        if(!is_file($path) || is_link($path) || !is_readable($path)){
            throw new RuntimeException('npm tarball file is missing or unsafe.');
        }
        $compressed=(int)filesize($path);
        if($compressed>104857600){throw new RuntimeException('npm tarball compressed size exceeds the 100 MiB validation ceiling.');}
        if($compressed<18){throw new RuntimeException('npm tarball is too small to be gzip data.');}
        $raw=@file_get_contents($path,false,null,0,2);
        if($raw!=="\x1f\x8b"){throw new RuntimeException('npm tarball must be gzip-compressed tar data.');}
        $stream=@gzopen($path,'rb');
        if($stream===false){throw new RuntimeException('npm tarball gzip stream cannot be opened.');}
        $entries=0;$headersSeen=0;$expanded=0;$names=[];$pendingPath=null;$pendingSize=null;$ended=false;$manifest=null;
        try{
            while(true){
                $header=$this->readExact($stream,512,true);
                if($header===null){break;}
                $headersSeen++;
                if($headersSeen>$this->maxEntries*2){throw new RuntimeException('npm tar header count exceeds its safety limit.');}
                if($header===str_repeat("\0",512)){
                    $second=$this->readExact($stream,512);
                    if($second!==str_repeat("\0",512)){throw new RuntimeException('npm tarball is missing its second end marker.');}
                    while(!gzeof($stream)){
                        $tail=gzread($stream,65536);
                        if($tail===false){throw new RuntimeException('npm tarball gzip stream is corrupt.');}
                        if($tail!=='' && trim($tail,"\0")!==''){throw new RuntimeException('npm tarball has non-zero data after its end marker.');}
                    }
                    $ended=true;break;
                }
                $this->verifyHeaderChecksum($header);
                $headerName=$this->field($header,0,100);
                $prefix=$this->field($header,345,155);
                $headerPath=$prefix!==''?$prefix.'/'.$headerName:$headerName;
                $type=$header[156];
                $headerSize=$this->octal($header,124,12);
                if($type==='x' || $type==='L'){
                    if($headerSize>65536){throw new RuntimeException('npm tar metadata header exceeds its limit.');}
                    $payload=$this->readExact($stream,$headerSize);
                    $this->skipBytes($stream,(512-($headerSize%512))%512);
                    if($type==='L'){
                        $pendingPath=rtrim($payload,"\0\n");
                        if($pendingPath===''){throw new RuntimeException('npm GNU long-name header is empty.');}
                    }else{
                        $pax=$this->parsePax($payload);
                        if(isset($pax['path'])){$pendingPath=$pax['path'];}
                        if(isset($pax['size'])){
                            if(strlen($pax['size'])>12 || !preg_match('/^(0|[1-9][0-9]*)$/D',$pax['size'])){throw new RuntimeException('npm PAX size is invalid.');}
                            $pendingSize=(int)$pax['size'];
                        }
                    }
                    continue;
                }
                if($type==='g' || $type==='K' || !in_array($type,["\0",'0','5'],true)){
                    throw new RuntimeException('npm tarball contains a link, special file or unsupported extension.');
                }
                $entryPath=$pendingPath??$headerPath;
                $size=$pendingSize??$headerSize;
                $pendingPath=null;$pendingSize=null;
                $this->assertPackagePath($entryPath,$type==='5');
                if($type==='5' && $size!==0){throw new RuntimeException('npm tar directory entry has a non-zero size.');}
                if($size>$this->maxEntryBytes){throw new RuntimeException('npm tar member exceeds the per-entry size limit.');}
                $key=strtolower(rtrim($entryPath,'/'));
                if(isset($names[$key])){throw new RuntimeException('npm tarball contains duplicate or case-colliding paths.');}
                $names[$key]=true;$entries++;
                if($entries>$this->maxEntries){throw new RuntimeException('npm tarball entry count exceeds its limit.');}
                $expanded+=$size;
                if($expanded>$this->maxExpandedBytes){throw new RuntimeException('npm tarball expanded size exceeds its limit.');}
                if ($entryPath === 'package/package.json' && $type !== '5') {
                    if ($size < 2 || $size > 1048576) {
                        throw new RuntimeException('npm package manifest is empty or exceeds its 1 MiB limit.');
                    }
                    $json = $this->readExact($stream, $size);
                    $this->skipBytes($stream, (512 - ($size % 512)) % 512);
                    try {
                        $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
                    } catch (\JsonException $e) {
                        throw new RuntimeException('npm package manifest is not valid JSON.', 0, $e);
                    }
                    if (!is_array($decoded) || array_is_list($decoded) ||
                        !is_string($decoded['name'] ?? null) || !is_string($decoded['version'] ?? null)) {
                        throw new RuntimeException('npm package manifest is missing its name or version.');
                    }
                    if (($expectedPackageName !== null && $decoded['name'] !== $expectedPackageName) ||
                        ($expectedVersion !== null && $decoded['version'] !== $expectedVersion)) {
                        throw new RuntimeException('npm package manifest identity does not match the catalog coordinate.');
                    }
                    $manifest = ['name'=>$decoded['name'], 'version'=>$decoded['version']];
                } else {
                    $this->skipEntryData($stream,$size);
                }
            }
            if(!$ended || $entries<1){throw new RuntimeException('npm tarball is incomplete or contains no package files.');}
            if ($manifest === null) { throw new RuntimeException('npm tarball does not contain package/package.json.'); }
            if($expanded>0 && $expanded/$compressed>$this->maxCompressionRatio){
                throw new RuntimeException('npm tarball compression ratio exceeds its limit.');
            }
            return ['status'=>'tar_validated','entries'=>$entries,'expanded_bytes'=>$expanded,'compressed_bytes'=>$compressed,'package_name'=>$manifest['name'],'version'=>$manifest['version']];
        }finally{gzclose($stream);}
    }

    /**
     * Re-reads a previously validated archive and streams each regular package file
     * to a private random quarantine file. The callback receives only a safe relative
     * package path, temporary file path and exact byte count. No archive member path
     * is ever used as a filesystem destination.
     *
     * @return array{files:int,expanded_bytes:int}
     */
    public function extractFiles(
        string $path,
        string $quarantineRoot,
        callable $onFile,
        ?string $expectedPackageName=null,
        ?string $expectedVersion=null
    ): array {
        $this->validate($path,$expectedPackageName,$expectedVersion);
        if($quarantineRoot==='' || !is_dir($quarantineRoot) || is_link($quarantineRoot) ||
            !is_writable($quarantineRoot) || !is_callable($onFile)) {
            throw new RuntimeException('npm extraction quarantine root or callback is invalid.');
        }
        $root=realpath($quarantineRoot);
        if($root===false) throw new RuntimeException('npm extraction quarantine root cannot be resolved.');
        $stream=@gzopen($path,'rb');
        if($stream===false) throw new RuntimeException('npm tarball gzip stream cannot be reopened for extraction.');
        $files=0;$entries=0;$headersSeen=0;$expanded=0;$names=[];
        $pendingPath=null;$pendingSize=null;$ended=false;
        try {
            while(true) {
                $header=$this->readExact($stream,512,true);
                if($header===null) break;
                $headersSeen++;
                if($headersSeen>$this->maxEntries*2) throw new RuntimeException('npm extraction tar header count exceeds its limit.');
                if($header===str_repeat("\0",512)) {
                    $second=$this->readExact($stream,512);
                    if($second!==str_repeat("\0",512)) throw new RuntimeException('npm extraction is missing the second tar end marker.');
                    while(!gzeof($stream)) {
                        $tail=gzread($stream,65536);
                        if($tail===false) throw new RuntimeException('npm extraction gzip stream is corrupt.');
                        if($tail!=='' && trim($tail,"\0")!=='') throw new RuntimeException('npm extraction found data after the tar end marker.');
                    }
                    $ended=true;
                    break;
                }
                $this->verifyHeaderChecksum($header);
                $headerName=$this->field($header,0,100);
                $prefix=$this->field($header,345,155);
                $headerPath=$prefix!==''?$prefix.'/'.$headerName:$headerName;
                $type=$header[156];
                $headerSize=$this->octal($header,124,12);
                if($type==='x' || $type==='L') {
                    if($headerSize>65536) throw new RuntimeException('npm extraction metadata header exceeds its limit.');
                    $payload=$this->readExact($stream,$headerSize);
                    $this->skipBytes($stream,(512-($headerSize%512))%512);
                    if($type==='L') {
                        $pendingPath=rtrim($payload,"\0\n");
                        if($pendingPath==='') throw new RuntimeException('npm extraction GNU long-name header is empty.');
                    } else {
                        $pax=$this->parsePax($payload);
                        if(isset($pax['path'])) $pendingPath=$pax['path'];
                        if(isset($pax['size'])) {
                            if(strlen($pax['size'])>12 || !preg_match('/^(0|[1-9][0-9]*)$/D',$pax['size'])) {
                                throw new RuntimeException('npm extraction PAX size is invalid.');
                            }
                            $pendingSize=(int)$pax['size'];
                        }
                    }
                    continue;
                }
                if($type==='g' || $type==='K' || !in_array($type,["\0",'0','5'],true)) {
                    throw new RuntimeException('npm extraction rejected a link, special file or unsupported tar entry.');
                }
                $entryPath=$pendingPath??$headerPath;
                $size=$pendingSize??$headerSize;
                $pendingPath=null;$pendingSize=null;
                $this->assertPackagePath($entryPath,$type==='5');
                if($type==='5' && $size!==0) throw new RuntimeException('npm extraction directory entry has a non-zero size.');
                if($size>$this->maxEntryBytes) throw new RuntimeException('npm extracted file exceeds the per-entry size limit.');
                $key=strtolower(rtrim($entryPath,'/'));
                if(isset($names[$key])) throw new RuntimeException('npm extraction found duplicate or case-colliding paths.');
                $names[$key]=true;
                $entries++;
                if($entries>$this->maxEntries) throw new RuntimeException('npm extraction entry count exceeds its limit.');
                $expanded+=$size;
                if($expanded>$this->maxExpandedBytes) throw new RuntimeException('npm extraction expanded size exceeds its limit.');
                if($type==='5') continue;
                $relative=substr($entryPath,8);
                if($relative==='' || strlen($relative)>1016) throw new RuntimeException('npm extraction produced an invalid relative file path.');
                $temporary=tempnam($root,'npm-file-');
                if($temporary===false || realpath(dirname($temporary))!==$root) {
                    if(is_string($temporary) && is_file($temporary)) @unlink($temporary);
                    throw new RuntimeException('npm extraction could not allocate a private quarantine file.');
                }
                @chmod($temporary,0600);
                try {
                    $output=@fopen($temporary,'wb');
                    if($output===false) throw new RuntimeException('npm extraction quarantine file cannot be opened.');
                    try {
                        $remaining=$size;
                        while($remaining>0) {
                            $chunk=gzread($stream,min(65536,$remaining));
                            if($chunk===false || $chunk==='') throw new RuntimeException('npm extraction encountered a truncated file member.');
                            $offset=0;$length=strlen($chunk);
                            while($offset<$length) {
                                $written=fwrite($output,substr($chunk,$offset));
                                if($written===false || $written===0) throw new RuntimeException('npm extraction could not write a quarantine chunk.');
                                $offset+=$written;
                            }
                            $remaining-=$length;
                        }
                        if(!fflush($output) || filesize($temporary)!==$size) throw new RuntimeException('npm extraction quarantine file size mismatch.');
                    } finally {
                        fclose($output);
                    }
                    $onFile($relative,$temporary,$size);
                } finally {
                    if(is_file($temporary) && !is_link($temporary)) @unlink($temporary);
                }
                $files++;
                $this->skipBytes($stream,(512-($size%512))%512);
            }
            if(!$ended || $entries<1) throw new RuntimeException('npm extraction archive is incomplete.');
            return ['files'=>$files,'expanded_bytes'=>$expanded];
        } finally {
            gzclose($stream);
        }
    }

    private function verifyHeaderChecksum(string $header): void
    {
        $expected=$this->octal($header,148,8);$sum=0;
        for($i=0;$i<512;$i++){$sum+=($i>=148 && $i<156)?32:ord($header[$i]);}
        if($sum!==$expected){throw new RuntimeException('npm tar header checksum is invalid.');}
        $magic=substr($header,257,6);
        if($magic!=="ustar\0" && $magic!=="ustar " && trim($magic,"\0 ")!==''){
            throw new RuntimeException('npm tar format magic is invalid.');
        }
    }

    private function field(string $header,int $offset,int $length): string
    {
        return rtrim(substr($header,$offset,$length),"\0");
    }

    private function octal(string $header,int $offset,int $length): int
    {
        $raw=trim(substr($header,$offset,$length)," \0");
        if($raw==='' ){return 0;}
        if(!preg_match('/^[0-7]+$/D',$raw) || strlen($raw)>11){
            throw new RuntimeException('npm tar numeric field is invalid.');
        }
        return (int)octdec($raw);
    }

    private function assertPackagePath(string $path,bool $directory): void
    {
        if($path==='' || strlen($path)>1024 || preg_match('/[\\x00-\\x1F\\x7F]/',$path) ||
            str_contains($path,'\\') || str_starts_with($path,'/') ||
            preg_match('/^[A-Za-z]:/',$path) || preg_match('/%2e|%2f|%5c/i',$path)){
            throw new RuntimeException('npm tarball contains an unsafe member path.');
        }
        $trimmed=rtrim($path,'/');
        $segments=explode('/',$trimmed);
        if($segments[0]!=='package' || (count($segments)<2 && !$directory)){
            throw new RuntimeException('npm tarball member is outside the package root.');
        }
        foreach($segments as $segment){
            if($segment==='' || $segment==='.' || $segment==='..'){
                throw new RuntimeException('npm tarball path traversal or ambiguous segment was rejected.');
            }
        }
    }

    /** @return array<string,string> */
    private function parsePax(string $payload): array
    {
        $result=[];$offset=0;$length=strlen($payload);
        while($offset<$length){
            $space=strpos($payload,' ',$offset);
            if($space===false){throw new RuntimeException('npm PAX record length is malformed.');}
            $digits=substr($payload,$offset,$space-$offset);
            if(!preg_match('/^[1-9][0-9]{0,5}$/D',$digits)) {throw new RuntimeException('npm PAX record length is invalid.');}
            $recordLength=(int)$digits;
            if($recordLength<=$space-$offset+2 || $offset+$recordLength>$length){
                throw new RuntimeException('npm PAX record exceeds its header.');}
            $record=substr($payload,$space+1,$offset+$recordLength-$space-1);
            if(!str_ends_with($record,"\n")){throw new RuntimeException('npm PAX record terminator is invalid.');}
            $pair=substr($record,0,-1);$equals=strpos($pair,'=');
            if($equals===false){throw new RuntimeException('npm PAX key/value pair is malformed.');}
            $key=substr($pair,0,$equals);$value=substr($pair,$equals+1);
            if($key==='' || strlen($key)>100 || strlen($value)>1024){throw new RuntimeException('npm PAX field exceeds limits.');}
            $result[$key]=$value;$offset+=$recordLength;
        }
        return $result;
    }

    private function readExact($stream,int $length,bool $allowEof=false): ?string
    {
        $data='';
        while(strlen($data)<$length){
            $chunk=gzread($stream,min(65536,$length-strlen($data)));
            if($chunk===false){throw new RuntimeException('npm gzip stream is corrupt or truncated.');}
            if($chunk===''){
                if($allowEof && $data===''){return null;}
                throw new RuntimeException('npm tarball is truncated.');
            }
            $data.=$chunk;
        }
        return $data;
    }

    private function skipEntryData($stream,int $length): void
    {
        $this->skipBytes($stream,$length+(512-($length%512))%512);
    }

    private function skipBytes($stream,int $remaining): void
    {
        while($remaining>0){
            $chunk=gzread($stream,min(65536,$remaining));
            if($chunk===false || $chunk===''){throw new RuntimeException('npm tar member data is truncated.');}
            $remaining-=strlen($chunk);
        }
    }
}
