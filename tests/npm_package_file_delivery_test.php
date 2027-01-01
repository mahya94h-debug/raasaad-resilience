<?php

declare(strict_types=1);

use Raasaad\Resilience\App;
use Raasaad\Resilience\ContentAddressedFilesystemStore;

function npmPackageFileDeliveryTests(PDO $pdo): void
{
    $root=sys_get_temp_dir().'/raasaad-npm-file-delivery-'.bin2hex(random_bytes(6));
    $objectRoot=$root.'/objects';
    $store=new ContentAddressedFilesystemStore($objectRoot);
    $previousRoot=getenv('RESILIENCE_OBJECT_STORE_ROOT');
    $providerEnabled=(int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='npm'")->fetchColumn();
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id='npm'");
    $parentId='68000000-0000-4000-8000-000000000001';
    $fileId='68000000-0000-4000-8000-000000000002';
    $now=gmdate('c');
    $parentBytes='verified scoped npm package tarball';
    $stream=fopen('php://temp','w+b');fwrite($stream,$parentBytes);rewind($stream);
    $parentObject=$store->putStream($stream,1048576);fclose($stream);
    $fileBytes='console.log("RaaSaaD local package file");';
    $stream=fopen('php://temp','w+b');fwrite($stream,$fileBytes);rewind($stream);
    $fileObject=$store->putStream($stream,1048576);fclose($stream);
    $pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
          license_evidence_uri,attribution_text,redistribution_status,state,media_type,byte_size,sha256,object_key,
          retrieved_at,verified_at,created_at,updated_at)
         VALUES (:id,'npm','@scope','widget','1.2.3','package.tgz','1.2.3',
          'https://registry.npmjs.org/@scope/widget/-/widget-1.2.3.tgz','MIT',
          'https://opensource.org/license/mit/','Parent package license reviewed.',
          'approved','available_verified','application/gzip',:bytes,:sha,:object,:now,:now,:now,:now)"
    )->execute(['id'=>$parentId,'bytes'=>$parentObject['bytes'],'sha'=>$parentObject['sha256'],
        'object'=>$parentObject['sha256'],'now'=>$now]);
    $pdo->prepare(
        "INSERT INTO resilience_npm_package_files
         (id,parent_artifact_id,package_name,version,file_path,sha256,object_key,byte_size,media_type,
          sri_sha256,sri_sha384,sri_sha512,scan_engine,scan_version,redistribution_status,state,
          license_id,license_evidence_uri,attribution_text,created_at,updated_at)
         VALUES (:id,:parent,'@scope/widget','1.2.3','dist/index.js',:sha,:object,:bytes,'application/javascript',
          :sri256,:sri384,:sri512,'test-scanner','1.0','approved','available_verified',
          'MIT','https://opensource.org/license/mit/','Retain the upstream MIT copyright and license notice.',:now,:now)"
    )->execute([
        'id'=>$fileId,'parent'=>$parentId,'sha'=>$fileObject['sha256'],'object'=>$fileObject['sha256'],
        'bytes'=>$fileObject['bytes'],
        'sri256'=>'sha256-'.base64_encode(hash('sha256',$fileBytes,true)),
        'sri384'=>'sha384-'.base64_encode(hash('sha384',$fileBytes,true)),
        'sri512'=>'sha512-'.base64_encode(hash('sha512',$fileBytes,true)),'now'=>$now,
    ]);
    putenv('RESILIENCE_OBJECT_STORE_ROOT='.$objectRoot);
    $app=new App($pdo);
    $headers=['Host'=>'cdn.raasaad.ir'];
    $url='/npm/@scope/widget@1.2.3/dist/index.js';
    $availability=$app->handle('POST','/v1/cdn/npm/files/availability',$headers,json_encode([
        'files'=>[
            ['package'=>'@scope/widget','version'=>'1.2.3','path'=>'dist/index.js'],
            ['package'=>'@scope/widget','version'=>'1.2.3','path'=>'dist/not-present.js'],
        ],
    ],JSON_THROW_ON_ERROR));
    if($availability['status']!==200 || $availability['body']['count']!==2 ||
        $availability['body']['data'][0]['available']!==true ||
        $availability['body']['data'][0]['url']!=='https://cdn.raasaad.ir/npm/@scope/widget@1.2.3/dist/index.js' ||
        $availability['body']['data'][0]['sri']['sha512']!=='sha512-'.base64_encode(hash('sha512',$fileBytes,true)) ||
        $availability['body']['data'][1]['available']!==false ||
        $availability['body']['data'][1]['url']!==null) {
        throw new RuntimeException('npm static file availability must expose only exact, fully verified local file URLs and SRI.');
    }
    $wrongAvailabilityHost=$app->handle('POST','/v1/cdn/npm/files/availability',['Host'=>'raasaad.ir'],json_encode([
        'files'=>[['package'=>'@scope/widget','version'=>'1.2.3','path'=>'dist/index.js']],
    ],JSON_THROW_ON_ERROR));
    if($wrongAvailabilityHost['status']!==421) throw new RuntimeException('npm static file availability must be restricted to the CDN hostname.');
    $badCoordinate=$app->handle('POST','/v1/cdn/npm/files/availability',$headers,json_encode([
        'files'=>[['package'=>'@scope/widget','version'=>'1.2.3','path'=>'../secret.js']],
    ],JSON_THROW_ON_ERROR));
    if($badCoordinate['status']!==422) throw new RuntimeException('npm static file availability must reject traversal coordinates.');
    $served=$app->handle('GET',$url,$headers,'');
    if($served['status']!==200 || $served['headers']['Content-Type']!=='application/javascript' ||
        $served['headers']['Access-Control-Allow-Origin']!=='*' ||
        $served['headers']['X-Content-Type-Options']!=='nosniff' ||
        $served['internalRedirect']!=='/_cdn_objects/'.$store->relativePathFor($fileObject['sha256'])) {
        throw new RuntimeException('approved scoped npm static files must be served from the verified private object store using jsDelivr-compatible coordinates.');
    }
    $head=$app->handle('HEAD',$url,$headers,'');
    if($head['status']!==200 || $head['body']!=='' ||
        $head['headers']['Content-Length']!==$served['headers']['Content-Length']) {
        throw new RuntimeException('npm static file HEAD must expose the same representation without a body.');
    }
    $conditional=$app->handle('GET',$url,$headers+['If-None-Match'=>$served['headers']['ETag']],'');
    if($conditional['status']!==304) throw new RuntimeException('npm static file delivery must support conditional ETag requests.');
    $options=$app->handle('OPTIONS',$url,$headers,'');
    if($options['status']!==204 || $options['headers']['Access-Control-Allow-Origin']!=='*') {
        throw new RuntimeException('npm static file delivery must support cross-origin preflight.');
    }
    $wrongHost=$app->handle('GET',$url,['Host'=>'raasaad.ir'],'');
    if($wrongHost['status']!==421) throw new RuntimeException('npm static file delivery must be restricted to the CDN hostname.');
    $traversal=$app->handle('GET','/npm/@scope/widget@1.2.3/../secret.js',$headers,'');
    if($traversal['status']!==404) throw new RuntimeException('npm static file delivery must reject path traversal.');
    $encodedSlash=$app->handle('GET','/npm/@scope/widget@1.2.3/dist%2findex.js',$headers,'');
    if($encodedSlash['status']!==404) throw new RuntimeException('npm static file delivery must reject encoded path separators.');

    $pdo->prepare("UPDATE resilience_cdn_artifacts SET state='quarantined',redistribution_status='revoked' WHERE id=:id")
        ->execute(['id'=>$parentId]);
    $parentRevoked=$app->handle('GET',$url,$headers,'');
    if($parentRevoked['status']!==404) throw new RuntimeException('npm static files must stop serving immediately when parent package rights are revoked.');
    $pdo->prepare("UPDATE resilience_cdn_artifacts SET state='available_verified',redistribution_status='approved' WHERE id=:id")
        ->execute(['id'=>$parentId]);
    $pdo->prepare("UPDATE resilience_npm_package_files SET state='quarantined',redistribution_status='revoked' WHERE id=:id")
        ->execute(['id'=>$fileId]);
    $fileRevoked=$app->handle('GET',$url,$headers,'');
    if($fileRevoked['status']!==404) throw new RuntimeException('revoked npm static files must not be served.');
    $pdo->prepare("DELETE FROM resilience_cdn_audit_events WHERE artifact_id=:id")->execute(['id'=>$parentId]);
    $pdo->prepare("DELETE FROM resilience_npm_package_files WHERE id=:id")->execute(['id'=>$fileId]);
    $pdo->prepare("DELETE FROM resilience_cdn_artifacts WHERE id=:id")->execute(['id'=>$parentId]);
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='npm'")->execute(['enabled'=>$providerEnabled]);
    $remove=static function(string $path) use (&$remove):void {
        if(is_dir($path)&&!is_link($path)) {
            foreach(new DirectoryIterator($path) as $entry) if(!$entry->isDot()) $remove($entry->getPathname());
            @rmdir($path);
        } else @unlink($path);
    };
    $remove($root);
    if($previousRoot===false) putenv('RESILIENCE_OBJECT_STORE_ROOT');
    else putenv('RESILIENCE_OBJECT_STORE_ROOT='.$previousRoot);
}
