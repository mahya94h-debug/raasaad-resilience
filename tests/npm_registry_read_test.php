<?php

declare(strict_types=1);

use Raasaad\Resilience\App;
use Raasaad\Resilience\ContentAddressedFilesystemStore;

function npmRegistryReadTests(PDO $pdo): void
{
    $root = sys_get_temp_dir() . '/raasaad-npm-registry-' . bin2hex(random_bytes(6));
    $objectRoot = $root . '/objects';
    if (!mkdir($root, 0700, true)) {
        throw new RuntimeException('Cannot create npm registry test root.');
    }
    $store = new ContentAddressedFilesystemStore($objectRoot);
    $put = static function (string $bytes) use ($store): array {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $bytes);
        rewind($stream);
        try {
            return $store->putStream($stream, 1048576);
        } finally {
            fclose($stream);
        }
    };
    $sri = static fn (string $algorithm,string $bytes): string =>
        $algorithm . '-' . base64_encode(hash($algorithm,$bytes,true));

    $provider = $pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='npm'")->fetchColumn();
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1,policy_revision='npm-registry-read-test' WHERE provider_id='npm'");
    putenv('RESILIENCE_OBJECT_STORE_ROOT='.$objectRoot);

    $queue = $pdo->prepare(
        "INSERT INTO resilience_npm_change_queue
         (package_name,last_change_seq,is_deleted,status,last_seen_at,created_at,updated_at)
         VALUES (:name,:seq,0,'metadata_fetched',:seen,:created,:updated)
         ON CONFLICT(package_name) DO UPDATE SET last_change_seq=excluded.last_change_seq,
           is_deleted=0,status='metadata_fetched',last_seen_at=excluded.last_seen_at,updated_at=excluded.updated_at"
    );
    $metadataInsert = $pdo->prepare(
        "INSERT INTO resilience_npm_package_metadata
         (package_name,last_change_seq,modified_at,latest_version,version_count,payload_sha256,metadata_json,fetched_at,created_at,updated_at)
         VALUES (:name,:seq,:modified,:latest,:count,:sha,:json,:fetched,:created,:updated)
         ON CONFLICT(package_name) DO UPDATE SET last_change_seq=excluded.last_change_seq,
           modified_at=excluded.modified_at,latest_version=excluded.latest_version,
           version_count=excluded.version_count,payload_sha256=excluded.payload_sha256,
           metadata_json=excluded.metadata_json,fetched_at=excluded.fetched_at,updated_at=excluded.updated_at"
    );
    $savePackument = static function (string $name,string $latest,array $versions,array $tags) use ($queue,$metadataInsert): void {
        $json = json_encode([
            'name'=>$name,'dist-tags'=>$tags,'versions'=>$versions,
            'modified'=>'2027-01-02T00:00:00.000Z',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $now = gmdate('c');
        $seq = 'registry-read-' . substr(hash('sha256',$name),0,12);
        $queue->execute(['name'=>$name,'seq'=>$seq,'seen'=>$now,'created'=>$now,'updated'=>$now]);
        $metadataInsert->execute([
            'name'=>$name,'seq'=>$seq,'modified'=>$now,'latest'=>$latest,
            'count'=>count($versions),'sha'=>hash('sha256',$json),'json'=>$json,
            'fetched'=>$now,'created'=>$now,'updated'=>$now,
        ]);
    };
    $insertArtifact = $pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
          license_evidence_uri,attribution_text,redistribution_status,state,media_type,byte_size,
          sha256,sri_sha256,sri_sha384,sri_sha512,object_key,retrieved_at,verified_at,
          last_seen_upstream_at,created_at,updated_at)
         VALUES (:id,'npm',:namespace,:package,:version,'package.tgz',:version,:source,'MIT',
          'https://opensource.org/license/mit/','Test-only attribution','approved','available_verified',
          'application/gzip',:bytes,:sha,:sri256,:sri384,:sri512,:object,
          CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)"
    );
    $artifacts = [];
    $addArtifact = static function (string $id,string $namespace,string $package,string $version,string $sourcePackage) use ($put,$sri,$insertArtifact,&$artifacts): string {
        $bytes = "tarball-bytes:".$sourcePackage.":".$version;
        $object = $put($bytes);
        $integrity = [
            'sha256'=>$sri('sha256',$bytes),
            'sha384'=>$sri('sha384',$bytes),
            'sha512'=>$sri('sha512',$bytes),
        ];
        $insertArtifact->execute([
            'id'=>$id,'namespace'=>$namespace,'package'=>$package,'version'=>$version,
            'source'=>'https://registry.npmjs.org/'.$sourcePackage.'/-/'.$sourcePackage.'-'.$version.'.tgz',
            'bytes'=>$object['bytes'],'sha'=>$object['sha256'],'object'=>$object['sha256'],
            'sri256'=>$integrity['sha256'],'sri384'=>$integrity['sha384'],'sri512'=>$integrity['sha512'],
        ]);
        $artifacts[]=$id;
        return $object['sha256'];
    };

    $savePackument('raasaad-local-registry-test','2.0.0',[
        '1.0.0'=>[
            'name'=>'raasaad-local-registry-test','version'=>'1.0.0',
            'dist'=>['tarball'=>'https://registry.npmjs.org/raasaad-local-registry-test/-/raasaad-local-registry-test-1.0.0.tgz',
                'integrity'=>'sha512-upstream-placeholder','shasum'=>'old-sha1'],
        ],
        '2.0.0'=>[
            'name'=>'raasaad-local-registry-test','version'=>'2.0.0',
            'dist'=>['tarball'=>'https://registry.npmjs.org/raasaad-local-registry-test/-/raasaad-local-registry-test-2.0.0.tgz',
                'integrity'=>'sha512-not-local'],
        ],
    ],['latest'=>'2.0.0','stable'=>'1.0.0']);
    $digest = $addArtifact('30000000-0000-4000-8000-000000000001','','raasaad-local-registry-test','1.0.0','raasaad-local-registry-test');

    $scoped = '@raasaad-test/local-package';
    $savePackument($scoped,'3.2.1',[
        '3.2.1'=>[
            'name'=>$scoped,'version'=>'3.2.1',
            'dist'=>['tarball'=>'https://registry.npmjs.org/@raasaad-test/local-package/-/local-package-3.2.1.tgz',
                'integrity'=>'sha512-upstream-placeholder'],
        ],
    ],['latest'=>'3.2.1']);
    $scopedDigest = $addArtifact('30000000-0000-4000-8000-000000000002','@raasaad-test','local-package','3.2.1','@raasaad-test/local-package');

    $savePackument('raasaad-missing-object-test','1.0.0',[
        '1.0.0'=>[
            'name'=>'raasaad-missing-object-test','version'=>'1.0.0',
            'dist'=>['tarball'=>'https://registry.npmjs.org/raasaad-missing-object-test/-/1.0.0.tgz',
                'integrity'=>'sha512-placeholder'],
        ],
    ],['latest'=>'1.0.0']);
    $missingId = '30000000-0000-4000-8000-000000000003';
    $insertArtifact->execute([
        'id'=>$missingId,'namespace'=>'','package'=>'raasaad-missing-object-test','version'=>'1.0.0',
        'source'=>'https://registry.npmjs.org/raasaad-missing-object-test/-/1.0.0.tgz',
        'bytes'=>100,'sha'=>str_repeat('a',64),'object'=>str_repeat('a',64),
        'sri256'=>$sri('sha256','placeholder'),'sri384'=>$sri('sha384','placeholder'),'sri512'=>$sri('sha512','placeholder'),
    ]);
    $artifacts[]=$missingId;

    $app = new App($pdo);
    $headers = ['Host'=>'cdn.raasaad.ir','Accept'=>'application/vnd.npm.install-v1+json'];
    $packument = $app->handle('GET','/npm/raasaad-local-registry-test',$headers,'');
    if ($packument['status'] !== 200 || $packument['headers']['Content-Type'] !== 'application/vnd.npm.install-v1+json; charset=utf-8') {
        throw new RuntimeException('npm package endpoint must serve a valid abbreviated local packument.');
    }
    $body = json_decode($packument['body'],true,64,JSON_THROW_ON_ERROR);
    if (array_keys($body['versions']) !== ['1.0.0'] || $body['dist-tags']['latest'] !== '1.0.0') {
        throw new RuntimeException('npm packument must omit versions without a verified local tarball and repair local dist-tags.');
    }
    $dist = $body['versions']['1.0.0']['dist'];
    if ($dist['tarball'] !== 'https://cdn.raasaad.ir/npm/raasaad-local-registry-test/-/1.0.0.tgz' ||
        str_contains($dist['tarball'],'registry.npmjs.org') || isset($dist['shasum']) ||
        !str_contains($dist['integrity'],'sha512-')) {
        throw new RuntimeException('npm packument must rewrite tarball URLs and expose integrity for the exact local bytes.');
    }
    $etag = $packument['headers']['ETag'];
    $notModified = $app->handle('GET','/npm/raasaad-local-registry-test',$headers+['If-None-Match'=>$etag],'');
    if ($notModified['status'] !== 304) {
        throw new RuntimeException('npm packument must support conditional ETag requests.');
    }

    $availability = $app->handle('POST','/v1/cdn/npm/availability',$headers,json_encode([
        'packages'=>[
            ['name'=>'raasaad-local-registry-test','version'=>'1.0.0','integrity'=>$dist['integrity']],
            ['name'=>'raasaad-local-registry-test','version'=>'2.0.0'],
            ['name'=>'raasaad-local-registry-test','version'=>'1.0.0','integrity'=>'sha512-'.base64_encode(str_repeat('x',64))],
        ],
    ],JSON_THROW_ON_ERROR));
    $availabilityRows = $availability['body']['results'] ?? [];
    if ($availability['status'] !== 200 || count($availabilityRows) !== 3 ||
        $availabilityRows[0]['available'] !== true || $availabilityRows[1]['available'] !== false ||
        $availabilityRows[2]['available'] !== false || $availabilityRows[2]['reason'] !== 'integrity_mismatch') {
        throw new RuntimeException('bounded lockfile availability API must confirm exact local package versions and integrity.');
    }
    $wrongAvailabilityHost = $app->handle('POST','/v1/cdn/npm/availability',
        array_merge($headers,['Host'=>'raasaad.ir']),json_encode(['packages'=>[['name'=>'x','version'=>'1.0.0']]],JSON_THROW_ON_ERROR));
    if ($wrongAvailabilityHost['status'] !== 421) {
        throw new RuntimeException('lockfile availability API must be restricted to the CDN hostname.');
    }

    $tarball = $app->handle('GET','/npm/raasaad-local-registry-test/-/1.0.0.tgz',['Host'=>'cdn.raasaad.ir'],'');
    if ($tarball['status'] !== 200 ||
        $tarball['internalRedirect'] !== '/_cdn_objects/'.$store->relativePathFor($digest) ||
        $tarball['headers']['Cache-Control'] !== 'public, max-age=3600') {
        throw new RuntimeException('npm tarball route must serve the exact immutable private object.');
    }
    $head = $app->handle('HEAD','/npm/raasaad-local-registry-test/-/1.0.0.tgz',['Host'=>'cdn.raasaad.ir'],'');
    if ($head['status'] !== 200 || $head['internalRedirect'] !== $tarball['internalRedirect']) {
        throw new RuntimeException('npm tarball HEAD must return the same representation headers.');
    }

    $scopedPackument = $app->handle('GET','/npm/%40raasaad-test%2Flocal-package',$headers,'');
    if ($scopedPackument['status'] !== 200) {
        throw new RuntimeException('scoped npm package names must be supported with encoded slash separators.');
    }
    $scopedBody = json_decode($scopedPackument['body'],true,64,JSON_THROW_ON_ERROR);
    if ($scopedBody['versions']['3.2.1']['dist']['tarball'] !==
        'https://cdn.raasaad.ir/npm/%40raasaad-test%2Flocal-package/-/3.2.1.tgz') {
        throw new RuntimeException('scoped package tarball URLs must preserve npm-compatible encoded coordinates.');
    }
    $scopedTarball = $app->handle('GET','/npm/%40raasaad-test%2Flocal-package/-/3.2.1.tgz',['Host'=>'cdn.raasaad.ir'],'');
    if ($scopedTarball['status'] !== 200 ||
        $scopedTarball['internalRedirect'] !== '/_cdn_objects/'.$store->relativePathFor($scopedDigest)) {
        throw new RuntimeException('scoped npm tarball route must resolve to its exact verified object.');
    }

    $missing = $app->handle('GET','/npm/raasaad-missing-object-test/-/1.0.0.tgz',['Host'=>'cdn.raasaad.ir'],'');
    if ($missing['status'] !== 503) {
        throw new RuntimeException('missing npm objects must fail closed without origin fallback.');
    }
    $state = $pdo->prepare('SELECT state FROM resilience_cdn_artifacts WHERE id=:id');
    $state->execute(['id'=>$missingId]);
    if ($state->fetchColumn() !== 'quarantined') {
        throw new RuntimeException('missing npm objects must be quarantined and audited.');
    }
    $wrongHost = $app->handle('GET','/npm/raasaad-local-registry-test',array_merge($headers,['Host'=>'raasaad.ir']),'');
    if ($wrongHost['status'] !== 421) {
        throw new RuntimeException('npm registry must be restricted to the CDN hostname.');
    }

    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=0 WHERE provider_id='npm'");
    $disabled = $app->handle('GET','/npm/raasaad-local-registry-test',$headers,'');
    if ($disabled['status'] !== 503) {
        throw new RuntimeException('disabling the npm provider must immediately stop registry reads.');
    }
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id='npm'");

    $pdo->prepare('DELETE FROM resilience_cdn_audit_events WHERE artifact_id IN ('.implode(',',array_fill(0,count($artifacts),'?')).')')->execute($artifacts);
    $pdo->prepare('DELETE FROM resilience_cdn_artifacts WHERE id IN ('.implode(',',array_fill(0,count($artifacts),'?')).')')->execute($artifacts);
    $names = ['raasaad-local-registry-test',$scoped,'raasaad-missing-object-test'];
    $marks = implode(',',array_fill(0,count($names),'?'));
    $pdo->prepare('DELETE FROM resilience_npm_package_metadata WHERE package_name IN ('.$marks.')')->execute($names);
    $pdo->prepare('DELETE FROM resilience_npm_change_queue WHERE package_name IN ('.$marks.')')->execute($names);
    $remove = static function (string $path) use (&$remove): void {
        if (!is_dir($path) || is_link($path)) { if (is_file($path) || is_link($path)) { @unlink($path); } return; }
        foreach (new DirectoryIterator($path) as $entry) { if (!$entry->isDot()) { $remove($entry->getPathname()); } }
        @rmdir($path);
    };
    $remove($root);
    putenv('RESILIENCE_OBJECT_STORE_ROOT');
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='npm'")
        ->execute(['enabled'=>(int)$provider]);
}
