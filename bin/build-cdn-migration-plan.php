<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\CdnMigrationPlanService;

try {
    $input=null;$output=null;
    foreach(array_slice($argv,1) as $argument) {
        if(str_starts_with($argument,'--output=')) {$output=substr($argument,9);continue;}
        if(str_starts_with($argument,'--')) throw new InvalidArgumentException('Unknown option: '.$argument);
        if($input!==null) throw new InvalidArgumentException('Only one audit report may be supplied.');
        $input=$argument;
    }
    if(!is_string($input)||$input===''||is_link($input)||!is_file($input)) {
        throw new InvalidArgumentException('Usage: php bin/build-cdn-migration-plan.php <audit-report.json> [--output=/private/plan.json]');
    }
    $size=filesize($input);
    if($size===false||$size<1||$size>10485760) throw new InvalidArgumentException('Audit report must be between 1 byte and 10 MiB.');
    $raw=file_get_contents($input);
    if(!is_string($raw)) throw new RuntimeException('Cannot read audit report.');
    $report=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    if(!is_array($report)||array_is_list($report)) throw new InvalidArgumentException('Audit report must be a JSON object.');
    $plan=(new CdnMigrationPlanService())->build($report);
    $encoded=json_encode($plan,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
    if($output!==null) {
        if($output===''||str_contains($output,"\0")||is_link($output)||!is_dir(dirname($output))) {
            throw new InvalidArgumentException('Output must be a regular file path in an existing directory.');
        }
        $written=file_put_contents($output,$encoded,LOCK_EX);
        if($written===false||$written!==strlen($encoded)) throw new RuntimeException('Cannot write migration plan.');
        @chmod($output,0600);
        fwrite(STDOUT,'Migration plan written: '.$output.PHP_EOL);
    }
    fwrite(STDOUT,$encoded);
    exit(0);
} catch(Throwable $e) {
    fwrite(STDERR,'RaaSaaD migration plan generation failed: '.$e->getMessage().PHP_EOL);
    exit(2);
}
