<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use RuntimeException;

/**
 * Bounded OCR fallback for image-only PDFs. Every page is rasterized to a
 * capped PNG and passed to a pinned Tesseract binary; no network or downloads.
 */
final class PdfOcrExtractor implements PdfDocumentExtractor
{
    private string $pdfinfo;
    private string $pdftoppm;
    private string $tesseract;
    private string $pdftotext;
    private string $languages;
    private int $maxPages;
    private int $maxPixels;
    private int $maxImageBytes;
    private int $maxPageCharacters;
    private int $maxTotalCharacters;
    private int $maxTotalWallSeconds;
    private $commandRunner;
    private SandboxedProcessRunner $runner;

    public function __construct(
        string $pdfinfo='/usr/bin/pdfinfo',
        string $pdftoppm='/usr/bin/pdftoppm',
        string $tesseract='/usr/bin/tesseract',
        string $pdftotext='/usr/bin/pdftotext',
        string $prlimit='/usr/bin/prlimit',
        string $languages='fas+eng',
        int $maxPages=50,
        int $maxPixels=4000000,
        int $maxImageBytes=20971520,
        int $maxPageCharacters=200000,
        int $maxTotalCharacters=10000000,
        int $maxTotalWallSeconds=3600,
        ?callable $commandRunner=null
    ) {
        foreach([$pdfinfo,$pdftoppm,$tesseract,$pdftotext] as $binary){
            if(!str_starts_with($binary,'/') || str_contains($binary,"\0") ||
                str_contains($binary,'/../') || str_contains($binary,'/./')){
                throw new RuntimeException('OCR executable paths must be absolute and fixed.');
            }
        }
        if(!preg_match('/^[a-z0-9_]+(?:\+[a-z0-9_]+)*$/D',$languages) || strlen($languages)>32 ||
            $maxPages<1 || $maxPages>200 || $maxPixels<100000 || $maxPixels>16000000 ||
            $maxImageBytes<1024 || $maxImageBytes>104857600 ||
            $maxPageCharacters<128 || $maxPageCharacters>1000000 ||
            $maxTotalCharacters<1024 || $maxTotalCharacters>50000000 || $maxTotalWallSeconds<60 || $maxTotalWallSeconds>7200){
            throw new RuntimeException('Invalid OCR languages or resource ceilings.');
        }
        $this->pdfinfo=$pdfinfo;$this->pdftoppm=$pdftoppm;$this->tesseract=$tesseract;$this->pdftotext=$pdftotext;
        $this->languages=$languages;$this->maxPages=$maxPages;$this->maxPixels=$maxPixels;
        $this->maxImageBytes=$maxImageBytes;$this->maxPageCharacters=$maxPageCharacters;
        $this->maxTotalCharacters=$maxTotalCharacters;$this->maxTotalWallSeconds=$maxTotalWallSeconds;$this->commandRunner=$commandRunner;
        $this->runner=new SandboxedProcessRunner($prlimit);
    }

    public function version(): string
    {
        return 'tesseract-ocr-v1-'.str_replace('+','-',$this->languages);
    }

