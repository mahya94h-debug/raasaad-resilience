<?php

declare(strict_types=1);

use Raasaad\Resilience\App;

function cdnCatalogReadTests(PDO $pdo): void
{
    $app=new App($pdo);
    $headers=['Host'=>'cdn.raasaad.ir'];
    $search=$app->handle('GET','/v1/cdn/search',$headers,'',['q'=>'cdn-delivery-test','provider'=>'cdnjs','limit'=>'10']);
    check($search['status']===200 && $search['body']['total']===1, 'public catalog search must expose only verified approved artifacts');
    $entry=$search['body']['data'][0];
    check($entry['url']==='https://cdn.raasaad.ir/cdnjs/cdn-delivery-test/1.0.0/jquery.min.js', 'catalog search must return the stable cdnjs delivery URL');
    check($entry['sri']['sha512']!==null && !array_key_exists('source_uri',$entry), 'catalog search must expose SRI but not internal upstream provenance URLs');
    $fontEnabled=(int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='google-fonts'")->fetchColumn();
    $fontHidden=$app->handle('GET','/v1/cdn/search',$headers,'',['q'=>'Roboto','provider'=>'google-fonts','limit'=>'10']);
    check($fontHidden['status']===200 && $fontHidden['body']['total']===0, 'disabled Google Fonts provider must not leak assets through public catalog search');
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id='google-fonts'");
    $fontSearch=$app->handle('GET','/v1/cdn/search',$headers,'',['q'=>'Roboto','provider'=>'google-fonts','limit'=>'10']);
    check($fontSearch['status']===200 && $fontSearch['body']['total']===1 &&
        $fontSearch['body']['data'][0]['url']==='https://cdn.raasaad.ir/fonts/google/Roboto/v30/Roboto-Regular.woff2',
        'Google Fonts catalog search must emit the local binary delivery URL');
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='google-fonts'")->execute(['enabled'=>$fontEnabled]);
    $status=$app->handle('GET','/v1/cdn/status',$headers,'');
    check($status['status']===200 && $status['body']['artifacts']['availableVerified']===1 &&
        $status['body']['artifacts']['inactiveAvailableVerified']===1,
        'public status must separate verified assets from disabled providers');
    check($status['body']['coverage']===null && str_contains($status['body']['coverageNote'],'denominator'), 'coverage must not be fabricated without an observed dependency denominator');
    $invalid=$app->handle('GET','/v1/cdn/search',$headers,'',['q'=>'x']);
    check($invalid['status']===422, 'catalog search must enforce a minimum query length');
    $unknownProvider=$app->handle('GET','/v1/cdn/search',$headers,'',['q'=>'jquery','provider'=>'not-a-provider']);
    check($unknownProvider['status']===422, 'unknown catalog providers must be rejected');
    $wrongHost=$app->handle('GET','/v1/cdn/status',['Host'=>'raasaad.ir'],'');
    check($wrongHost['status']===421, 'public catalog API must be restricted to the CDN hostname');
    check(is_file(dirname(__DIR__).'/public/guide/index.html'), 'Persian developer portal page must be part of the public web root');
}
