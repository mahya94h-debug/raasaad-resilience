<?php

declare(strict_types=1);

use Raasaad\Resilience\App;

function googleFontsApprovalQueueTests(PDO $pdo,App $app): void
{
    $enabled=(int)$pdo->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='google-fonts'")->fetchColumn();
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled=0 WHERE provider_id='google-fonts'");
    putenv('RESILIENCE_OPERATOR_TOKEN=operator-test-token-for-cdn-review-0001');
    $id='62000000-0000-4000-8000-000000000001';
    $now=gmdate('c');
    $insert=$pdo->prepare(
        "INSERT INTO resilience_cdn_artifacts
         (id,provider_id,namespace,package_name,version,path,immutable_ref,source_uri,
          redistribution_status,state,created_at,updated_at)
         VALUES (:id,'google-fonts','', 'Roboto','v30','Roboto-Regular.woff2','v30/Roboto-Regular.woff2',
          'https://fonts.gstatic.com/s/roboto/v30/Roboto-Regular.woff2','pending','discovered',:created,:updated)"
    );
    $insert->execute(['id'=>$id,'created'=>$now,'updated'=>$now]);
    $operator=['Authorization'=>'Bearer operator-test-token-for-cdn-review-0001'];
    $approved=$app->handle('POST','/v1/operator/cdn/artifacts/'.$id.'/decision',$operator,json_encode([
        'action'=>'approve',
        'reason'=>'Reviewed the family OFL license and preserved the required font attribution.',
        'licenseId'=>'OFL-1.1',
        'licenseEvidenceUri'=>'https://github.com/google/fonts/blob/main/ofl/roboto/OFL.txt',
        'attributionText'=>'Roboto font family; retain the upstream OFL copyright and Reserved Font Name notices.',
    ],JSON_THROW_ON_ERROR));
    if($approved['status']!==200 || $approved['body']['state']!=='eligible_pending_ingestion') {
        throw new RuntimeException('Google Fonts artifact approval must use the existing operator rights review gate.');
    }
    $job=$pdo->prepare("SELECT status,idempotency_key FROM resilience_cdn_ingestion_jobs WHERE artifact_id=:id");
    $job->execute(['id'=>$id]);
    $row=$job->fetch(PDO::FETCH_ASSOC);
    if(!$row || $row['status']!=='pending' || !str_starts_with($row['idempotency_key'],'google-fonts:')) {
        throw new RuntimeException('approving a Google Fonts asset must enqueue the generic ingestion worker with provider-scoped idempotency.');
    }
    $state=$pdo->prepare("SELECT redistribution_status,state FROM resilience_cdn_artifacts WHERE id=:id");
    $state->execute(['id'=>$id]);
    $artifact=$state->fetch(PDO::FETCH_ASSOC);
    if($artifact['redistribution_status']!=='approved' || $artifact['state']!=='eligible_pending_ingestion') {
        throw new RuntimeException('Google Fonts rights approval must be explicit and auditable.');
    }
    $pdo->prepare('DELETE FROM resilience_cdn_ingestion_jobs WHERE artifact_id=:id')->execute(['id'=>$id]);
    $pdo->prepare('DELETE FROM resilience_cdn_audit_events WHERE artifact_id=:id')->execute(['id'=>$id]);
    $pdo->prepare('DELETE FROM resilience_cdn_artifacts WHERE id=:id')->execute(['id'=>$id]);
    $pdo->prepare("UPDATE resilience_cdn_providers SET enabled=:enabled WHERE provider_id='google-fonts'")->execute(['enabled'=>$enabled]);
}
