<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use Closure;
use PDO;
use PDOException;
use Throwable;

final class SiteClaimService
{
    private Closure $txtResolver;

    public function __construct(private PDO $db, ?callable $txtResolver = null)
    {
        $this->txtResolver = $txtResolver
            ? Closure::fromCallable($txtResolver)
            : static fn (string $name): array => function_exists('dns_get_record')
                ? (@dns_get_record($name, DNS_TXT) ?: [])
                : [];
    }

    public function create(string $tenantId, string $rawBody): array
    {
        $data = $this->jsonObject($rawBody);
        if (!$data || array_diff(array_keys($data), ['host'])) {
            return $this->response(422, ['error' => 'invalid_site_claim']);
        }
        $pending = $this->db->prepare("SELECT COUNT(*) FROM resilience_site_claims WHERE tenant_id = :tenant AND status = 'pending_verification' AND expires_at > :now");
        $pending->execute(['tenant'=>$tenantId, 'now'=>gmdate('c')]);
        if ((int) $pending->fetchColumn() >= 10) {
            return $this->response(429, ['error' => 'pending_claim_limit_reached']);
        }
        $host = strtolower(trim((string) ($data['host'] ?? '')));
        if (!App::validHost($host)) {
            return $this->response(422, ['error' => 'invalid_host']);
        }

        $claimQuery = $this->db->prepare('SELECT id, status, expires_at FROM resilience_site_claims WHERE host = :host');
        $claimQuery->execute(['host' => $host]);
        $existingClaim = $claimQuery->fetch();
        if ($existingClaim && $existingClaim['status'] === 'pending_verification' && strtotime($existingClaim['expires_at']) < time()) {
            $this->db->prepare("UPDATE resilience_site_claims SET status = 'expired' WHERE id = :id")->execute(['id' => $existingClaim['id']]);
            $existingClaim['status'] = 'expired';
        }
        if ($existingClaim && $existingClaim['status'] !== 'expired') {
            return $this->response(409, ['error' => 'domain_already_claimed']);
        }
        $source = $this->db->prepare('SELECT id FROM resilience_sources WHERE host = :host');
        $source->execute(['host' => $host]);
        if ($source->fetch()) {
            return $this->response(409, ['error' => 'domain_already_registered']);
        }

        $id = $existingClaim['id'] ?? self::uuid();
        $token = bin2hex(random_bytes(24));
        $dnsName = '_raasaad-resilience.' . $host;
        $dnsValue = 'raasaad-resilience-verification=' . $token;
        $created = gmdate('c');
        $expires = gmdate('c', time() + 86400);
        if ($existingClaim) {
            $refresh = $this->db->prepare("UPDATE resilience_site_claims SET tenant_id = :tenant, token_hash = :hash, status = 'pending_verification', created_at = :created, expires_at = :expires, verified_at = NULL, source_id = NULL WHERE id = :id");
            $refresh->execute(['tenant'=>$tenantId, 'hash'=>hash('sha256',$token), 'created'=>$created, 'expires'=>$expires, 'id'=>$id]);
        } else {
            $insert = $this->db->prepare('INSERT INTO resilience_site_claims (id, tenant_id, host, token_hash, status, created_at, expires_at) VALUES (:id,:tenant,:host,:hash,:status,:created,:expires)');
            try {
                $insert->execute([
                    'id'=>$id, 'tenant'=>$tenantId, 'host'=>$host,
                    'hash'=>hash('sha256', $token), 'status'=>'pending_verification',
                    'created'=>$created, 'expires'=>$expires,
                ]);
            } catch (PDOException $e) {
                if ((string) $e->getCode() === '23000' || str_contains(strtolower($e->getMessage()), 'unique')) {
                    return $this->response(409, ['error' => 'domain_already_claimed']);
                }
                throw $e;
            }
        }

        return $this->response(201, [
            'id'=>$id,
            'host'=>$host,
            'status'=>'pending_verification',
            'dnsRecordName'=>$dnsName,
            'dnsRecordType'=>'TXT',
            'dnsRecordValue'=>$dnsValue,
            'expiresAt'=>$expires,
        ]);
    }

