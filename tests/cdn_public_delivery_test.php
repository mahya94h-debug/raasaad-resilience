<?php

declare(strict_types=1);

use Raasaad\Resilience\App;
use Raasaad\Resilience\ContentAddressedFilesystemStore;

function cdnPublicDeliveryTests(PDO $pdo): void
{
    $cdnEnabled=(int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='cdnjs'")->fetchColumn();
    $jsdelivrEnabled=(int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='jsdelivr'")->fetchColumn();
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id IN ('cdnjs','jsdelivr')");
    $root=sys_get_temp_dir().'/raasaad-cdn-delivery-'.bin2hex(random_bytes(6));
    $objectRoot=$root.'/objects';
    $store=new ContentAddressedFilesystemStore($objectRoot);
    $bytes='window.RaaSaaDDelivery = "verified";';
    $stream=fopen('php://temp','w+b');
    fwrite($stream,$bytes);
    rewind($stream);
    $object=$store->putStream($stream,1048576);
    fclose($stream);
    putenv('RESILIENCE_OBJECT_STORE_ROOT='.$objectRoot);

    $id='20000000-0000-4000-8000-000000000001';
    $insert=$pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
          license_evidence_uri,attribution_text,redistribution_status,state,media_type,byte_size,
          sha256,sri_sha256,sri_sha384,sri_sha512,object_key,retrieved_at,verified_at,
          last_seen_upstream_at,created_at,updated_at)
         VALUES (:id,'cdnjs','',:package,'1.0.0',:path,'1.0.0',
          'https://cdnjs.cloudflare.com/ajax/libs/cdn-delivery-test/1.0.0/jquery.min.js',
          'MIT','https://opensource.org/license/mit/','Test project attribution',
          'approved','available_verified','application/javascript',:bytes,
          :sha,:sri256,:sri384,:sri512,:object,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,
          CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)"
    );
    $insert->execute([
        'id'=>$id,'package'=>'cdn-delivery-test','path'=>'jquery.min.js','bytes'=>$object['bytes'],'sha'=>$object['sha256'],'object'=>$object['sha256'],
        'sri256'=>'sha256-'.base64_encode(hash('sha256',$bytes,true)),
        'sri384'=>'sha384-'.base64_encode(hash('sha384',$bytes,true)),
        'sri512'=>'sha512-'.base64_encode(hash('sha512',$bytes,true)),
    ]);
    $app=new App($pdo);
    $headers=['Host'=>'cdn.raasaad.ir'];
    $served=$app->handle('GET','/cdnjs/cdn-delivery-test/1.0.0/jquery.min.js',$headers,'');
    check($served['status']===200, 'verified local artifact must be publicly addressable without service authentication');
    check($served['internalRedirect']==='/_cdn_objects/'.$store->relativePathFor($object['sha256']), 'delivery must use a private Nginx internal redirect');
    check($served['headers']['Content-Type']==='application/javascript' && $served['headers']['X-Content-Type-Options']==='nosniff', 'delivery must use verified MIME and nosniff');
    check($served['headers']['Access-Control-Allow-Origin']==='*' && $served['headers']['Cross-Origin-Resource-Policy']==='cross-origin', 'static assets must support cross-origin site integration');
    check($served['headers']['Cache-Control']==='public, max-age=3600', 'cache lifetime must remain bounded to support rights revocation');
    $head=$app->handle('HEAD','/cdnjs/cdn-delivery-test/1.0.0/jquery.min.js',$headers,'');
    check($head['status']===200 && $head['internalRedirect']===$served['internalRedirect'], 'HEAD must expose the same verified representation metadata');
    $etag=$served['headers']['ETag'];
    $notModified=$app->handle('GET','/cdnjs/cdn-delivery-test/1.0.0/jquery.min.js',$headers+['If-None-Match'=>$etag],'');
    check($notModified['status']===304, 'matching ETag must return not-modified');
    $wrongHost=$app->handle('GET','/cdnjs/cdn-delivery-test/1.0.0/jquery.min.js',['Host'=>'raasaad.ir'],'');
    check($wrongHost['status']===421, 'artifact delivery must be restricted to the CDN hostname');
    $traversal=$app->handle('GET','/cdnjs/cdn-delivery-test/1.0.0/%2e%2e/private.js',$headers,'');
    check($traversal['status']===404, 'traversal paths must not resolve to artifacts');

    $jsdelivrId='20000000-0000-4000-8000-000000000003';
    $jsdelivrBytes='export default "verified jsDelivr asset";';
    $jsdelivrStream=fopen('php://temp','w+b');
    fwrite($jsdelivrStream,$jsdelivrBytes);
    rewind($jsdelivrStream);
    $jsdelivrObject=$store->putStream($jsdelivrStream,1048576);
    fclose($jsdelivrStream);
    $insertJsdelivr=$pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
          license_evidence_uri,attribution_text,redistribution_status,state,media_type,byte_size,
          sha256,sri_sha256,sri_sha384,sri_sha512,object_key,retrieved_at,verified_at,
          last_seen_upstream_at,created_at,updated_at)
         VALUES (:id,'jsdelivr','@raasaad-test','local-package','1.2.3','dist/index.js','1.2.3',
          'https://cdn.jsdelivr.net/npm/%40raasaad-test/local-package@1.2.3/dist/index.js',
          'MIT','https://opensource.org/license/mit/','Test jsDelivr attribution',
          'approved','available_verified','application/javascript',:bytes,
          :sha,:sri256,:sri384,:sri512,:object,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,
          CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)"
    );
    $insertJsdelivr->execute([
        'id'=>$jsdelivrId,'bytes'=>$jsdelivrObject['bytes'],'sha'=>$jsdelivrObject['sha256'],'object'=>$jsdelivrObject['sha256'],
        'sri256'=>'sha256-'.base64_encode(hash('sha256',$jsdelivrBytes,true)),
        'sri384'=>'sha384-'.base64_encode(hash('sha384',$jsdelivrBytes,true)),
        'sri512'=>'sha512-'.base64_encode(hash('sha512',$jsdelivrBytes,true)),
    ]);
    $jsdelivr=$app->handle('GET','/jsdelivr/npm/%40raasaad-test%2Flocal-package@1.2.3/dist/index.js',$headers,'');
    check($jsdelivr['status']===200 &&
        $jsdelivr['internalRedirect']==='/_cdn_objects/'.$store->relativePathFor($jsdelivrObject['sha256']),
        'scoped jsDelivr assets must resolve to the exact approved private object');
    check($jsdelivr['headers']['Content-Type']==='application/javascript' &&
        $jsdelivr['headers']['Cache-Control']==='public, max-age=3600',
        'jsDelivr delivery must preserve verified MIME and bounded caching');
    $jsdelivrHead=$app->handle('HEAD','/jsdelivr/npm/%40raasaad-test%2Flocal-package@1.2.3/dist/index.js',$headers,'');
    check($jsdelivrHead['status']===200 && $jsdelivrHead['internalRedirect']===$jsdelivr['internalRedirect'],
        'jsDelivr HEAD must expose the same exact object representation');

    $missingId='20000000-0000-4000-8000-000000000002';
    $insert->execute([
        'id'=>$missingId,'package'=>'cdn-delivery-missing','path'=>'jquery.min.js','bytes'=>999,'sha'=>str_repeat('a',64),'object'=>str_repeat('a',64),
        'sri256'=>null,'sri384'=>null,'sri512'=>null,
    ]);
    $missing=$app->handle('GET','/cdnjs/cdn-delivery-missing/1.0.0/jquery.min.js',$headers,'');
    check($missing['status']===503, 'missing local objects must fail closed without origin fallback');
    $state=$pdo->prepare('SELECT state FROM resilience_cdn_artifacts WHERE id=:id');
    $state->execute(['id'=>$missingId]);
    check($state->fetchColumn()==='quarantined', 'missing local objects must be quarantined and audited');

    $remove=static function(string $path) use (&$remove): void {
        if (!is_dir($path) || is_link($path)) { if (is_file($path) || is_link($path)) { @unlink($path); } return; }
        foreach (new DirectoryIterator($path) as $entry) { if (!$entry->isDot()) { $remove($entry->getPathname()); } }
        @rmdir($path);
    };
    $pdo->prepare('DELETE FROM resilience_cdn_audit_events WHERE artifact_id=:id')->execute(['id'=>$jsdelivrId]);
    $pdo->prepare('DELETE FROM resilience_cdn_artifacts WHERE id=:id')->execute(['id'=>$jsdelivrId]);
    $remove($root);
    putenv('RESILIENCE_OBJECT_STORE_ROOT');
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='cdnjs'")->execute(['enabled'=>$cdnEnabled]);
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='jsdelivr'")->execute(['enabled'=>$jsdelivrEnabled]);
}
