<?php

declare(strict_types=1);

use Raasaad\Resilience\App;

function cdnCatalogReadTests(PDO $pdo): void
{
    $app=new App($pdo);
    $providerStates=$pdo->query("SELECT provider_id,enabled FROM resilience_cdn_providers WHERE provider_id IN ('cdnjs','npm','jsdelivr')")->fetchAll(PDO::FETCH_KEY_PAIR);
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id IN ('cdnjs','npm','jsdelivr')");
    $headers=['Host'=>'cdn.raasaad.ir'];
    $search=$app->handle('GET','/v1/cdn/search',$headers,'',['q'=>'cdn-delivery-test','provider'=>'cdnjs','limit'=>'10']);
    check($search['status']===200 && $search['body']['total']===1, 'public catalog search must expose only verified approved artifacts');
    $entry=$search['body']['data'][0];
    check($entry['url']==='https://cdn.raasaad.ir/cdnjs/cdn-delivery-test/1.0.0/jquery.min.js', 'catalog search must return the stable cdnjs delivery URL');
    check($entry['sri']['sha512']!==null && !array_key_exists('source_uri',$entry), 'catalog search must expose SRI but not internal upstream provenance URLs');
    $status=$app->handle('GET','/v1/cdn/status',$headers,'');
    check($status['status']===200 && $status['body']['artifacts']['availableVerified']===1, 'public status must report measured verified artifact counts');
    check($status['body']['coverage']===null && str_contains($status['body']['coverageNote'],'denominator'), 'coverage must not be fabricated without an observed dependency denominator');
    $invalid=$app->handle('GET','/v1/cdn/search',$headers,'',['q'=>'x']);
    check($invalid['status']===422, 'catalog search must enforce a minimum query length');
    $unknownProvider=$app->handle('GET','/v1/cdn/search',$headers,'',['q'=>'jquery','provider'=>'not-a-provider']);
    check($unknownProvider['status']===422, 'unknown catalog providers must be rejected');
    $wrongHost=$app->handle('GET','/v1/cdn/status',['Host'=>'raasaad.ir'],'');
    check($wrongHost['status']===421, 'public catalog API must be restricted to the CDN hostname');

    $now=gmdate('c');
    $insert=$pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,license_id,
          license_evidence_uri,attribution_text,redistribution_status,state,media_type,byte_size,
          sha256,sri_sha256,sri_sha384,sri_sha512,object_key,retrieved_at,verified_at,created_at,updated_at)
         VALUES (:id,:provider,:namespace,:package,:version,:path,:version,:source,'MIT',
          'https://opensource.org/license/mit/','Catalog test attribution','approved','available_verified',
          :mime,:bytes,:sha,:sri256,:sri384,:sri512,:sha,:now,:now,:now,:now)"
    );
    $fixtures=[
        ['id'=>'70000000-0000-4000-8000-000000000001','provider'=>'jsdelivr','namespace'=>'@raasaad-scope',
         'package'=>'package','version'=>'1.2.3','path'=>'dist/index.js',
         'source'=>'https://cdn.jsdelivr.net/npm/%40raasaad-scope/package@1.2.3/dist/index.js','mime'=>'application/javascript'],
        ['id'=>'70000000-0000-4000-8000-000000000002','provider'=>'npm','namespace'=>'@raasaad-scope',
         'package'=>'pkg','version'=>'2.0.0','path'=>'package.tgz',
         'source'=>'https://registry.npmjs.org/@raasaad-scope%2fpkg/-/pkg-2.0.0.tgz','mime'=>'application/gzip'],
    ];
    foreach($fixtures as $fixture) {
        $bytes='catalog-'.$fixture['provider'].'-'.$fixture['package'];
        $sha=hash('sha256',$bytes);
        $insert->execute([
            'id'=>$fixture['id'],'provider'=>$fixture['provider'],'namespace'=>$fixture['namespace'],
            'package'=>$fixture['package'],'version'=>$fixture['version'],'path'=>$fixture['path'],
            'source'=>$fixture['source'],'mime'=>$fixture['mime'],'bytes'=>strlen($bytes),'sha'=>$sha,
            'sri256'=>'sha256-'.base64_encode(hash('sha256',$bytes,true)),
            'sri384'=>'sha384-'.base64_encode(hash('sha384',$bytes,true)),
            'sri512'=>'sha512-'.base64_encode(hash('sha512',$bytes,true)),'now'=>$now,
        ]);
    }
    $jsdelivrSearch=$app->handle('GET','/v1/cdn/search',$headers,'',['q'=>'raasaad-scope','provider'=>'jsdelivr']);
    check($jsdelivrSearch['status']===200 && $jsdelivrSearch['body']['total']===1 &&
        $jsdelivrSearch['body']['data'][0]['url']==='https://cdn.raasaad.ir/jsdelivr/npm/%40raasaad-scope%2Fpackage@1.2.3/dist/index.js',
        'catalog search must construct the exact scoped jsDelivr local delivery URL');
    $npmSearch=$app->handle('GET','/v1/cdn/search',$headers,'',['q'=>'raasaad-scope','provider'=>'npm']);
    check($npmSearch['status']===200 && $npmSearch['body']['total']===1 &&
        $npmSearch['body']['data'][0]['url']==='https://cdn.raasaad.ir/npm/%40raasaad-scope%2Fpkg/-/2.0.0.tgz',
        'catalog search must construct the exact scoped npm registry tarball URL');
    $unsupported=$app->handle('GET','/v1/cdn/search',$headers,'',['q'=>'package','provider'=>'unpkg']);
    check($unsupported['status']===422,'providers without a local delivery route must not advertise unusable URLs');

    $pdo->prepare('DELETE FROM resilience_cdn_artifacts WHERE id IN (?,?)')->execute([
        '70000000-0000-4000-8000-000000000001','70000000-0000-4000-8000-000000000002',
    ]);
    foreach($providerStates as $providerId=>$enabled) {
        $pdo->prepare('UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id=:id')
            ->execute(['enabled'=>$enabled,'id'=>$providerId]);
    }
    check(is_file(dirname(__DIR__).'/public/guide/index.html'), 'Persian developer portal page must be part of the public web root');
}
