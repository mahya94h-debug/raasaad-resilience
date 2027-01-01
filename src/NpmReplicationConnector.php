<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use JsonException;
use RuntimeException;

final class NpmReplicationConnector
{
    private const REPLICATION_HOST = 'replicate.npmjs.com';
    private const MAX_RESPONSE_BYTES = 10485760;

    public function __construct(private SafeHttpFetcher $fetcher) {}

    /** @return array{last_seq:string,pending:?int,changes:list<array{id:string,seq:string,deleted:bool}>} */
    public function getChanges(string $since, int $limit = 1000): array
    {
        if (!$this->validSequence($since) || $limit < 1 || $limit > 10000) {
            throw new RuntimeException('Invalid npm replication cursor or batch limit.');
        }

        // npm's current replication contract does not support include_docs or streaming feeds.
        // Package documents are fetched separately from registry.npmjs.org when prioritized.
        $path = '/registry/_changes?' . http_build_query(
            ['since'=>$since,'limit'=>$limit],
            '',
            '&',
            PHP_QUERY_RFC3986
        );
        $response = $this->fetcher->fetch(self::REPLICATION_HOST, $path, self::MAX_RESPONSE_BYTES);
        if ($response['status'] !== 200) {
            throw new RuntimeException('npm replication feed returned a non-success status.');
        }

        try {
            $data = json_decode($response['body'], true, 48, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('npm replication feed returned invalid JSON.');
        }
        if (!is_array($data) || array_is_list($data) ||
            (!isset($data['results']) && !isset($data['result'])) ||
            (isset($data['results']) && isset($data['result'])) ||
            !is_array($data['results'] ?? $data['result']) || !array_is_list($data['results'] ?? $data['result']) ||
            !array_key_exists('last_seq', $data)) {
            throw new RuntimeException('npm replication feed response has an invalid shape.');
        }

        $lastSeq = $this->sequenceString($data['last_seq']);
        $pending = $data['pending'] ?? null;
        if ($pending !== null && (!is_int($pending) || $pending < 0)) {
            throw new RuntimeException('npm replication feed returned an invalid pending count.');
        }

        $changes = [];
        foreach (($data['results'] ?? $data['result']) as $entry) {
            if (!is_array($entry) || !isset($entry['id'], $entry['seq']) ||
                !is_string($entry['id']) || !$this->validPackageName($entry['id']) ||
                !isset($entry['changes']) || !is_array($entry['changes']) || !array_is_list($entry['changes']) ||
                $entry['changes'] === []) {
                throw new RuntimeException('npm replication feed contains an invalid package change.');
            }
            foreach ($entry['changes'] as $revision) {
                if (!is_array($revision) || !isset($revision['rev']) || !is_string($revision['rev']) ||
                    strlen($revision['rev']) > 200) {
                    throw new RuntimeException('npm replication feed contains an invalid revision marker.');
                }
            }
            if (isset($entry['deleted']) && !is_bool($entry['deleted'])) {
                throw new RuntimeException('npm replication feed contains an invalid deletion marker.');
            }
            $changes[] = [
                'id'=>$entry['id'],
                'seq'=>$this->sequenceString($entry['seq']),
                'deleted'=>($entry['deleted'] ?? false) === true,
            ];
        }

        return ['last_seq'=>$lastSeq,'pending'=>$pending,'changes'=>$changes];
    }

    private function sequenceString(mixed $value): string
    {
        if ((!is_string($value) && !is_int($value)) || (string) $value === '' ||
            strlen((string) $value) > 200 || preg_match('/[\\x00-\\x20\\x7F]/', (string) $value)) {
            throw new RuntimeException('npm replication sequence is invalid.');
        }
        return (string) $value;
    }

    private function validSequence(string $sequence): bool
    {
        return $sequence !== '' && strlen($sequence) <= 200 &&
            !preg_match('/[\\x00-\\x20\\x7F]/', $sequence);
    }

    private function validPackageName(string $name): bool
    {
        if (strlen($name) < 1 || strlen($name) > 214) {
            return false;
        }
        $segment = '[A-Za-z0-9][A-Za-z0-9._~-]*';
        if (preg_match('/^' . $segment . '$/D', $name)) {
            return true;
        }
        return (bool) preg_match('/^@[a-z0-9][a-z0-9._~-]*\\/' . $segment . '$/D', $name);
    }
}
