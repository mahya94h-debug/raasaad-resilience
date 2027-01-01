<?php

declare(strict_types=1);

use Raasaad\Resilience\App;
use Raasaad\Resilience\ContentAddressedFilesystemStore;

function cdnArtifactAvailabilityTests(PDO $pdo): void
{
    $root=sys_get_temp_dir().'/raasaad-cdn-artifact-availability-'.bin2hex(random_bytes(6));
    $objectRoot=$root.'/objects';
    $store=new ContentAddressedFilesystemStore($objectRoot);
    $previousRoot=getenv('RESILIENCE_OBJECT_STORE_ROOT');
    $providerEnabled=(int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='cdnjs'")->fetchColumn();
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id='cdnjs'");
    $artifactId='69000000-0000-4000-8000-000000000001';
    $now=gmdate('c');
    $bytes='window.jqueryFixture = true;';
    $stream=fopen('php://temp','w+b');fwrite($stream,$bytes);rewind($stream);
    $object=$store->putStream($stream,1048576);fclose($stream);
    $pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
          license_evidence_uri,attribution_text,redistribution_status,state,media_type,byte_size,
          sha256,sri_sha256,sri_sha384,sri_sha512,object_key,retrieved_at,verified_at,
          last_seen_upstream_at,created_at,updated_at)
         VALUES (:id,'cdnjs','','cdn-availability-fixture','9.9.9','test.js','9.9.9',
          'https://cdnjs.cloudflare.com/ajax/libs/cdn-availability-fixture/9.9.9/test.js','MIT',
          'https://opensource.org/license/mit/','Retain the upstream MIT copyright and license notice.',
          'approved','available_verified','application/javascript',:size,:sha,:sri256,:sri384,:sri512,:object,
          :now,:now,:now,:now,:now)"
    )->execute([
        'id'=>$artifactId,'size'=>$object['bytes'],'sha'=>$object['sha256'],'object'=>$object['sha256'],
        'sri256'=>'sha256-'.base64_encode(hash('sha256',$bytes,true)),
        'sri384'=>'sha384-'.base64_encode(hash('sha384',$bytes,true)),
        'sri512'=>'sha512-'.base64_encode(hash('sha512',$bytes,true)),'now'=>$now,
    ]);
    putenv('RESILIENCE_OBJECT_STORE_ROOT='.$objectRoot);
    $app=new App($pdo);
    $headers=['Host'=>'cdn.raasaad.ir'];
    $body=json_encode(['artifacts'=>[
        ['provider'=>'cdnjs','package'=>'cdn-availability-fixture','version'=>'9.9.9','path'=>'test.js'],
        ['provider'=>'cdnjs','package'=>'cdn-availability-fixture','version'=>'9.9.9','path'=>'missing.js'],
    ]],JSON_THROW_ON_ERROR);
    $response=$app->handle('POST','/v1/cdn/availability',$headers,$body);
    if($response['status']!==200||$response['body']['count']!==2||
        $response['body']['data'][0]['available']!==true||
        $response['body']['data'][0]['url']!=='https://cdn.raasaad.ir/cdnjs/cdn-availability-fixture/9.9.9/test.js'||
        $response['body']['data'][0]['sri']['sha512']!=='sha512-'.base64_encode(hash('sha512',$bytes,true))||
        $response['body']['data'][1]['available']!==false||$response['body']['data'][1]['url']!==null) {
        throw new RuntimeException('cdnjs availability must return only exact locally verified artifact URLs and SRI values.');
    }
    $wrongHost=$app->handle('POST','/v1/cdn/availability',['Host'=>'raasaad.ir'],$body);
    if($wrongHost['status']!==421) throw new RuntimeException('cdnjs availability must be restricted to the CDN hostname.');
    $unsafe=$app->handle('POST','/v1/cdn/availability',$headers,json_encode(['artifacts'=>[
        ['provider'=>'cdnjs','package'=>'cdn-availability-fixture','version'=>'9.9.9','path'=>'../private.js'],
    ]],JSON_THROW_ON_ERROR));
    if($unsafe['status']!==422) throw new RuntimeException('cdnjs availability must reject traversal paths.');
    $pdo->prepare("UPDATE resilience_cdn_artifacts SET sri_sha512='sha512-invalid' WHERE id=:id")->execute(['id'=>$artifactId]);
    $tampered=$app->handle('POST','/v1/cdn/availability',$headers,json_encode(['artifacts'=>[
        ['provider'=>'cdnjs','package'=>'cdn-availability-fixture','version'=>'9.9.9','path'=>'test.js'],
    ]],JSON_THROW_ON_ERROR));
    if($tampered['body']['data'][0]['available']!==false) {
        throw new RuntimeException('cdnjs availability must verify all SRI digests against the exact private object bytes.');
    }
    $pdo->prepare("UPDATE resilience_cdn_artifacts SET sri_sha512=:sri WHERE id=:id")
        ->execute(['sri'=>'sha512-'.base64_encode(hash('sha512',$bytes,true)),'id'=>$artifactId]);
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=0 WHERE provider_id='cdnjs'");
    $disabled=$app->handle('POST','/v1/cdn/availability',$headers,$body);
    if($disabled['status']!==503) throw new RuntimeException('disabled cdnjs provider must not report assets as available.');
    $pdo->prepare("DELETE FROM resilience_cdn_artifacts WHERE id=:id")->execute(['id'=>$artifactId]);
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='cdnjs'")->execute(['enabled'=>$providerEnabled]);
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
