<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use RuntimeException;
use Throwable;

/**
 * Bounded PDF text extraction through Poppler under prlimit.
 * The production process must additionally run inside the dedicated
 * PrivateNetwork/systemd sandbox template.
 */
final class PdfTextExtractor implements PdfDocumentExtractor
{
    private string $pdftotext;
    private string $prlimit;
    private int $wallSeconds;
    private int $cpuSeconds;
    private int $memoryBytes;
    private int $maxOutputBytes;
    private int $maxPages;
    private int $maxPageCharacters;
    private int $maxTotalCharacters;
    private $processRunner;

    public function __construct(
        string $pdftotext = '/usr/bin/pdftotext',
        string $prlimit = '/usr/bin/prlimit',
        int $wallSeconds = 45,
        int $cpuSeconds = 30,
        int $memoryBytes = 536870912,
        int $maxOutputBytes = 20971520,
        int $maxPages = 2000,
        int $maxPageCharacters = 200000,
        int $maxTotalCharacters = 20000000,
        ?callable $processRunner = null
    ) {
        if (!$this->absoluteExecutablePath($pdftotext) || !$this->absoluteExecutablePath($prlimit) ||
            $wallSeconds < 2 || $wallSeconds > 300 || $cpuSeconds < 1 || $cpuSeconds > $wallSeconds ||
            $memoryBytes < 67108864 || $memoryBytes > 2147483648 ||
            $maxOutputBytes < 1024 || $maxOutputBytes > 104857600 ||
            $maxPages < 1 || $maxPages > 10000 ||
            $maxPageCharacters < 128 || $maxPageCharacters > 1000000 ||
            $maxTotalCharacters < 1024 || $maxTotalCharacters > 100000000) {
            throw new RuntimeException('Invalid PDF extraction binary or resource limits.');
        }
        $this->pdftotext=$pdftotext;
        $this->prlimit=$prlimit;
        $this->wallSeconds=$wallSeconds;
        $this->cpuSeconds=$cpuSeconds;
        $this->memoryBytes=$memoryBytes;
        $this->maxOutputBytes=$maxOutputBytes;
        $this->maxPages=$maxPages;
        $this->maxPageCharacters=$maxPageCharacters;
        $this->maxTotalCharacters=$maxTotalCharacters;
        $this->processRunner=$processRunner;
    }

    public function version(): string
    {
        return 'poppler-layout-v1';
    }

    /** @return array{documents:list<array{path:string,text:string,characters:int}>,total_characters:int,pages:int} */
    public function extract(string $pdfPath, string $workDirectory): array
    {
        $realFile=realpath($pdfPath);
        $realWork=realpath($workDirectory);
        if($realFile===false || $realWork===false || is_link($pdfPath) ||
            !is_file($realFile) || !is_dir($realWork) || is_link($workDirectory) ||
            !is_readable($realFile) || !is_writable($realWork) ||
            !str_starts_with($realFile,$realWork.DIRECTORY_SEPARATOR) ||
            filesize($realFile)===false || filesize($realFile)>104857600) {
            throw new RuntimeException('PDF input must be a bounded regular file inside the private extraction workspace.');
        }
        $head=file_get_contents($realFile,false,null,0,8);
        if(!is_string($head) || !str_starts_with($head,'%PDF-')) {
            throw new RuntimeException('PDF input signature is invalid.');
        }

        $result=$this->processRunner !== null
            ? ($this->processRunner)($realFile,$realWork,$this->limits())
            : $this->runPdftotext($realFile,$realWork);
        if(!is_array($result) || !is_string($result['stdout'] ?? null) ||
            !is_int($result['exit_code'] ?? null) || strlen($result['stdout'])>$this->maxOutputBytes) {
            throw new RuntimeException('PDF parser returned an invalid or oversized result.');
        }
        if($result['exit_code']!==0) {
            $diagnostic=substr((string)($result['stderr'] ?? ''),0,500);
            throw new RuntimeException('PDF text extraction failed: '.($diagnostic!==''?$diagnostic:'parser exit '.$result['exit_code']));
        }

        $raw=$result['stdout'];
        if(preg_match('//u',$raw)!==1) {
            throw new RuntimeException('PDF parser output is not valid UTF-8.');
        }
        $pages=explode("\f",$raw);
        if($pages!==[] && trim((string)end($pages))==='') {
            array_pop($pages);
        }
        if(count($pages)>$this->maxPages) {
            throw new RuntimeException('PDF page count exceeds extraction ceiling.');
        }
        $documents=[];
        $total=0;
        foreach($pages as $index=>$pageText) {
            $text=$this->normalize((string)$pageText);
            if($text===''){continue;}
            $characters=mb_strlen($text,'UTF-8');
            if($characters>$this->maxPageCharacters) {
                throw new RuntimeException('A PDF page exceeds the extracted character ceiling.');
            }
            $total+=$characters;
            if($total>$this->maxTotalCharacters) {
                throw new RuntimeException('PDF extracted text exceeds the total character ceiling.');
            }
            $documents[]=['path'=>'page:'.($index+1),'text'=>$text,'characters'=>$characters];
        }
        if($documents===[]) {
            throw new RuntimeException('PDF contains no extractable text; OCR is a separate processing stage.');
        }
        return ['documents'=>$documents,'total_characters'=>$total,'pages'=>count($pages)];
    }

    private function limits(): array
    {
        return ['wall_seconds'=>$this->wallSeconds,'cpu_seconds'=>$this->cpuSeconds,
            'memory_bytes'=>$this->memoryBytes,'max_output_bytes'=>$this->maxOutputBytes];
    }

    private function runPdftotext(string $input,string $workDirectory): array
    {
        if(!is_executable($this->pdftotext) || !is_executable($this->prlimit)) {
            throw new RuntimeException('Poppler or prlimit is unavailable; PDF extraction fails closed.');
        }
        $runner=new SandboxedProcessRunner($this->prlimit);
        return $runner->run([
            $this->pdftotext,'-enc','UTF-8','-layout','-q',$input,'-',
        ],$workDirectory,$this->limits()+['max_file_bytes'=>$this->maxOutputBytes]);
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
            if(!is_string($normalized)){throw new RuntimeException('PDF text normalization failed.');}
            $text=$normalized;
        }
        return trim($text);
    }

    private function absoluteExecutablePath(string $path): bool
    {
        return str_starts_with($path,'/') && !str_contains($path,"\0") &&
            !str_contains($path,'/../') && !str_contains($path,'/./');
    }
}
