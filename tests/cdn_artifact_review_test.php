<?php

declare(strict_types=1);

use Raasaad\Resilience\App;

function cdnArtifactReviewTests(PDO $pdo, App $app): void
{
    putenv('RESILIENCE_OPERATOR_TOKEN=operator-test-token-for-cdn-review-0001');
    $operator = ['Authorization'=>'Bearer operator-test-token-for-cdn-review-0001'];
    $unauthorized = $app->handle('GET','/v1/operator/cdn/review-queue',[],'');
    check($unauthorized['status'] === 401, 'CDN rights review queue requires operator credentials');
    $queue = $app->handle('GET','/v1/operator/cdn/review-queue',$operator,'');
    check($queue['status'] === 200 && count($queue['body']['data']) === 3, 'operator can inspect discovered CDN artifacts');

    $artifact = $queue['body']['data'][0];
    $badLicense = $app->handle('POST','/v1/operator/cdn/artifacts/'.$artifact['id'].'/decision',$operator,json_encode([
        'action'=>'approve','reason'=>'Reviewed license evidence for this package.',
        'licenseId'=>'CUSTOM-ALL-RIGHTS','licenseEvidenceUri'=>'https://opensource.org/license/mit/',
        'attributionText'=>'Original maintainers and contributors.',
    ],JSON_THROW_ON_ERROR));
    check($badLicense['status'] === 422, 'unknown or restrictive licenses must not be approved');

    $badEvidence = $app->handle('POST','/v1/operator/cdn/artifacts/'.$artifact['id'].'/decision',$operator,json_encode([
        'action'=>'approve','reason'=>'Reviewed license evidence for this package.',
        'licenseId'=>'MIT','licenseEvidenceUri'=>'https://evil.example/license',
        'attributionText'=>'Original maintainers and contributors.',
    ],JSON_THROW_ON_ERROR));
    check($badEvidence['status'] === 422, 'license evidence must come from an allowlisted HTTPS host');

    $approved = $app->handle('POST','/v1/operator/cdn/artifacts/'.$artifact['id'].'/decision',$operator,json_encode([
        'action'=>'approve','reason'=>'MIT license evidence reviewed and redistribution permitted.',
        'licenseId'=>'MIT','licenseEvidenceUri'=>'https://opensource.org/license/mit/',
        'attributionText'=>'Copyright and attribution remain with the original project contributors.',
    ],JSON_THROW_ON_ERROR));
    check($approved['status'] === 200 && $approved['body']['state'] === 'eligible_pending_ingestion', 'approved rights should only make an artifact eligible for a later ingestion step');
    $stored = $pdo->prepare('SELECT redistribution_status,state,license_id,license_evidence_uri FROM resilience_cdn_artifacts WHERE id=:id');
    $stored->execute(['id'=>$artifact['id']]);
    $row = $stored->fetch(PDO::FETCH_ASSOC);
    check($row['redistribution_status'] === 'approved' && $row['state'] === 'eligible_pending_ingestion' && $row['license_id'] === 'MIT', 'operator decision and evidence must be persisted');
    $audit = $pdo->prepare("SELECT COUNT(*) FROM resilience_cdn_audit_events WHERE artifact_id=:id AND action='approve'");
    $audit->execute(['id'=>$artifact['id']]);
    check((int) $audit->fetchColumn() === 1, 'rights decision must create an audit event');
    $ingestionJob = $pdo->prepare("SELECT COUNT(*) FROM resilience_cdn_ingestion_jobs WHERE artifact_id=:id AND status='pending'");
    $ingestionJob->execute(['id'=>$artifact['id']]);
    check((int) $ingestionJob->fetchColumn() === 1, 'approving a cdnjs artifact must atomically enqueue one bounded ingestion job');

    $second = $queue['body']['data'][1];
    $denied = $app->handle('POST','/v1/operator/cdn/artifacts/'.$second['id'].'/decision',$operator,json_encode([
        'action'=>'deny','reason'=>'No redistribution rights evidence was found for this artifact.',
    ],JSON_THROW_ON_ERROR));
    check($denied['status'] === 200 && $denied['body']['state'] === 'denied_rights', 'operator may deny redistribution without evidence');
    $revoked = $app->handle('POST','/v1/operator/cdn/artifacts/'.$artifact['id'].'/decision',$operator,json_encode([
        'action'=>'revoke','reason'=>'Rights review was withdrawn after an upstream license concern.',
    ],JSON_THROW_ON_ERROR));
    check($revoked['status'] === 200 && $revoked['body']['redistributionStatus'] === 'revoked', 'operator may revoke previously approved rights');
    $repeat = $app->handle('POST','/v1/operator/cdn/artifacts/'.$artifact['id'].'/decision',$operator,json_encode([
        'action'=>'approve','reason'=>'Attempt to reapprove a withdrawn artifact.',
        'licenseId'=>'MIT','licenseEvidenceUri'=>'https://opensource.org/license/mit/',
        'attributionText'=>'Original maintainers and contributors.',
    ],JSON_THROW_ON_ERROR));
    check($repeat['status'] === 409, 'withdrawn artifacts must not be silently reapproved');
}
