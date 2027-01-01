<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\CdnDependencyAuditService;

try {
    $directory=null;$json=false;$output=null;
    foreach(array_slice($argv,1) as $argument) {
        if($argument==='--json') {$json=true;continue;}
        if(str_starts_with($argument,'--output=')) {$output=substr($argument,9);continue;}
        if(str_starts_with($argument,'--')) throw new InvalidArgumentException('Unknown option: '.$argument);
        if($directory!==null) throw new InvalidArgumentException('Only one site directory may be audited per invocation.');
        $directory=$argument;
    }
    if(!is_string($directory)||$directory==='') {
        throw new InvalidArgumentException('Usage: php bin/audit-site-cdn-dependencies.php <site-build-directory> [--json] [--output=/private/report.json]');
    }
    $report=(new CdnDependencyAuditService())->auditDirectory($directory);
    $encoded=json_encode($report,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
    if($output!==null) {
        if($output===''||str_contains($output,"\0")||is_link($output)||!is_dir(dirname($output))) {
            throw new InvalidArgumentException('Output must be a regular file path in an existing directory.');
        }
        $written=file_put_contents($output,$encoded,LOCK_EX);
        if($written===false||$written!==strlen($encoded)) throw new RuntimeException('Cannot write the dependency audit report.');
        @chmod($output,0600);
        fwrite(STDOUT,'Audit report written: '.$output.PHP_EOL);
    }
    if($json) {
        fwrite(STDOUT,$encoded);
    } else {
        fwrite(STDOUT,"RaaSaaD offline CDN dependency audit\n");
        fwrite(STDOUT,'Files scanned: '.$report['scannedFiles'].'; skipped: '.$report['skippedFiles'].PHP_EOL);
        fwrite(STDOUT,'Unique recognized dependencies: '.$report['summary']['uniqueDependencies'].PHP_EOL);
        foreach($report['summary']['byProvider'] as $provider=>$count) fwrite(STDOUT,'  '.$provider.': '.$count.PHP_EOL);
        fwrite(STDOUT,'Candidate URL mappings (not availability-confirmed): '.$report['summary']['candidateMappings'].PHP_EOL);
        fwrite(STDOUT,'Require availability/context check: '.$report['summary']['requiresAvailabilityOrContext'].PHP_EOL);
        fwrite(STDOUT,'Unsupported or unpinned: '.$report['summary']['unsupportedOrUnpinned'].PHP_EOL);
        fwrite(STDOUT,'Network requests: 0; automatic rewrites: 0.'.PHP_EOL);
        foreach($report['dependencies'] as $item) {
            fwrite(STDOUT,'['.$item['status'].'] '.$item['provider'].' '.$item['sourceUrl'].PHP_EOL);
            if($item['candidateLocalUrl']!==null) fwrite(STDOUT,'  candidate: '.$item['candidateLocalUrl'].PHP_EOL);
            foreach($item['references'] as $reference) fwrite(STDOUT,'  at '.$reference.PHP_EOL);
        }
    }
    exit(0);
} catch(Throwable $e) {
    fwrite(STDERR,'RaaSaaD offline CDN audit failed: '.$e->getMessage().PHP_EOL);
    exit(2);
}
