<?php

declare(strict_types=1);

use Raasaad\Resilience\NpmReplicationConnector;
use Raasaad\Resilience\NpmReplicationSyncService;
use Raasaad\Resilience\SafeHttpFetcher;

function npmReplicationTests(PDO $pdo): void
{
    $requests = [];
    $sinceThreeCalls = 0;
    $responses = static function (string $path) use (&$sinceThreeCalls): array {
        if (str_contains($path, 'since=0')) {
            return [
                'result'=>[
                    ['seq'=>1,'id'=>'lodash','changes'=>[['rev'=>'1-a']]],
                    ['seq'=>2,'id'=>'@types/node','changes'=>[['rev'=>'1-b']]],
                ],
                'last_seq'=>2,'pending'=>5,
            ];
        }
        if (str_contains($path, 'since=2')) {
            return [
                'results'=>[
                    ['seq'=>3,'id'=>'lodash','changes'=>[['rev'=>'2-a']],'deleted'=>true],
                ],
                'last_seq'=>3,'pending'=>4,
            ];
        }
        if (str_contains($path, 'since=3')) {
            $sinceThreeCalls++;
            if ($sinceThreeCalls === 1) {
                return ['results'=>[['seq'=>2,'id'=>'lodash','changes'=>[['rev'=>'1-old']]]],'last_seq'=>3,'pending'=>0];
            }
            return ['results'=>[],'last_seq'=>3,'pending'=>0];
        }
        return [];
    };
    $fetcher = new SafeHttpFetcher(
        static fn (string $host): array => ['1.1.1.1'],
        static function (string $host, string $path, string $ip, int $maxBytes) use (&$requests,$responses): array {
            $requests[] = [$host,$path,$ip,$maxBytes];
            return ['status'=>200,'headers'=>[],'body'=>json_encode($responses($path),JSON_THROW_ON_ERROR)];
        }
    );
    $connector = new NpmReplicationConnector($fetcher);
    $first = $connector->getChanges('0',2);
    check($first['last_seq'] === '2' && count($first['changes']) === 2, 'npm connector should parse bounded replication pages');
    check($first['changes'][1]['id'] === '@types/node', 'npm connector should accept valid scoped package names');
    check(str_contains($requests[0][1], '/registry/_changes?since=0&limit=2'), 'npm connector should use the current documented replication endpoint and cursor');
    check(!str_contains($requests[0][1], 'include_docs') && $requests[0][0] === 'replicate.npmjs.com', 'npm connector must not use deprecated include_docs or legacy replication hosts');

    $invalidRejected = false;
    try {
        $badFetcher = new SafeHttpFetcher(
            static fn (string $host): array => ['1.1.1.1'],
            static fn (): array => ['status'=>200,'headers'=>[],'body'=>json_encode([
                'results'=>[['seq'=>'1','id'=>'../evil','changes'=>[['rev'=>'1-a']]]],
                'last_seq'=>'1',
            ],JSON_THROW_ON_ERROR)]
        );
        (new NpmReplicationConnector($badFetcher))->getChanges('0',10);
    } catch (RuntimeException) {
        $invalidRejected = true;
    }
    check($invalidRejected, 'npm replication connector must reject path-like package identifiers');

    $pdo->exec("UPDATE resilience_cdn_providers SET enabled = 0 WHERE provider_id = 'npm'");
    $disabledRequests = count($requests);
    $service = new NpmReplicationSyncService($pdo,$connector);
    $disabled = $service->syncBatch(2);
    check($disabled['status'] === 'disabled' && count($requests) === $disabledRequests, 'disabled npm provider must not make upstream requests');

    $pdo->exec("UPDATE resilience_cdn_providers SET enabled = 1, policy_revision = 'npm-feed-test' WHERE provider_id = 'npm'");
    $batchOne = $service->syncBatch(2);
    check($batchOne['processed'] === 2 && $batchOne['queued'] === 2 && $batchOne['last_seq'] === '2', 'npm follower should queue package IDs and advance to the feed sequence');
    $cursor = json_decode((string) $pdo->query("SELECT cursor FROM resilience_cdn_provider_sync_state WHERE provider_id = 'npm'")->fetchColumn(),true,8,JSON_THROW_ON_ERROR);
    check(($cursor['since'] ?? null) === '2', 'npm follower must persist the sequence checkpoint as a string');

    $batchTwo = $service->syncBatch(2);
    check($batchTwo['processed'] === 1 && $batchTwo['deleted'] === 1 && $batchTwo['last_seq'] === '3', 'npm follower should record deletion events');
    $packageState = $pdo->query("SELECT status,is_deleted FROM resilience_npm_change_queue WHERE package_name = 'lodash'")->fetch(PDO::FETCH_ASSOC);
    check($packageState['status'] === 'withdrawn' && (int) $packageState['is_deleted'] === 1, 'npm package deletion must withdraw its discovery queue entry');

    $batchThree = $service->syncBatch(2);
    check($batchThree['processed'] === 1 && $batchThree['queued'] === 0, 'out-of-order older package events must not replace newer queue state');
    $stillWithdrawn = $pdo->query("SELECT status FROM resilience_npm_change_queue WHERE package_name = 'lodash'")->fetchColumn();
    check($stillWithdrawn === 'withdrawn', 'an older publish event must not undo a newer deletion');
    $batchFour = $service->syncBatch(2);
    check($batchFour['processed'] === 0 && $batchFour['pending'] === 0, 'npm follower should handle an empty caught-up feed page');
    $finalCursor = json_decode((string) $pdo->query("SELECT cursor FROM resilience_cdn_provider_sync_state WHERE provider_id = 'npm'")->fetchColumn(),true,8,JSON_THROW_ON_ERROR);
    check(($finalCursor['since'] ?? null) === '3', 'empty feed page must retain the latest sequence checkpoint');

    foreach ($requests as [$host,$path,$ip,$maxBytes]) {
        check($host === 'replicate.npmjs.com' && $ip === '1.1.1.1', 'npm replication must use the exact official host and pinned public address');
        check($maxBytes === 10485760, 'npm replication responses must have a hard ten MiB limit');
    }
    check(count($requests) === 5, 'npm follower should request only feed pages and never fetch metadata or tarballs in this stage');

    $pdo->exec("DELETE FROM resilience_npm_change_queue");
    $pdo->exec("DELETE FROM resilience_cdn_provider_sync_state WHERE provider_id = 'npm'");
    $pdo->exec("UPDATE resilience_cdn_providers SET enabled = 0, policy_revision = 'initial-review-required' WHERE provider_id = 'npm'");
}
