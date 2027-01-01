<?php

declare(strict_types=1);

use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\NpmTarballIngestionService;
use Raasaad\Resilience\NpmTarballValidator;
use Raasaad\Resilience\SafeHttpStreamFetcher;

function npmTarballIngestionTests(PDO $pdo): void
{
    $root = sys_get_temp_dir() . '/raasaad-npm-ingest-' . bin2hex(random_bytes(6));
    $objects = $root . '/objects';
    $quarantine = $root . '/quarantine';
    if (!mkdir($root, 0700, true)) {
        throw new RuntimeException('Cannot create npm ingestion test root.');
    }

    $makeTarball = static function (string $package, string $version): string {
        $manifest = json_encode(['name'=>$package,'version'=>$version,'main'=>'index.js'], JSON_THROW_ON_ERROR);
        $header = static function (string $name, string $body, string $type = '0'): string {
            $h = str_repeat("\0", 512);
            $put = static function (string &$target, int $offset, int $length, string $value): void {
                $target = substr_replace($target, str_pad($value, $length, "\0"), $offset, $length);
            };
            $put($h, 0, 100, $name);
            $put($h, 100, 8, sprintf('%07o', 0644) . "\0");
            $put($h, 108, 8, sprintf('%07o', 0) . "\0");
            $put($h, 116, 8, sprintf('%07o', 0) . "\0");
            $put($h, 124, 12, sprintf('%011o', strlen($body)) . "\0");
            $put($h, 136, 12, sprintf('%011o', 0) . "\0");
            $put($h, 148, 8, '        ');
            $put($h, 156, 1, $type);
            $put($h, 257, 6, "ustar\0");
            $put($h, 263, 2, '00');
            $sum = 0;
            for ($i=0; $i<512; $i++) { $sum += ord($h[$i]); }
            $put($h, 148, 8, sprintf('%06o', $sum) . "\0 ");
            return $h . $body . str_repeat("\0", (512 - (strlen($body) % 512)) % 512);
        };
        $tar = $header('package/', '', '5')
            . $header('package/package.json', $manifest)
            . $header('package/index.js', 'module.exports = true;')
            . str_repeat("\0", 1024);
        return gzencode($tar, 6);
    };

    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1,policy_revision='npm-ingestion-test' WHERE provider_id='npm'");
    $store = new ContentAddressedFilesystemStore($objects);
    $insert = $pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
          license_evidence_uri,attribution_text,redistribution_status,state,sri_sha512,created_at,updated_at)
         VALUES (:id,'npm','',:package,:version,'package.tgz',:version,:source,'MIT',
          'https://opensource.org/license/mit/','Test-only attribution','approved',
          'eligible_pending_ingestion',:sri,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)"
    );
    $fetchService = static function (string $id, string $package, string $version, string $bytes, string $sri,
        callable $scanner) use ($pdo,$store,$quarantine,$insert): NpmTarballIngestionService {
        $insert->execute([
            'id'=>$id,'package'=>$package,'version'=>$version,
            'source'=>'https://registry.npmjs.org/'.$package.'/-/'.$package.'-'.$version.'.tgz',
            'sri'=>$sri,
        ]);
        $targetBody = $bytes;
        $fetcher = new SafeHttpStreamFetcher(
            static fn (string $host): array => ['93.184.216.34'],
            static function (string $host,string $path,string $ip,string $targetPath,int $maxBytes) use ($targetBody): array {
                file_put_contents($targetPath, $targetBody);
                return ['status'=>200,'headers'=>['content-type'=>'application/octet-stream'],'bytes'=>strlen($targetBody)];
            }
        );
        return new NpmTarballIngestionService(
            $pdo,$fetcher,new NpmTarballValidator(),$store,
            $quarantine,$scanner,104857600
        );
    };

    $goodBytes = $makeTarball('widget','1.0.0');
    $goodId = '20000000-0000-4000-8000-000000000001';
    $goodSri = 'sha512-' . base64_encode(hash('sha512',$goodBytes,true));
    $clean = static fn (string $path): array => ['status'=>'clean','engine'=>'test-clamav','version'=>'1.0'];
    $service = $fetchService($goodId,'widget','1.0.0',$goodBytes,$goodSri,$clean);
    $result = $service->ingest($goodId);
    if ($result['state'] !== 'available_verified' || $result['entries'] !== 3 ||
        !$store->verify($result['sha256'])) {
        throw new RuntimeException('rights-approved npm tarball should be verified and stored privately.');
    }

    $mismatchId = '20000000-0000-4000-8000-000000000002';
    $mismatch = $fetchService($mismatchId,'widget-bad','1.0.0',$goodBytes,
        'sha512-' . base64_encode(str_repeat('x',64)),$clean);
    try {
        $mismatch->ingest($mismatchId);
        throw new RuntimeException('npm SRI mismatch must be rejected.');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'npm SRI mismatch must be rejected.') { throw $e; }
    }
    $state = $pdo->prepare('SELECT state FROM resilience_cdn_artifacts WHERE id=:id');
    $state->execute(['id'=>$mismatchId]);
    if ($state->fetchColumn() !== 'quarantined') {
        throw new RuntimeException('npm SRI mismatch must quarantine the artifact.');
    }

    $retryId = '20000000-0000-4000-8000-000000000003';
    $retryBytes = $makeTarball('widget-retry','1.0.0');
    $retrySri = 'sha512-' . base64_encode(hash('sha512',$retryBytes,true));
    $retry = $fetchService($retryId,'widget-retry','1.0.0',$retryBytes,$retrySri,
        static function (string $path): array { throw new RuntimeException('clamd unavailable'); });
    try {
        $retry->ingest($retryId);
        throw new RuntimeException('scanner outage must fail closed.');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'scanner outage must fail closed.') { throw $e; }
    }
    $state->execute(['id'=>$retryId]);
    if ($state->fetchColumn() !== 'eligible_pending_ingestion') {
        throw new RuntimeException('scanner outage must leave an eligible artifact retryable, not mark it clean or infected.');
    }

    $infectedId = '20000000-0000-4000-8000-000000000004';
    $infectedBytes = $makeTarball('widget-infected','1.0.0');
    $infectedSri = 'sha512-' . base64_encode(hash('sha512',$infectedBytes,true));
    $infected = $fetchService($infectedId,'widget-infected','1.0.0',$infectedBytes,$infectedSri,
        static fn (string $path): array => ['status'=>'infected','engine'=>'test-clamav','version'=>'1.0']);
    try {
        $infected->ingest($infectedId);
        throw new RuntimeException('infected npm tarball must be rejected.');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'infected npm tarball must be rejected.') { throw $e; }
    }
    $state->execute(['id'=>$infectedId]);
    if ($state->fetchColumn() !== 'quarantined') {
        throw new RuntimeException('infected npm tarball must be quarantined.');
    }

    $revokedId = '20000000-0000-4000-8000-000000000006';
    $revokedBytes = $makeTarball('widget-revoked','1.0.0');
    $revokedSri = 'sha512-' . base64_encode(hash('sha512',$revokedBytes,true));
    $revokedScanner = static function (string $path) use ($pdo,$revokedId): array {
        $pdo->prepare("UPDATE resilience_cdn_artifacts SET state='withdrawn',redistribution_status='revoked' WHERE id=:id")
            ->execute(['id'=>$revokedId]);
        return ['status'=>'clean','engine'=>'test-clamav','version'=>'1.0'];
    };
    $revoked = $fetchService($revokedId,'widget-revoked','1.0.0',$revokedBytes,$revokedSri,$revokedScanner);
    try {
        $revoked->ingest($revokedId);
        throw new RuntimeException('rights revoked during download must prevent publication.');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'rights revoked during download must prevent publication.') { throw $e; }
    }
    $rights = $pdo->prepare('SELECT state,redistribution_status FROM resilience_cdn_artifacts WHERE id=:id');
    $rights->execute(['id'=>$revokedId]);
    $rightsRow = $rights->fetch(PDO::FETCH_ASSOC);
    if ($rightsRow['state'] !== 'withdrawn' || $rightsRow['redistribution_status'] !== 'revoked') {
        throw new RuntimeException('rights revocation during transfer must remain authoritative.');
    }
    $published = $pdo->prepare("SELECT COUNT(*) FROM resilience_cdn_audit_events WHERE artifact_id=:id AND action='npm_tarball_ingested'");
    $published->execute(['id'=>$revokedId]);
    if ((int) $published->fetchColumn() !== 0) {
        throw new RuntimeException('revoked npm artifact must not create a publication audit event.');
    }

    $wrongManifestId = '20000000-0000-4000-8000-000000000005';
    $wrongManifestBytes = $makeTarball('not-the-catalog-package','1.0.0');
    $wrongManifestSri = 'sha512-' . base64_encode(hash('sha512',$wrongManifestBytes,true));
    $wrongManifest = $fetchService($wrongManifestId,'expected-package','1.0.0',$wrongManifestBytes,$wrongManifestSri,$clean);
    try {
        $wrongManifest->ingest($wrongManifestId);
        throw new RuntimeException('package manifest coordinate mismatch must be rejected.');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'package manifest coordinate mismatch must be rejected.') { throw $e; }
    }
    $state->execute(['id'=>$wrongManifestId]);
    if ($state->fetchColumn() !== 'quarantined') {
        throw new RuntimeException('package manifest mismatch must quarantine the artifact.');
    }

    $ids = [$goodId,$mismatchId,$retryId,$infectedId,$wrongManifestId,$revokedId];
    $marks = implode(',', array_fill(0,count($ids),'?'));
    $pdo->prepare('DELETE FROM resilience_cdn_audit_events WHERE artifact_id IN ('.$marks.')')->execute($ids);
    $pdo->prepare('DELETE FROM resilience_cdn_artifacts WHERE id IN ('.$marks.')')->execute($ids);
    $remove = static function (string $path) use (&$remove): void {
        if (!is_dir($path) || is_link($path)) { if (is_file($path) || is_link($path)) { @unlink($path); } return; }
        foreach (new DirectoryIterator($path) as $entry) { if (!$entry->isDot()) { $remove($entry->getPathname()); } }
        @rmdir($path);
    };
    $remove($root);
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=0 WHERE provider_id='npm'");
}
