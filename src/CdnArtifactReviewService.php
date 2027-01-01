<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use Throwable;

final class CdnArtifactReviewService
{
    private const LICENSES = [
        '0BSD','Apache-2.0','BSD-2-Clause','BSD-3-Clause','CC0-1.0','CC-BY-4.0',
        'CC-BY-SA-4.0','ISC','MIT','MPL-2.0','OFL-1.1','Unlicense',
    ];
    private const EVIDENCE_HOSTS = [
        'opensource.org','spdx.org','github.com','raw.githubusercontent.com',
        'creativecommons.org','openfontlicense.org','choosealicense.com','www.gnu.org',
    ];

    public function __construct(private PDO $db) {}

    /** @return array{status:int,body:array<string,mixed>} */
    public function reviewQueue(array $headers): array
    {
        if (!$this->operatorAuthorized($headers)) {
            return $this->response(401,['error'=>'operator_unauthorized']);
        }
        $stmt = $this->db->query(
            "SELECT id,provider_id,namespace,package_name,version,path,source_uri,license_id,state,created_at
             FROM resilience_cdn_artifacts
             WHERE state = 'discovered' AND redistribution_status = 'pending'
             ORDER BY created_at ASC, id ASC LIMIT 100"
        );
        return $this->response(200,['data'=>$stmt->fetchAll()]);
    }

