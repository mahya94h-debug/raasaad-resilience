<?php

declare(strict_types=1);

use Raasaad\Resilience\App;

function libraryCatalogTests(PDO $pdo, App $app, array $auth): void
{
    putenv('RESILIENCE_LIBRARY_PROVIDERS=openlibrary,crossref');
    putenv('RESILIENCE_OPERATOR_TOKEN=abcdef0123456789abcdef0123456789');
    $operator = ['Authorization'=>'Bearer abcdef0123456789abcdef0123456789'];

    $record = [
        'provider'=>'OpenLibrary',
        'externalId'=>'OL12345W',
        'title'=>'A Test Book',
        'subtitle'=>'A verified metadata fixture',
        'description'=>'Metadata-only ingestion; no book file is accepted.',
        'creators'=>['Author One','Author Two'],
        'subjects'=>['history','science','history'],
        'language'=>'en',
        'publicationYear'=>2020,
        'isbn10'=>'0306406152',
        'isbn13'=>'9780306406157',
        'doi'=>'10.1000/xyz123',
        'rightsBasis'=>'open_license',
        'licenseId'=>'CC-BY-4.0',
        'rightsEvidence'=>'Provider metadata identifies an open license.',
        'sourceUrl'=>'https://openlibrary.org/books/OL12345W',
        'rightsUrl'=>'https://creativecommons.org/licenses/by/4.0/',
    ];

    $unauthorized = $app->handle('POST','/v1/library/catalog-items',[],json_encode($record,JSON_THROW_ON_ERROR));
    check($unauthorized['status'] === 401, 'library metadata ingestion requires service authentication');

    $unknownProvider = $record;
    $unknownProvider['provider'] = 'unapproved-provider';
    $rejectedProvider = $app->handle('POST','/v1/library/catalog-items',$auth,json_encode($unknownProvider,JSON_THROW_ON_ERROR));
    check($rejectedProvider['status'] === 422, 'unconfigured catalog providers must be rejected');

    $badLicense = $record;
    $badLicense['licenseId'] = 'ALL-RIGHTS-RESERVED';
    $rejectedLicense = $app->handle('POST','/v1/library/catalog-items',$auth,json_encode($badLicense,JSON_THROW_ON_ERROR));
    check($rejectedLicense['status'] === 422, 'unknown and restrictive licenses must not enter the open catalog');

    $badIsbn = $record;
    $badIsbn['isbn13'] = '9780306406158';
    $rejectedIsbn = $app->handle('POST','/v1/library/catalog-items',$auth,json_encode($badIsbn,JSON_THROW_ON_ERROR));
    check($rejectedIsbn['status'] === 422, 'ISBN checksum must be validated');

    $missingRightsUrl = $record;
    $missingRightsUrl['rightsUrl'] = null;
    $rejectedRightsUrl = $app->handle('POST','/v1/library/catalog-items',$auth,json_encode($missingRightsUrl,JSON_THROW_ON_ERROR));
    check($rejectedRightsUrl['status'] === 422, 'open-license records require item-level rights evidence URL');

    $badUrl = $record;
    $badUrl['sourceUrl'] = 'http://openlibrary.org/books/OL12345W';
    $rejectedUrl = $app->handle('POST','/v1/library/catalog-items',$auth,json_encode($badUrl,JSON_THROW_ON_ERROR));
    check($rejectedUrl['status'] === 422, 'catalog provenance URLs must use HTTPS');

    $created = $app->handle('POST','/v1/library/catalog-items',$auth,json_encode($record,JSON_THROW_ON_ERROR));
    check($created['status'] === 201 && $created['body']['status'] === 'pending_review', 'valid catalog metadata must enter pending review');
    $itemId = $created['body']['id'];
    check(strlen($created['body']['metadataSha256']) === 64, 'normalized metadata must have a SHA-256 digest');

    $replay = $app->handle('POST','/v1/library/catalog-items',$auth,json_encode($record,JSON_THROW_ON_ERROR));
    check($replay['status'] === 200 && $replay['body']['unchanged'] === true && $replay['body']['id'] === $itemId, 'identical provider records must be idempotent');

    $queueUnauthorized = $app->handle('GET','/v1/operator/library/review-queue',$auth,'');
    check($queueUnauthorized['status'] === 401, 'library review queue requires the separate operator credential');

    $queue = $app->handle('GET','/v1/operator/library/review-queue',$operator,'');
    check($queue['status'] === 200 && count($queue['body']['data']) === 1, 'operator can inspect pending library metadata');
    check($queue['body']['data'][0]['creators'] === ['Author One','Author Two'], 'creator metadata must be normalized and deduplicated');
    check($queue['body']['data'][0]['subjects'] === ['history','science'], 'subject metadata must be normalized and deduplicated');

    $decision = $app->handle('POST','/v1/operator/library/catalog-items/'.$itemId.'/decision',$operator,json_encode([
        'action'=>'approve','reason'=>'Rights evidence and source provenance reviewed.',
    ],JSON_THROW_ON_ERROR));
    check($decision['status'] === 200 && $decision['body']['status'] === 'approved', 'operator can approve a reviewed library record');

    $changed = $record;
    $changed['title'] = 'A Test Book — Revised Metadata';
    $updated = $app->handle('POST','/v1/library/catalog-items',$auth,json_encode($changed,JSON_THROW_ON_ERROR));
    check($updated['status'] === 202 && $updated['body']['status'] === 'pending_review', 'changed metadata must revoke approval and require review again');
    $events = $pdo->prepare('SELECT action, from_status, to_status FROM resilience_library_review_events WHERE item_id = :id ORDER BY id');
    $events->execute(['id'=>$itemId]);
    $audit = $events->fetchAll(PDO::FETCH_ASSOC);
    check(count($audit) === 2 && $audit[0]['action'] === 'approve' && $audit[1]['action'] === 'metadata_changed', 'review decisions and approval resets must be audited');

    $invalidShape = $record;
    $invalidShape['fileBytes'] = 'binary-content-must-not-be-accepted';
    $invalid = $app->handle('POST','/v1/library/catalog-items',$auth,json_encode($invalidShape,JSON_THROW_ON_ERROR));
    check($invalid['status'] === 422, 'metadata intake must reject file bytes and unknown fields');
}
