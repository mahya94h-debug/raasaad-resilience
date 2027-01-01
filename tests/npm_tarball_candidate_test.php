<?php

declare(strict_types=1);

use Raasaad\Resilience\NpmTarballCandidateService;

function npmTarballCandidateTests(PDO $pdo): void
{
    $package='@raasaad-test/widget';
    $metadata=[
        'name'=>$package,
        'dist-tags'=>['latest'=>'2.0.0'],
        'versions'=>[
            '1.0.0'=>['name'=>$package,'version'=>'1.0.0','dist'=>[
                'tarball'=>'https://registry.npmjs.org/@raasaad-test%2Fwidget/-/widget-1.0.0.tgz',
                'integrity'=>'sha512-'.base64_encode(str_repeat('a',64)),
            ]],
            '2.0.0'=>['name'=>$package,'version'=>'2.0.0','license'=>'MIT','dist'=>[
                'tarball'=>'https://registry.npmjs.org/@raasaad-test%2Fwidget/-/widget-2.0.0.tgz',
                'integrity'=>'sha512-'.base64_encode(str_repeat('b',64)),
            ]],
            '3.0.0'=>['name'=>$package,'version'=>'3.0.0','dist'=>[
                'tarball'=>'https://evil.example/widget.tgz',
                'integrity'=>'sha512-'.base64_encode(str_repeat('c',64)),
            ]],
            '4.0.0'=>['name'=>$package,'version'=>'4.0.0','dist'=>[
                'tarball'=>'https://registry.npmjs.org/widget-4.0.0.tgz',
                'integrity'=>'sha1-'.base64_encode(str_repeat('d',20)),
            ]],
        ],
    ];
    $json=json_encode($metadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
    $sha=hash('sha256',$json);
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=0 WHERE provider_id='npm'");
    $disabled=(new NpmTarballCandidateService($pdo))->syncBatch(10);
    check($disabled['status']==='disabled','npm candidate discovery must be disabled with its provider');

    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=1 WHERE provider_id='npm'");
    $pdo->prepare("INSERT INTO resilience_npm_change_queue
        (package_name,last_change_seq,is_deleted,status,last_seen_at,created_at,updated_at)
        VALUES (:name,'99',0,'metadata_fetched',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)")
        ->execute(['name'=>$package]);
    $pdo->prepare("INSERT INTO resilience_npm_package_metadata
        (package_name,last_change_seq,modified_at,latest_version,version_count,payload_sha256,metadata_json,fetched_at,created_at,updated_at)
        VALUES (:name,'99',NULL,'2.0.0',4,:sha,:json,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)")
        ->execute(['name'=>$package,'sha'=>$sha,'json'=>$json]);
    $service=new NpmTarballCandidateService($pdo);
    $result=$service->syncBatch(10);
    check($result['candidates']===2 && $result['skipped']===2,'only exact registry tarballs with strong SRI should become candidates');
    $rows=$pdo->query("SELECT namespace,package_name,version,state,redistribution_status,sri_sha512
        FROM resilience_cdn_artifacts WHERE provider_id='npm' AND namespace='@raasaad-test' AND package_name='widget'
        ORDER BY version")->fetchAll(PDO::FETCH_ASSOC);
    check(count($rows)===2 && $rows[0]['namespace']==='@raasaad-test' && $rows[0]['package_name']==='widget',
        'scoped npm package coordinates must remain lossless');
    check($rows[1]['state']==='discovered' && $rows[1]['redistribution_status']==='pending' && str_starts_with($rows[1]['sri_sha512'],'sha512-'),
        'candidate metadata must remain review-only and retain upstream integrity');
    $again=$service->syncBatch(10);
    check($again['candidates']===0 && $again['conflicts']===0 && $again['remaining']===0,'candidate discovery must be idempotent for an unchanged metadata snapshot');

    // An upstream mutation to an immutable version must never silently replace the candidate.
    $metadata['versions']['2.0.0']['dist']['integrity']='sha512-'.base64_encode(str_repeat('z',64));
    $changedJson=json_encode($metadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
    $pdo->prepare("UPDATE resilience_npm_package_metadata SET payload_sha256=:sha,metadata_json=:json WHERE package_name=:name")
        ->execute(['sha'=>hash('sha256',$changedJson),'json'=>$changedJson,'name'=>$package]);
    $conflict=$service->syncBatch(10);
    check($conflict['conflicts']===1,'changed upstream integrity for an immutable version must be detected and audited');
    $state=$pdo->query("SELECT state FROM resilience_cdn_artifacts WHERE provider_id='npm' AND namespace='@raasaad-test' AND package_name='widget' AND version='2.0.0'")->fetchColumn();
    check($state==='quarantined','a pending candidate with conflicting immutable metadata must be quarantined, not overwritten');

    $audit=(int)$pdo->query("SELECT COUNT(*) FROM resilience_cdn_audit_events WHERE provider_id='npm' AND action='tarball_candidate_discovered'")->fetchColumn();
    check($audit===2,'each newly discovered candidate must be audited');
    $conflictAudit=(int)$pdo->query("SELECT COUNT(*) FROM resilience_cdn_audit_events WHERE provider_id='npm' AND action='npm_version_metadata_conflict'")->fetchColumn();
    check($conflictAudit===1,'immutable metadata conflicts must create an audit event');
    $ids=$pdo->query("SELECT id FROM resilience_cdn_artifacts WHERE provider_id='npm' AND namespace='@raasaad-test'")->fetchAll(PDO::FETCH_COLUMN);
    $pdo->prepare("DELETE FROM resilience_cdn_audit_events WHERE artifact_id IN (?,?)")->execute($ids);
    $pdo->prepare("DELETE FROM resilience_cdn_artifacts WHERE id IN (?,?)")->execute($ids);
    $pdo->exec("DELETE FROM resilience_npm_package_metadata WHERE package_name='@raasaad-test/widget'");
    $pdo->exec("DELETE FROM resilience_npm_candidate_sync WHERE package_name='@raasaad-test/widget'");
    $pdo->exec("DELETE FROM resilience_npm_change_queue WHERE package_name='@raasaad-test/widget'");
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=0 WHERE provider_id='npm'");
}
