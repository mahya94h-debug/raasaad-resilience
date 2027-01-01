<?php

declare(strict_types=1);

namespace Raasaad\\Resilience;

use RuntimeException;

final class SafeHttpStreamFetcher
{
    private const HOST='registry.npmjs.org';
    private const MAX_BYTES=104857600;
    private const MAX_REDIRECTS=3;

    /** @var callable(string):list<string> */
    private $resolver;
    /** @var callable(string,string,string,string,int):array{status:int,headers:array<string,string>,bytes:int} */
    private $transport;

    public function __construct(?callable $resolver=null,?callable $transport=null)
    {
        $this->resolver=$resolver ?? self::resolvePublicAddresses(...);
        $this->transport=$transport ?? $this->curlToFile(...);
    }

    /** @return array{status:int,headers:array<string,string>,bytes:int,final_url:string,redirects:int} */
    public function fetchToFile(string $sourceUri,string $targetPath,int $maxBytes): array
    {
        if ($maxBytes<1024 || $maxBytes>self::MAX_BYTES || $targetPath==='' ||
            str_contains($targetPath,"\0") || is_link($targetPath) ||
            !is_file($targetPath) || !is_writable($targetPath)) {
            throw new RuntimeException('Invalid streaming target or byte limit.');
        }
        $parts=parse_url($sourceUri);
        if (!is_array($parts) || strtolower((string)($parts['scheme']??''))!=='https' ||
            strtolower((string)($parts['host']??''))!==self::HOST ||
            (isset($parts['port']) && $parts['port']!==443) || isset($parts['user']) ||
            isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new RuntimeException('npm tarball source must use the exact official HTTPS registry host.');
        }
        $path=(string)($parts['path']??'');
        $this->assertSafePath($path);
        for($redirects=0;$redirects<=self::MAX_REDIRECTS;$redirects++){
            $addresses=($this->resolver)(self::HOST);
            if(!is_array($addresses) || !PublicAddressPolicy::allPublic($addresses)){
                throw new RuntimeException('npm registry DNS answer is unsafe.');
            }
            $response=($this->transport)(self::HOST,$path,$addresses[0],$targetPath,$maxBytes);
            if(!is_array($response) || !isset($response['status'],$response['headers'],$response['bytes']) ||
                !is_int($response['status']) || !is_array($response['headers']) ||
                !is_int($response['bytes']) || $response['bytes']<0 || $response['bytes']>$maxBytes){
                throw new RuntimeException('Streaming HTTP transport returned an invalid response.');
            }
            if(in_array($response['status'],[301,302,303,307,308],true)){
                if($redirects==self::MAX_REDIRECTS){throw new RuntimeException('npm tarball redirect limit exceeded.');}
                $location=$response['headers']['location']??'';
                if(!is_string($location) || $location==='' || strlen($location)>4096 ||
                    preg_match('/[\x00-\x20\x7F]/',$location) || str_contains($location,'#') ||
                    str_starts_with($location,'//')){
                    throw new RuntimeException('npm tarball redirect is unsafe.');
                }
                if(str_starts_with($location,'https://')){
                    $redirect=parse_url($location);
                    if(!is_array($redirect) || strtolower((string)($redirect['scheme']??''))!=='https' ||
                        strtolower((string)($redirect['host']??''))!==self::HOST ||
                        (isset($redirect['port']) && $redirect['port']!==443) ||
                        isset($redirect['user']) || isset($redirect['pass']) ||
                        isset($redirect['query']) || isset($redirect['fragment'])){
                        throw new RuntimeException('Cross-origin npm tarball redirect is forbidden.');
                    }
                    $path=(string)($redirect['path']??'');
                }elseif(str_starts_with($location,'/')){
                    $path=$location;
                }else{
                    throw new RuntimeException('Only same-origin absolute-path npm redirects are supported.');
                }
                $this->assertSafePath($path);
                continue;
            }
            if($response['status']!==200){
                @unlink($targetPath);
                throw new RuntimeException('npm tarball upstream returned a non-success status.');
            }
            if($response['bytes']<1 || !is_file($targetPath) || is_link($targetPath) ||
                filesize($targetPath)!==$response['bytes']){
                @unlink($targetPath);
                throw new RuntimeException('npm tarball streaming result is incomplete.');
            }
            return [
                'status'=>$response['status'],'headers'=>$response['headers'],'bytes'=>$response['bytes'],
                'final_url'=>'https://'.self::HOST.$path,'redirects'=>$redirects,
            ];
        }
        throw new RuntimeException('npm tarball redirect processing failed.');
    }

