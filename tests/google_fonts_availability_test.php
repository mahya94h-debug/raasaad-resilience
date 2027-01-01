<?php

declare(strict_types=1);

use Raasaad\Resilience\App;
use Raasaad\Resilience\ContentAddressedFilesystemStore;

function googleFontsAvailabilityTests(PDO $pdo): void
{
    $root=sys_get_temp_dir().'/raasaad-google-font-availability-'.bin2hex(random_bytes(6));
    $objectRoot=$root.'/objects';
    $store=new ContentAddressedFilesystemStore($objectRoot);
    $fontBytes='wOF2'.str_repeat('availability-test',4);
    $stream=fopen('php://temp','w+b');
    fwrite($stream,$fontBytes);
    rewind($stream);
    $object=$store->putStream($stream,1048576);
    fclose($stream);

    $enabled=(int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='google-fonts'")->fetchColumn();
    $artifactId='66000000-0000-4000-8000-000000000001';
    $now=gmdate('c');
    $source='https://fonts.gstatic.com/s/roboto/v30/Roboto-Regular.woff2';
    $pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
          license_evidence_uri,attribution_text,redistribution_status,state,media_type,byte_size,
          sha256,sri_sha256,sri_sha384,sri_sha512,object_key,retrieved_at,verified_at,
          last_seen_upstream_at,created_at,updated_at)
         VALUES (:id,'google-fonts','','Roboto','v30','Roboto-Regular.woff2','v30/Roboto-Regular.woff2',:source,
          'OFL-1.1','https://github.com/google/fonts/blob/main/ofl/roboto/OFL.txt',
          'Roboto font family; retain OFL notices.','approved','available_verified','font/woff2',:bytes,
          :sha,:sri256,:sri384,:sri512,:object,:now,:now,:now,:now,:now)"
    )->execute([
        'id'=>$artifactId,'source'=>$source,'bytes'=>$object['bytes'],'sha'=>$object['sha256'],
        'sri256'=>'sha256-'.base64_encode(hash('sha256',$fontBytes,true)),
        'sri384'=>'sha384-'.base64_encode(hash('sha384',$fontBytes,true)),
        'sri512'=>'sha512-'.base64_encode(hash('sha512',$fontBytes,true)),
        'object'=>$object['sha256'],'now'=>$now,
    ]);
    $rawCss='google-fonts-availability-css';
    $cssHash=hash('sha256',$rawCss);
    $metadata=[
        'family'=>'Roboto','weights'=>[400],'italic'=>false,'display'=>'swap',
        'css_sha256'=>$cssHash,'css_bytes'=>strlen($rawCss),
        'font_faces'=>[[
            'family'=>'Roboto','style'=>'normal','weight'=>'400','display'=>'swap',
            'unicode_range'=>'U+0000-00FF','source_uri'=>$source,'format'=>'woff2',
        ]],
    ];
    $pdo->prepare(
        "INSERT INTO resilience_google_fonts_snapshots
         (css_sha256,family_name,weights_json,italic,display_value,css_bytes,metadata_json,fetched_at,created_at,updated_at)
         VALUES (:sha,'Roboto','[400]',0,'swap',:bytes,:metadata,:now,:now,:now)"
    )->execute(['sha'=>$cssHash,'bytes'=>strlen($rawCss),
        'metadata'=>json_encode($metadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),'now'=>$now]);

    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id='google-fonts'");
    putenv('RESILIENCE_OBJECT_STORE_ROOT='.$objectRoot);
    $app=new App($pdo);
    $headers=['Host'=>'cdn.raasaad.ir'];
    $response=$app->handle('GET','/v1/cdn/fonts/google/availability',$headers,'',['family'=>'Roboto']);
    if($response['status']!==200 || $response['body']['versions'][0]['faces']['available']!==1 ||
        $response['body']['versions'][0]['faces']['complete']!==true ||
        $response['body']['versions'][0]['stylesheetUrl']!=='https://cdn.raasaad.ir/fonts/google/Roboto/'.$cssHash.'.css') {
        throw new RuntimeException('Google Fonts availability must expose the exact stylesheet URL only for a complete local family snapshot.');
    }
    $stylesheetPath='/fonts/google/Roboto/'.$cssHash.'.css';
    $stylesheet=$app->handle('GET',$stylesheetPath,$headers,'');
    $expectedFontUrl='https://cdn.raasaad.ir/fonts/google/Roboto/v30/Roboto-Regular.woff2';
    if($stylesheet['status']!==200||$stylesheet['headers']['Content-Type']!=='text/css; charset=utf-8'||
        !str_contains($stylesheet['body'],"font-family: 'Roboto';")||
        !str_contains($stylesheet['body'],"src: url('".$expectedFontUrl."') format('woff2');")||
        !str_contains($stylesheet['body'],'unicode-range: U+0000-00FF;')||
        !str_contains($stylesheet['headers']['Cache-Control'],'must-revalidate')) {
        throw new RuntimeException('Google Fonts CSS2 stylesheet URL must render only verified local WOFF2 URLs with preserved face descriptors.');
    }
    $stylesheetHead=$app->handle('HEAD',$stylesheetPath,$headers,'');
    if($stylesheetHead['status']!==200||$stylesheetHead['body']!==''||
        $stylesheetHead['headers']['ETag']!==$stylesheet['headers']['ETag']) {
        throw new RuntimeException('Google Fonts CSS2 stylesheet HEAD must return the same representation without a body.');
    }
    $stylesheet304=$app->handle('GET',$stylesheetPath,$headers+['If-None-Match'=>$stylesheet['headers']['ETag']],'');
    if($stylesheet304['status']!==304) throw new RuntimeException('Google Fonts CSS2 stylesheet must support ETag revalidation.');
    $stylesheetWrongHost=$app->handle('GET',$stylesheetPath,['Host'=>'raasaad.ir'],'');
    if($stylesheetWrongHost['status']!==421) throw new RuntimeException('Google Fonts CSS2 stylesheet must be restricted to the CDN hostname.');

    $objectPath=$objectRoot.'/'.$store->relativePathFor($object['sha256']);
    $originalObject=file_get_contents($objectPath);
    if(!is_string($originalObject)||file_put_contents($objectPath,str_repeat('X',strlen($fontBytes)))!==strlen($fontBytes)) {
        throw new RuntimeException('Google Fonts test could not create a same-size object integrity mismatch.');
    }
    $tamperedAvailability=$app->handle('GET','/v1/cdn/fonts/google/availability',$headers,'',['family'=>'Roboto']);
    if($tamperedAvailability['body']['versions'][0]['faces']['complete']!==false||
        $tamperedAvailability['body']['versions'][0]['stylesheetUrl']!==null) {
        throw new RuntimeException('Google Fonts availability must reject same-size objects with an incorrect digest.');
    }
    $tamperedStylesheet=$app->handle('GET',$stylesheetPath,$headers,'');
    if($tamperedStylesheet['status']!==503) throw new RuntimeException('Google Fonts CSS must fail closed when a local font object digest is wrong.');
    file_put_contents($objectPath,$originalObject);
    $pdo->prepare("UPDATE resilience_cdn_artifacts SET state='available_verified' WHERE id=:id")->execute(['id'=>$artifactId]);
    $pdo->prepare("DELETE FROM resilience_cdn_audit_events WHERE artifact_id=:id")->execute(['id'=>$artifactId]);

    $wrongHost=$app->handle('GET','/v1/cdn/fonts/google/availability',['Host'=>'raasaad.ir'],'',['family'=>'Roboto']);
    if($wrongHost['status']!==421) throw new RuntimeException('Google Fonts availability must reject non-CDN hosts.');
    $invalid=$app->handle('GET','/v1/cdn/fonts/google/availability',$headers,'',['family'=>'R']);
    if($invalid['status']!==422) throw new RuntimeException('Google Fonts availability must validate family names.');
    $pdo->prepare("UPDATE resilience_cdn_artifacts SET source_uri='https://fonts.gstatic.com/s/roboto/v30/Other.woff2' WHERE id=:id")
        ->execute(['id'=>$artifactId]);
    $mismatch=$app->handle('GET','/v1/cdn/fonts/google/availability',$headers,'',['family'=>'Roboto']);
    if($mismatch['body']['versions'][0]['faces']['complete']!==false ||
        $mismatch['body']['versions'][0]['stylesheetUrl']!==null) {
        throw new RuntimeException('Google Fonts availability must bind each local object to the exact discovered upstream source URI.');
    }
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=0 WHERE provider_id='google-fonts'")->execute();
    $disabled=$app->handle('GET','/v1/cdn/fonts/google/availability',$headers,'',['family'=>'Roboto']);
    if($disabled['status']!==404) throw new RuntimeException('Disabled Google Fonts provider must not publish family availability.');
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='google-fonts'")->execute(['enabled'=>$enabled]);
    $pdo->prepare("DELETE FROM resilience_google_fonts_snapshots WHERE css_sha256=:sha")->execute(['sha'=>$cssHash]);
    $pdo->prepare("DELETE FROM resilience_cdn_artifacts WHERE id=:id")->execute(['id'=>$artifactId]);
    $remove=static function(string $path) use (&$remove):void {
        if(!is_dir($path)||is_link($path)) {if(is_file($path)||is_link($path)) @unlink($path);return;}
        foreach(new DirectoryIterator($path) as $entry) if(!$entry->isDot()) $remove($entry->getPathname());
        @rmdir($path);
    };
    $remove($root);
    putenv('RESILIENCE_OBJECT_STORE_ROOT');
}