    public function verify(string $tenantId, string $claimId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM resilience_site_claims WHERE id = :id AND tenant_id = :tenant');
        $stmt->execute(['id'=>$claimId, 'tenant'=>$tenantId]);
        $claim = $stmt->fetch();
        if (!$claim) {
            return $this->response(404, ['error' => 'not_found']);
        }
        if ($claim['status'] === 'verified') {
            return $this->response(200, [
                'id'=>$claimId, 'host'=>$claim['host'], 'status'=>'verified',
                'sourceId'=>$claim['source_id'], 'sourceStatus'=>'pending_review',
            ]);
        }
        if ($claim['status'] !== 'pending_verification') {
            return $this->response(410, ['error' => 'claim_not_active']);
        }
        if (strtotime($claim['expires_at']) < time()) {
            $expire = $this->db->prepare("UPDATE resilience_site_claims SET status = 'expired' WHERE id = :id AND tenant_id = :tenant");
            $expire->execute(['id'=>$claimId, 'tenant'=>$tenantId]);
            return $this->response(410, ['error' => 'claim_expired']);
        }

        $dnsName = '_raasaad-resilience.' . $claim['host'];
        $records = ($this->txtResolver)($dnsName);
        $prefix = 'raasaad-resilience-verification=';
        $verified = false;
        foreach ($records as $record) {
            $txt = is_array($record) ? (string) ($record['txt'] ?? '') : (string) $record;
            if (str_starts_with($txt, $prefix) &&
                hash_equals($claim['token_hash'], hash('sha256', substr($txt, strlen($prefix))))) {
                $verified = true;
                break;
            }
        }
        if (!$verified) {
            return $this->response(422, ['error' => 'verification_record_not_found']);
        }

        $sourceId = self::uuid();
        $verifiedAt = gmdate('c');
        $this->db->beginTransaction();
        try {
            $insert = $this->db->prepare('INSERT INTO resilience_sources (id, host, status, rights_basis, policy_version, robots_required, max_requests_per_minute, retention_days, created_at, tenant_id, site_claim_id) VALUES (:id,:host,:status,:rights,:policy,1,5,365,:created,:tenant,:claim)');
            $insert->execute([
                'id'=>$sourceId, 'host'=>$claim['host'], 'status'=>'pending_review',
                'rights'=>'explicit_authorization', 'policy'=>'site-owner-verification-v1',
                'created'=>$verifiedAt, 'tenant'=>$tenantId, 'claim'=>$claimId,
            ]);
            $update = $this->db->prepare("UPDATE resilience_site_claims SET status = 'verified', verified_at = :verified, source_id = :source WHERE id = :id AND tenant_id = :tenant");
            $update->execute(['verified'=>$verifiedAt, 'source'=>$sourceId, 'id'=>$claimId, 'tenant'=>$tenantId]);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($e instanceof PDOException &&
                ((string) $e->getCode() === '23000' || str_contains(strtolower($e->getMessage()), 'unique'))) {
                return $this->response(409, ['error' => 'domain_already_registered']);
            }
            throw $e;
        }

        return $this->response(200, [
            'id'=>$claimId, 'host'=>$claim['host'], 'status'=>'verified',
            'sourceId'=>$sourceId, 'sourceStatus'=>'pending_review',
        ]);
    }

    public function list(string $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT id, host, status, created_at AS "createdAt", expires_at AS "expiresAt", verified_at AS "verifiedAt", source_id AS "sourceId" FROM resilience_site_claims WHERE tenant_id = :tenant ORDER BY created_at DESC LIMIT 50');
        $stmt->execute(['tenant'=>$tenantId]);
        return $this->response(200, ['data'=>$stmt->fetchAll()]);
    }

    public function get(string $tenantId, string $claimId): array
    {
        $stmt = $this->db->prepare('SELECT id, host, status, created_at AS "createdAt", expires_at AS "expiresAt", verified_at AS "verifiedAt", source_id AS "sourceId" FROM resilience_site_claims WHERE id = :id AND tenant_id = :tenant');
        $stmt->execute(['id'=>$claimId, 'tenant'=>$tenantId]);
        $claim = $stmt->fetch();
        return $claim ? $this->response(200, $claim) : $this->response(404, ['error' => 'not_found']);
    }

    private function jsonObject(string $raw): ?array
    {
        try {
            $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            return is_array($data) && !array_is_list($data) ? $data : null;
        } catch (\JsonException) {
            return null;
        }
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
    }

    private function response(int $status, array $body): array
    {
        return ['status'=>$status, 'body'=>$body];
    }
}