    private function assertSafePath(string $path): void
    {
        if($path==='' || !str_starts_with($path,'/') || str_starts_with($path,'//') ||
            str_contains($path,'\\') || preg_match('/%(?!2f)/i',$path) ||
            !App::validRelativePath(str_ireplace('%2f','/',$path))){
            throw new RuntimeException('npm tarball path is unsafe.');
        }
    }

    /** @return list<string> */
    private static function resolvePublicAddresses(string $host): array
    {
        $records=@dns_get_record($host,DNS_A|DNS_AAAA);
        if(!is_array($records)){return [];}
        $addresses=[];
        foreach($records as $record){
            if(isset($record['ip']) && is_string($record['ip'])){$addresses[]=$record['ip'];}
            if(isset($record['ipv6']) && is_string($record['ipv6'])){$addresses[]=$record['ipv6'];}
        }
        return array_values(array_unique($addresses));
    }

    /** @return array{status:int,headers:array<string,string>,bytes:int} */
    private function curlToFile(string $host,string $path,string $ip,string $targetPath,int $maxBytes): array
    {
        if(!function_exists('curl_init')){throw new RuntimeException('cURL extension is required for npm tarball transfer.');}
        $output=fopen($targetPath,'wb');
        if($output===false){throw new RuntimeException('Cannot open npm quarantine target.');}
        $curl=curl_init('https://'.$host.$path);
        if($curl===false){fclose($output);throw new RuntimeException('Cannot initialize npm tarball transport.');}
        $headers=[];$status=0;$bytes=0;$overflow=false;$headerBytes=0;$writeFailed=false;
        $pinned=str_contains($ip,':')?'['.$ip.']':$ip;
        curl_setopt_array($curl,[
            CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_PROXY=>'',CURLOPT_NOPROXY=>'*',
            CURLOPT_RESOLVE=>[$host.':443:'.$pinned],CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>120,
            CURLOPT_LOW_SPEED_LIMIT=>128,CURLOPT_LOW_SPEED_TIME=>10,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_FRESH_CONNECT=>true,CURLOPT_FORBID_REUSE=>true,CURLOPT_HTTPGET=>true,
            CURLOPT_USERAGENT=>'RaaSaaD-NpmMirror/1.0',
            CURLOPT_HTTPHEADER=>['Accept: application/octet-stream, application/gzip;q=0.9, */*;q=0.1','Connection: close'],
            CURLOPT_HEADERFUNCTION=>static function($handle,string $line) use (&$headers,&$status,&$headerBytes): int {
                $length=strlen($line);$headerBytes+=$length;
                if($headerBytes>32768){return 0;}
                if(preg_match('~^HTTP/\\S+\\s+(\\d{3})~i',trim($line),$m)){$status=(int)$m[1];$headers=[];}
                elseif(str_contains($line,':')){[$name,$value]=explode(':',$line,2);$headers[strtolower(trim($name))]=trim($value);}
                return $length;
            },
            CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use ($output,&$bytes,&$overflow,&$writeFailed,$maxBytes): int {
                $length=strlen($chunk);
                if($bytes+$length>$maxBytes){$overflow=true;return 0;}
                $written=0;
                while($written<$length){
                    $count=fwrite($output,substr($chunk,$written));
                    if($count===false || $count===0){$writeFailed=true;return 0;}
                    $written+=$count;
                }
                $bytes+=$length;
                return $length;
            },
        ]);
        $ok=curl_exec($curl);$error=curl_error($curl);$code=curl_errno($curl);
        if($status===0){$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);}
        curl_close($curl);fflush($output);fclose($output);
        if($overflow){@unlink($targetPath);throw new RuntimeException('npm tarball exceeded its streaming byte ceiling.');}
        if($writeFailed){@unlink($targetPath);throw new RuntimeException('npm tarball quarantine write failed.');}
        if($ok===false || $code!==CURLE_OK){@unlink($targetPath);throw new RuntimeException('Pinned npm tarball request failed: '.($error!==''?$error:'transport error'));}
        return ['status'=>$status,'headers'=>$headers,'bytes'=>$bytes];
    }
}
