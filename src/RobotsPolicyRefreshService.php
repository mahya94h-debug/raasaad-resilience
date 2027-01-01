<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use Throwable;

final class RobotsPolicyRefreshService
{
    private const MAX_DOCUMENT_BYTES = 12000;
    private const FRESHNESS_SECONDS = 86400;

    /** @var callable(string,string,int):array */
    private $fetch;

    public function __construct(private PDO $db, callable $fetch)
    {
        $this->fetch = $fetch;
    }

    /** @return array{processed:int,available:int,unavailable:int,errors:int} */
    public function refresh(int $limit = 25): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('Robots refresh limit must be between 1 and 100.');
        }
        $token = getenv('RESILIENCE_OPERATOR_TOKEN') ?: '';
        if (strlen($token) < 32) {
            throw new \RuntimeException('A dedicated operator token is required for robots policy refresh.');
        }
        $staleBefore = gmdate('Y-m-d\TH:i:s\Z', time() - self::FRESHNESS_SECONDS);
        $query = $this->db->prepare(
            "SELECT id, host FROM resilience_sources
             WHERE status = 'active' AND robots_required = 1
               AND (robots_checked_at IS NULL OR robots_checked_at <= :stale)
             ORDER BY robots_checked_at ASC, created_at ASC
             LIMIT :limit"
        );
        $query->bindValue(':stale', $staleBefore);
        $query->bindValue(':limit', $limit, PDO::PARAM_INT);
        $query->execute();

        $stats = ['processed'=>0,'available'=>0,'unavailable'=>0,'errors'=>0];
        $ingestion = new RobotsPolicyIngestionService($this->db);
        $operatorHeaders = ['Authorization'=>'Bearer ' . $token];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $source) {
            $stats['processed']++;
            $fetchStatus = 'unavailable';
            $robotsTxt = null;
            try {
                $response = ($this->fetch)((string)$source['host'], '/robots.txt', self::MAX_DOCUMENT_BYTES);
                $status = (int)($response['status'] ?? 0);
                if (($status >= 200 && $status < 300) || in_array($status, [404, 410], true)) {
                    $fetchStatus = 'available';
                    $robotsTxt = in_array($status, [404, 410], true) ? '' : (string)($response['body'] ?? '');
                    if (strlen($robotsTxt) > self::MAX_DOCUMENT_BYTES) {
                        $fetchStatus = 'unavailable';
                        $robotsTxt = null;
                    }
                }
            } catch (Throwable) {
                $fetchStatus = 'unavailable';
                $robotsTxt = null;
            }

            $payload = ['fetchStatus'=>$fetchStatus];
            if ($fetchStatus === 'available') {
                $payload['robotsTxt'] = $robotsTxt;
            }
            $result = $ingestion->ingest(
                (string)$source['id'],
                json_encode($payload, JSON_THROW_ON_ERROR),
                $operatorHeaders
            );
            if ($result['status'] !== 200) {
                $stats['errors']++;
                continue;
            }
            $stats[$fetchStatus]++;
        }
        return $stats;
    }
}
