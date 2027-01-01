<?php

declare(strict_types=1);

use Raasaad\Resilience\App;
use Raasaad\Resilience\ContentAddressedFilesystemStore;

function googleFontsCssDeliveryTests(PDO $pdo): void
{
    $root=sys_get_temp_dir().'/raasaad-google-font-css-'.bin2hex(random_bytes(6));
    $objectRoot=$root.'/objects';
    $store=new ContentAddressedFilesystemStore($objectRoot);
    $fonts=[
        ['id'=>'65000000-0000-4000-8000-000000000001','name'=>'Roboto-Regular.woff2','weight'=>'400',
         'uri'=>'https://fonts.gstatic.com/s/roboto/v30/Roboto-Regular.woff2'],
        ['id'=>'65000000-0000-4000-8000-000000000002','name'=>'Roboto-Bold.woff2','weight'=>'700',
         'uri'=>'https://fonts.gstatic.com/s/roboto/v30/Roboto-Bold.woff2'],
    ];
    $faces=[];
    $now=gmdate('c');
    foreach($fonts as $index=>$font) {
        $bytes='wOF2'.str_repeat($font['weight'],32);
        $stream=fopen('php://temp','w+b');
        fwrite($stream,$bytes);
        rewind($stream);
        $object=$store->putStream($stream,1048576);
        fclose($stream);
        $fonts[$index]['object']=$object;
        $pdo->prepare(
            "INSERT INTO resilience_cdn_artifacts
             (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
              license_evidence_uri,attribution_text,redistribution_status,state,media_type,byte_size,
              sha256,sri_sha256,sri_sha384,sri_sha512,object_key,retrieved_at,verified_at,
              last_seen_upstream_at,created_at,updated_at)
             VALUES (:id,'google-fonts','','Roboto','v30',:path,:ref,:source,'OFL-1.1',
              'https://github.com/google/fonts/blob/main/ofl/roboto/OFL.txt','Roboto font family; retain OFL notices.',
              'approved','available_verified','font/woff2',:bytes,:sha,:sri256,:sri384,:sri512,:object,
              :now,:now,:now,:now,:now)"
        )->execute([
            'id'=>$font['id'],'path'=>$font['name'],'ref'=>'v30/'.$font['name'],'source'=>$font['uri'],
            'bytes'=>$object['bytes'],'sha'=>$object['sha256'],'object'=>$object['sha256'],
            'sri256'=>'sha256-'.base64_encode(hash('sha256',$bytes,true)),
            'sri384'=>'sha384-'.base64_encode(hash('sha384',$bytes,true)),
            'sri512'=>'sha512-'.base64_encode(hash('sha512',$bytes,true)),'now'=>$now,
        ]);
        $faces[]=[
            'family'=>'Roboto','style'=>'normal','weight'=>$font['weight'],'display'=>'swap',
            'unicode_range'=>'U+0000-00FF','source_uri'=>$font['uri'],'format'=>'woff2',
        ];
    }
    $rawCss='google-fonts-css2-test';
    $cssHash=hash('sha256',$rawCss);
    $metadata=[
        'family'=>'Roboto','weights'=>[400,700],'italic'=>false,'display'=>'swap',
        'css_sha256'=>$cssHash,'css_bytes'=>strlen($rawCss),'font_faces'=>$faces,
    ];
    $pdo->prepare(
        "INSERT INTO resilience_google_fonts_snapshots
         (css_sha256,family_name,weights_json,italic,display_value,css_bytes,metadata_json,fetched_at,created_at,updated_at)
         VALUES (:sha,'Roboto','[400,700]',0,'swap',:bytes,:metadata,:now,:now,:now)"
    )->execute(['sha'=>$cssHash,'bytes'=>strlen($rawCss),'metadata'=>json_encode($metadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),'now'=>$now]);

    $enabled=(int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='google-fonts'")->fetchColumn();
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id='google-fonts'");
    putenv('RESILIENCE_OBJECT_STORE_ROOT='.$objectRoot);
    $app=new App($pdo);
    $headers=['Host'=>'cdn.raasaad.ir'];
    $url='/fonts/google/Roboto/'.$cssHash.'.css';
    $availability=$app->handle('GET','/v1/cdn/fonts/google/availability',$headers,'',['family'=>'Roboto']);
    if($availability['status']!==200 || $availability['body']['family']!=='Roboto' ||
        $availability['body']['versions'][0]['faces']['total']!==2 ||
        $availability['body']['versions'][0]['faces']['available']!==2 ||
        $availability['body']['versions'][0]['faces']['complete']!==true ||
        $availability['body']['versions'][0]['stylesheetUrl']!=='https://cdn.raasaad.ir/fonts/google/Roboto/'.$cssHash.'.css') {
        throw new RuntimeException('Google Fonts availability must publish a stylesheet URL only when every exact local face is verified.');
    }
    $wrongAvailabilityHost=$app->handle('GET','/v1/cdn/fonts/google/availability',['Host'=>'raasaad.ir'],'',['family'=>'Roboto']);
    if($wrongAvailabilityHost['status']!==421) throw new RuntimeException('Google Fonts availability must be restricted to the CDN hostname.');
    $served=$app->handle('GET',$url,$headers,'');
    if($served['status']!==200 || !str_contains($served['body'],"font-family: 'Roboto'") ||
        !str_contains($served['body'],'font-weight: 400') ||
        !str_contains($served['body'],'font-weight: 700') ||
        !str_contains($served['body'],'https://cdn.raasaad.ir/fonts/google/Roboto/v30/Roboto-Regular.woff2') ||
        !str_contains($served['body'],'https://cdn.raasaad.ir/fonts/google/Roboto/v30/Roboto-Bold.woff2') ||
        str_contains($served['body'],'fonts.gstatic.com')) {
        throw new RuntimeException('Google Fonts CSS delivery must rewrite every face to fully verified local WOFF2 URLs only; got status='.(string)$served['status'].' body='.(string)$served['body']);
    }
    if(($served['headers']['Content-Type']??null)!=='text/css; charset=utf-8' ||
        ($served['headers']['Access-Control-Allow-Origin']??null)!=='*' ||
        ($served['headers']['X-Content-Type-Options']??null)!=='nosniff') {
        throw new RuntimeException('Google Fonts CSS delivery must set safe MIME and cross-origin headers.');
    }
    $head=$app->handle('HEAD',$url,$headers,'');
    if($head['status']!==200 || $head['body']!=='' ||
        $head['headers']['Content-Length']!==$served['headers']['Content-Length']) {
        throw new RuntimeException('Google Fonts CSS HEAD must expose the same representation length without a body.');
    }
    $notModified=$app->handle('GET',$url,$headers+['If-None-Match'=>$served['headers']['ETag']],'');
    if($notModified['status']!==304) throw new RuntimeException('Google Fonts CSS must support conditional ETag requests.');
    $wrongHost=$app->handle('GET',$url,['Host'=>'raasaad.ir'],'');
    if($wrongHost['status']!==421) throw new RuntimeException('Google Fonts CSS must be restricted to the CDN hostname.');

    $pdo->prepare("UPDATE resilience_cdn_artifacts SET state='discovered',redistribution_status='pending' WHERE id=:id")
        ->execute(['id'=>$fonts[1]['id']]);
    $partialAvailability=$app->handle('GET','/v1/cdn/fonts/google/availability',$headers,'',['family'=>'Roboto']);
    if($partialAvailability['status']!==200 ||
        $partialAvailability['body']['versions'][0]['faces']['available']!==1 ||
        $partialAvailability['body']['versions'][0]['faces']['complete']!==false ||
        $partialAvailability['body']['versions'][0]['stylesheetUrl']!==null) {
        throw new RuntimeException('Google Fonts availability must withhold the stylesheet URL when even one face is not locally available.');
    }
    $partial=$app->handle('GET',$url,$headers,'');
    if($partial['status']!==503 || str_contains((string)$partial['body'],'fonts.gstatic.com')) {
        throw new RuntimeException('Google Fonts CSS must fail closed instead of returning a partial sheet or external fallback.');
    }
    $pdo->prepare("UPDATE resilience_cdn_artifacts SET state='available_verified',redistribution_status='approved' WHERE id=:id")
        ->execute(['id'=>$fonts[1]['id']]);

    $removeObject=$objectRoot.'/'.$store->relativePathFor($fonts[0]['object']['sha256']);
    if(is_file($removeObject)) unlink($removeObject);
    $missing=$app->handle('GET',$url,$headers,'');
    if($missing['status']!==503) throw new RuntimeException('missing local WOFF2 object must stop CSS delivery.');
    $state=$pdo->prepare('SELECT state FROM resilience_cdn_artifacts WHERE id=:id');
    $state->execute(['id'=>$fonts[0]['id']]);
    if($state->fetchColumn()!=='quarantined') throw new RuntimeException('missing WOFF2 object must be quarantined and audited.');

    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='google-fonts'")->execute(['enabled'=>$enabled]);
    $pdo->prepare("DELETE FROM resilience_cdn_audit_events WHERE artifact_id IN (?,?)")->execute([$fonts[0]['id'],$fonts[1]['id']]);
    $pdo->prepare("DELETE FROM resilience_google_fonts_snapshots WHERE css_sha256=:sha")->execute(['sha'=>$cssHash]);
    $pdo->prepare("DELETE FROM resilience_cdn_artifacts WHERE id IN (?,?)")->execute([$fonts[0]['id'],$fonts[1]['id']]);
    $remove=static function(string $path) use (&$remove):void {
        if(!is_dir($path)||is_link($path)) {if(is_file($path)||is_link($path)) @unlink($path);return;}
        foreach(new DirectoryIterator($path) as $entry) if(!$entry->isDot()) $remove($entry->getPathname());
        @rmdir($path);
    };
    $remove($root);
    putenv('RESILIENCE_OBJECT_STORE_ROOT');
}
