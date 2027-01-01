<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use RuntimeException;
use Throwable;

/** Runs fixed absolute executables without a shell under per-process rlimits. */
final class SandboxedProcessRunner
{
    public function __construct(private string $prlimit='/usr/bin/prlimit')
    {
        if(!str_starts_with($prlimit,'/') || str_contains($prlimit,"\0") ||
            str_contains($prlimit,'/../') || str_contains($prlimit,'/./')){
            throw new RuntimeException('Invalid prlimit executable path.');
        }
    }

    /** @param list<string> $command @param array{wall_seconds:int,cpu_seconds:int,memory_bytes:int,max_output_bytes:int,max_file_bytes?:int} $limits
     * @return array{stdout:string,stderr:string,exit_code:int}
     */
    public function run(array $command,string $workDirectory,array $limits): array
    {
        $work=realpath($workDirectory);
        if($work===false || !is_dir($work) || is_link($workDirectory) || !is_writable($work) ||
            !is_executable($this->prlimit) || !function_exists('proc_open') ||
            $command===[] || !is_string($command[0] ?? null) || !str_starts_with($command[0],'/') ||
            !is_executable($command[0]) || count($command)>64){
            throw new RuntimeException('Sandboxed process configuration or executable is unavailable.');
        }
        foreach($command as $argument){
            if(!is_string($argument) || str_contains($argument,"\0") || strlen($argument)>4096){
                throw new RuntimeException('Sandboxed process argument is invalid.');
            }
        }
        $wall=(int)($limits['wall_seconds'] ?? 0);
        $cpu=(int)($limits['cpu_seconds'] ?? 0);
        $memory=(int)($limits['memory_bytes'] ?? 0);
        $maxOutput=(int)($limits['max_output_bytes'] ?? 0);
        $maxFile=(int)($limits['max_file_bytes'] ?? $maxOutput);
        if($wall<1 || $wall>3600 || $cpu<1 || $cpu>$wall ||
            $memory<67108864 || $memory>2147483648 ||
            $maxOutput<1 || $maxOutput>104857600 ||
            $maxFile<1 || $maxFile>104857600){
            throw new RuntimeException('Sandboxed process resource limits are invalid.');
        }
        $wrapped=array_merge([
            $this->prlimit,'--cpu='.$cpu,'--as='.$memory,'--nproc=16',
            '--fsize='.$maxFile,'--nofile=64','--',
        ],$command);
        $pipes=[];
        $process=proc_open($wrapped,[
            0=>['file','/dev/null','r'],
            1=>['pipe','w'],
            2=>['pipe','w'],
        ],$pipes,$work,[
            'PATH'=>'/usr/bin:/bin','HOME'=>$work,'TMPDIR'=>$work,
            'LANG'=>'C.UTF-8','LC_ALL'=>'C.UTF-8','OMP_NUM_THREADS'=>'1','OMP_THREAD_LIMIT'=>'1',
        ],['bypass_shell'=>true]);
        if(!is_resource($process)){throw new RuntimeException('Cannot start sandboxed child process.');}
        stream_set_blocking($pipes[1],false);
        stream_set_blocking($pipes[2],false);
        $stdout='';$stderr='';$exitCode=null;$timedOut=false;$oversized=false;
        $deadline=microtime(true)+$wall;
        try{
            while(true){
                if(microtime(true)>$deadline){$timedOut=true;proc_terminate($process,9);break;}
                $read=[];
                if(!feof($pipes[1])){$read[]=$pipes[1];}
                if(!feof($pipes[2])){$read[]=$pipes[2];}
                if($read!==[]){
                    $write=null;$except=null;
                    @stream_select($read,$write,$except,0,100000);
                    foreach($read as $stream){
                        $chunk=fread($stream,8192);
                        if(!is_string($chunk) || $chunk===''){continue;}
                        if($stream===$pipes[1]){
                            $stdout.=$chunk;
                            if(strlen($stdout)>$maxOutput){$oversized=true;proc_terminate($process,9);break 2;}
                        }elseif(strlen($stderr)<65536){
                            $stderr.=substr($chunk,0,65536-strlen($stderr));
                        }
                    }
                }else{
                    usleep(10000);
                }
                $status=proc_get_status($process);
                if(!$status['running']){
                    if(is_int($status['exitcode']) && $status['exitcode']>=0){$exitCode=$status['exitcode'];}
                    if(feof($pipes[1]) && feof($pipes[2])){break;}
                }
            }
        }catch(Throwable $e){
            proc_terminate($process,9);
            foreach($pipes as $pipe){if(is_resource($pipe)){fclose($pipe);}}
            proc_close($process);
            throw $e;
        }
        foreach($pipes as $pipe){if(is_resource($pipe)){fclose($pipe);}}
        $closed=proc_close($process);
        if($timedOut){throw new RuntimeException('Sandboxed child exceeded its wall-clock timeout.');}
        if($oversized){throw new RuntimeException('Sandboxed child exceeded its stdout ceiling.');}
        return ['stdout'=>$stdout,'stderr'=>$stderr,'exit_code'=>$exitCode ?? $closed];
    }
}