    /** @return array{status:int,body:array<string,mixed>} */
    public function decide(string $artifactId, string $rawBody, array $headers): array
    {
        if (!$this->operatorAuthorized($headers)) {
            return $this->response(401,['error'=>'operator_unauthorized']);
        }
        try {
            $data = json_decode($rawBody,true,16,JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->response(422,['error'=>'invalid_cdn_review_decision']);
        }
        if (!is_array($data) || array_is_list($data) ||
            array_diff(array_keys($data),['action','reason','licenseId','licenseEvidenceUri','attributionText'])) {
            return $this->response(422,['error'=>'invalid_cdn_review_decision']);
        }
        $action = $data['action'] ?? null;
        $reason = is_string($data['reason'] ?? null) ? trim($data['reason']) : '';
        if (!in_array($action,['approve','deny','revoke'],true) || strlen($reason) < 10 || strlen($reason) > 500) {
            return $this->response(422,['error'=>'invalid_cdn_review_decision']);
        }

        $license = null;
        $evidence = null;
        $attribution = null;
        if ($action === 'approve') {
            $license = is_string($data['licenseId'] ?? null) ? trim($data['licenseId']) : '';
            $evidence = is_string($data['licenseEvidenceUri'] ?? null) ? trim($data['licenseEvidenceUri']) : '';
            $attribution = is_string($data['attributionText'] ?? null) ? trim($data['attributionText']) : '';
            if (!in_array($license,self::LICENSES,true) || !$this->validEvidenceUri($evidence) ||
                strlen($attribution) < 5 || strlen($attribution) > 2000) {
                return $this->response(422,['error'=>'license_evidence_or_attribution_invalid']);
            }
        }

        $credential = $this->operatorCredential($headers);
        $operatorId = 'credential-' . substr(hash('sha256',$credential),0,16);
        $now = gmdate('c');
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                'SELECT id,provider_id,state,redistribution_status FROM resilience_cdn_artifacts WHERE id=:id'
            );
            $stmt->execute(['id'=>$artifactId]);
            $artifact = $stmt->fetch();
            if (!$artifact) {
                $this->db->rollBack();
                return $this->response(404,['error'=>'cdn_artifact_not_found']);
            }
            $from = (string) $artifact['state'];
            $rightsFrom = (string) $artifact['redistribution_status'];
            $allowed = match ($action) {
                'approve' => in_array($from,['discovered','denied_rights'],true) && in_array($rightsFrom,['pending','denied'],true),
                'deny' => in_array($from,['discovered','eligible_pending_ingestion'],true) && in_array($rightsFrom,['pending','approved'],true),
                'revoke' => $from !== 'withdrawn' && $rightsFrom !== 'revoked',
            };
            if (!$allowed) {
                $this->db->rollBack();
                return $this->response(409,['error'=>'cdn_artifact_state_conflict']);
            }
            $to = match ($action) {
                'approve' => 'eligible_pending_ingestion',
                'deny' => 'denied_rights',
                'revoke' => 'withdrawn',
            };
            $rightsTo = match ($action) {
                'approve' => 'approved',
                'deny' => 'denied',
                'revoke' => 'revoked',
            };
            $update = $this->db->prepare(
                'UPDATE resilience_cdn_artifacts
                 SET state=:state,redistribution_status=:rights,license_id=COALESCE(:license,license_id),
                     license_evidence_uri=COALESCE(:evidence,license_evidence_uri),attribution_text=COALESCE(:attribution,attribution_text),updated_at=:updated
                 WHERE id=:id AND state=:from AND redistribution_status=:rights_from'
            );
            $update->execute([
                'state'=>$to,'rights'=>$rightsTo,'license'=>$license,'evidence'=>$evidence,
                'attribution'=>$attribution,'updated'=>$now,'id'=>$artifactId,
                'from'=>$from,'rights_from'=>$rightsFrom,
            ]);
            if ($update->rowCount() !== 1) {
                $this->db->rollBack();
                return $this->response(409,['error'=>'cdn_artifact_state_conflict']);
            }
            $audit = $this->db->prepare(
                'INSERT INTO resilience_cdn_audit_events
                 (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
                 VALUES (:artifact,:provider,:action,:actor,:reason,:policy,:metadata,:created)'
            );
            $policy = $this->db->prepare('SELECT policy_revision FROM resilience_cdn_providers WHERE provider_id=:id');
            $policy->execute(['id'=>$artifact['provider_id']]);
            $policyRevision = (string) ($policy->fetchColumn() ?: 'unversioned');
            $audit->execute([
                'artifact'=>$artifactId,'provider'=>$artifact['provider_id'],'action'=>$action,
                'actor'=>$operatorId,'reason'=>$reason,'policy'=>$policyRevision,
                'metadata'=>json_encode([
                    'from'=>$from,'to'=>$to,'redistribution_from'=>$rightsFrom,
                    'redistribution_to'=>$rightsTo,'license_id'=>$license,
                    'license_evidence_uri'=>$evidence,'attribution_text'=>$attribution,
                ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
                'created'=>$now,
            ]);
            if ($action === 'approve' && in_array($artifact['provider_id'],['cdnjs','google-fonts'],true)) {
                $jobId = sprintf(
                    '%s-%s-%s-%s-%s',
                    bin2hex(random_bytes(4)),
                    bin2hex(random_bytes(2)),
                    '4' . substr(bin2hex(random_bytes(2)),1),
                    'a' . substr(bin2hex(random_bytes(2)),1),
                    bin2hex(random_bytes(6))
                );
                $idempotencyKey = $artifact['provider_id'] . ':' . $artifactId . ':' . substr(hash(
                    'sha256',
                    $policyRevision . "\\n" . $license . "\\n" . $evidence . "\\n" . $attribution . "\\n" . $now
                ),0,40);
                $enqueue = $this->db->prepare(
                    "INSERT INTO resilience_cdn_ingestion_jobs
                     (id,artifact_id,idempotency_key,status,attempts,available_at,created_at,updated_at)
                     VALUES (:id,:artifact,:key,'pending',0,:available,:created,:updated)
                     ON CONFLICT(idempotency_key) DO NOTHING"
                );
                $enqueue->execute([
                    'id'=>$jobId,'artifact'=>$artifactId,'key'=>$idempotencyKey,
                    'available'=>$now,'created'=>$now,'updated'=>$now,
                ]);
            }
            $this->db->commit();
            return $this->response(200,['id'=>$artifactId,'state'=>$to,'redistributionStatus'=>$rightsTo,'operatorId'=>$operatorId]);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            throw $e;
        }
    }

    private function operatorAuthorized(array $headers): bool
    {
        return $this->operatorCredential($headers) !== '';
    }

    private function operatorCredential(array $headers): string
    {
        $expected = getenv('RESILIENCE_OPERATOR_TOKEN') ?: '';
        $authorization = $headers['authorization'] ?? $headers['Authorization'] ?? '';
        if (strlen($expected) < 32 || !is_string($authorization) ||
            !preg_match('/^Bearer ([A-Za-z0-9._~+\/-]{32,512})$/D',$authorization,$match)) {
            return '';
        }
        return hash_equals(hash('sha256',$expected),hash('sha256',$match[1])) ? $match[1] : '';
    }

    private function validEvidenceUri(string $uri): bool
    {
        if ($uri === '' || strlen($uri) > 2048 || trim($uri) !== $uri) {
            return false;
        }
        $parts = parse_url($uri);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' ||
            isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) ||
            isset($parts['fragment']) || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        return App::validHost($host) && in_array($host,self::EVIDENCE_HOSTS,true) &&
            App::validRelativePath((string) ($parts['path'] ?? '/'));
    }

    private function response(int $status,array $body): array
    {
        return ['status'=>$status,'body'=>$body];
    }
}