    /** @return array{documents:list<array{path:string,text:string,characters:int}>,total_characters:int,pages:int} */
    public function extract(string $pdfPath,string $workDirectory): array
    {
        $realFile=realpath($pdfPath);$realWork=realpath($workDirectory);
        if($realFile===false || $realWork===false || is_link($pdfPath) || is_link($workDirectory) ||
            !is_file($realFile) || !is_dir($realWork) || !is_readable($realFile) || !is_writable($realWork) ||
            !str_starts_with($realFile,$realWork.DIRECTORY_SEPARATOR) ||
            filesize($realFile)===false || filesize($realFile)>104857600){
            throw new RuntimeException('OCR input must be a bounded regular PDF in the private workspace.');
        }
        $head=file_get_contents($realFile,false,null,0,8);
        if(!is_string($head) || !str_starts_with($head,'%PDF-')){throw new RuntimeException('OCR PDF signature is invalid.');}

        $started=microtime(true);
        // OCR is a fallback only for image-only PDFs; do not duplicate an existing text layer.
        $textLayer=$this->run([$this->pdftotext,'-enc','UTF-8','-q',$realFile,'-'],
            $realWork,$this->limits(15,10,268435456,1048576,1048576));
        if($textLayer['exit_code']!==0){throw new RuntimeException('PDF text-layer probe failed; OCR fallback is not safe to continue.');}
        if(trim($textLayer['stdout'])!==''){throw new RuntimeException('PDF already contains extractable text; OCR fallback is reserved for image-only PDFs.');}
        $info=$this->run([$this->pdfinfo,$realFile],$realWork,$this->limits(15,10,268435456,65536,1048576));
        if($info['exit_code']!==0 || !preg_match('/^Pages:\s*([0-9]+)\s*$/m',$info['stdout'],$match)){
            throw new RuntimeException('PDF page count could not be safely determined.');
        }
        $pages=(int)$match[1];
        if($pages<1 || $pages>$this->maxPages){throw new RuntimeException('PDF page count exceeds OCR ceiling.');}

        $documents=[];$total=0;
        for($page=1;$page<=$pages;$page++){
            if(microtime(true)-$started>$this->maxTotalWallSeconds){throw new RuntimeException('PDF OCR exceeded the total wall-clock budget.');}
            $prefix=$realWork.DIRECTORY_SEPARATOR.'ocr-'.bin2hex(random_bytes(12));
            $image=$prefix.'.png';
            try{
                $render=$this->run([
                    $this->pdftoppm,'-f',(string)$page,'-l',(string)$page,
                    '-singlefile','-scale-to','2000','-png',$realFile,$prefix,
                ],$realWork,$this->limits(25,20,536870912,1024,$this->maxImageBytes));
                if($render['exit_code']!==0 || !is_file($image) || is_link($image)){
                    throw new RuntimeException('PDF page rasterization failed or exceeded its file ceiling.');
                }
                $size=filesize($image);
                $dimensions=@getimagesize($image);
                if(!is_int($size) || $size<1 || $size>$this->maxImageBytes ||
                    !is_array($dimensions) || ($dimensions[2] ?? null)!==IMAGETYPE_PNG ||
                    (int)$dimensions[0]<1 || (int)$dimensions[1]<1 ||
                    (int)$dimensions[0]*(int)$dimensions[1]>$this->maxPixels){
                    throw new RuntimeException('Rasterized PDF page violates PNG dimensions or pixel ceilings.');
                }
                $ocr=$this->run([
                    $this->tesseract,$image,'stdout','-l',$this->languages,'--psm','3',
                ],$realWork,$this->limits(30,25,805306368,2097152,1048576));
                if($ocr['exit_code']!==0){throw new RuntimeException('Tesseract OCR failed; verify configured language packs.');}
                if(microtime(true)-$started>$this->maxTotalWallSeconds){throw new RuntimeException('PDF OCR exceeded the total wall-clock budget.');}
                if(preg_match('//u',$ocr['stdout'])!==1){throw new RuntimeException('Tesseract returned invalid UTF-8.');}
                $text=$this->normalize($ocr['stdout']);
                if($text===''){continue;}
                $characters=mb_strlen($text,'UTF-8');
                if($characters>$this->maxPageCharacters){throw new RuntimeException('OCR page text exceeds character ceiling.');}
                $total+=$characters;
                if($total>$this->maxTotalCharacters){throw new RuntimeException('OCR total text exceeds character ceiling.');}
                $documents[]=['path'=>'page:'.$page,'text'=>$text,'characters'=>$characters];
            }finally{
                if(is_file($image) && !is_link($image)){@unlink($image);}
            }
        }
        if($documents===[]){throw new RuntimeException('OCR produced no readable text for this PDF.');}
        return ['documents'=>$documents,'total_characters'=>$total,'pages'=>$pages];
    }

    private function run(array $command,string $work,array $limits): array
    {
        if($this->commandRunner!==null){
            $result=($this->commandRunner)($command,$work,$limits);
            if(!is_array($result) || !is_string($result['stdout'] ?? null) ||
                !is_int($result['exit_code'] ?? null) ||
                strlen($result['stdout'])>(int)$limits['max_output_bytes']){
                throw new RuntimeException('OCR process runner returned invalid or oversized output.');
            }
            return ['stdout'=>$result['stdout'],'stderr'=>(string)($result['stderr'] ?? ''),'exit_code'=>$result['exit_code']];
        }
        return $this->runner->run($command,$work,$limits);
    }

    private function limits(int $wall,int $cpu,int $memory,int $output,int $file): array
    {
        return ['wall_seconds'=>$wall,'cpu_seconds'=>$cpu,'memory_bytes'=>$memory,
            'max_output_bytes'=>$output,'max_file_bytes'=>$file];
    }

    private function normalize(string $text): string
    {
        $text=str_replace(["\r\n","\r"],"\n",$text);
        $patterns=[
            '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u'=>' ',
            '/[\p{Z}\t ]+/u'=>' ',
            '/ *\n */u'=>"\n",
            '/\n{3,}/u'=>"\n\n",
        ];
        foreach($patterns as $pattern=>$replacement){
            $normalized=preg_replace($pattern,$replacement,$text);
            if(!is_string($normalized)){throw new RuntimeException('OCR text normalization failed.');}
            $text=$normalized;
        }
        return trim($text);
    }
}
