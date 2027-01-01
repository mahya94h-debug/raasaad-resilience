<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use PDOException;
use Throwable;

final class LibraryCatalogService
{
    private const LICENSES = [
        'CC0-1.0',
        'CC-BY-4.0',
        'CC-BY-SA-4.0',
        'PDDL-1.0',
        'ODC-BY-1.0',
        'ODbL-1.0',
    ];

    public function __construct(private PDO $db) {}

    /** @return array{status:int,body:array<string,mixed>} */
    public function ingest(string $rawBody): array
    {
        $data = $this->jsonObject($rawBody);
        $allowed = [
            'provider','externalId','title','subtitle','description','creators','subjects',
            'language','publicationYear','isbn10','isbn13','doi','rightsBasis',
            'licenseId','rightsEvidence','sourceUrl','rightsUrl',
        ];
        if (!$data || array_diff(array_keys($data), $allowed)) {
            return $this->response(422, ['error'=>'invalid_catalog_item']);
        }

        $provider = strtolower(trim((string) ($data['provider'] ?? '')));
        $externalId = trim((string) ($data['externalId'] ?? ''));
        $title = trim((string) ($data['title'] ?? ''));
        $rightsBasis = (string) ($data['rightsBasis'] ?? '');
        $licenseId = isset($data['licenseId']) ? trim((string) $data['licenseId']) : null;
        $rightsEvidence = trim((string) ($data['rightsEvidence'] ?? ''));
        $sourceUrl = trim((string) ($data['sourceUrl'] ?? ''));
        $rightsUrl = isset($data['rightsUrl']) ? trim((string) $data['rightsUrl']) : null;

        if (!$this->providerAllowed($provider) ||
            $externalId === '' || strlen($externalId) > 200 ||
            $title === '' || strlen($title) > 500 ||
            !in_array($rightsBasis, ['public_domain','open_license','explicit_authorization'], true) ||
            strlen($rightsEvidence) < 10 || strlen($rightsEvidence) > 2000 ||
            !$this->validHttpsUrl($sourceUrl) ||
            ($rightsUrl !== null && !$this->validHttpsUrl($rightsUrl))) {
            return $this->response(422, ['error'=>'invalid_catalog_item']);
        }

        if ($rightsBasis === 'open_license' && !in_array($licenseId, self::LICENSES, true)) {
            return $this->response(422, ['error'=>'unsupported_or_missing_license']);
        }
        if ($rightsBasis !== 'open_license' && $licenseId !== null && $licenseId !== '') {
            return $this->response(422, ['error'=>'license_not_applicable']);
        }
        if (in_array($rightsBasis, ['open_license','explicit_authorization'], true) && $rightsUrl === null) {
            return $this->response(422, ['error'=>'rights_evidence_url_required']);
        }

        $subtitle = $this->optionalText($data, 'subtitle', 500);
        $description = $this->optionalText($data, 'description', 10000);
        if ($subtitle === false || $description === false) {
            return $this->response(422, ['error'=>'invalid_text_metadata']);
        }
        $creators = $this->stringList($data['creators'] ?? [], 50, 200);
        $subjects = $this->stringList($data['subjects'] ?? [], 100, 200);
        if ($creators === null || $subjects === null) {
            return $this->response(422, ['error'=>'invalid_metadata_lists']);
        }

        $language = isset($data['language']) ? strtolower(trim((string) $data['language'])) : null;
        if ($language !== null && ($language === '' || strlen($language) > 35 ||
            !preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/D', $language))) {
            return $this->response(422, ['error'=>'invalid_language']);
        }

        $year = $data['publicationYear'] ?? null;
        if ($year !== null && (!is_int($year) || $year < 1000 || $year > ((int) gmdate('Y') + 1))) {
            return $this->response(422, ['error'=>'invalid_publication_year']);
        }
        $isbn10 = isset($data['isbn10']) ? preg_replace('/[- ]/', '', (string) $data['isbn10']) : null;
        $isbn13 = isset($data['isbn13']) ? preg_replace('/[- ]/', '', (string) $data['isbn13']) : null;
        $doi = isset($data['doi']) ? trim((string) $data['doi']) : null;
        if (($isbn10 !== null && !$this->validIsbn10($isbn10)) ||
            ($isbn13 !== null && !$this->validIsbn13($isbn13)) ||
            ($doi !== null && (strlen($doi) > 255 || !preg_match('~^10\.\d{4,9}/[^\s]+$~iD', $doi)))) {
            return $this->response(422, ['error'=>'invalid_identifier']);
        }
        if ($isbn10 === '' || $isbn13 === '' || $doi === '') {
            return $this->response(422, ['error'=>'invalid_identifier']);
        }

        $normalized = [
            'provider'=>$provider,
            'externalId'=>$externalId,
            'title'=>$title,
            'subtitle'=>$subtitle,
            'description'=>$description,
            'creators'=>$creators,
            'subjects'=>$subjects,
            'language'=>$language,
            'publicationYear'=>$year,
            'isbn10'=>$isbn10,
            'isbn13'=>$isbn13,
            'doi'=>$doi,
            'rightsBasis'=>$rightsBasis,
            'licenseId'=>$licenseId,
            'rightsEvidence'=>$rightsEvidence,
            'sourceUrl'=>$sourceUrl,
            'rightsUrl'=>$rightsUrl,
        ];
        $canonical = json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $digest = hash('sha256', $canonical);
        $now = gmdate('c');

        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare('SELECT id, metadata_sha256, status FROM resilience_library_items WHERE provider = :provider AND external_id = :external');
            $find->execute(['provider'=>$provider,'external'=>$externalId]);
            $existing = $find->fetch();
            if ($existing && hash_equals($existing['metadata_sha256'], $digest)) {
                $this->db->commit();
                return $this->response(200, [
                    'id'=>$existing['id'],'status'=>$existing['status'],
                    'metadataSha256'=>$digest,'unchanged'=>true,
                ]);
            }

            if ($existing) {
                $update = $this->db->prepare(
                    'UPDATE resilience_library_items SET title=:title, subtitle=:subtitle, description=:description,
                     creators_json=:creators, subjects_json=:subjects, language=:language, publication_year=:year,
                     isbn10=:isbn10, isbn13=:isbn13, doi=:doi, rights_basis=:rights, license_id=:license,
                     rights_evidence=:evidence, source_url=:source, rights_url=:rightsUrl, metadata_sha256=:digest,
                     status=:status, updated_at=:updated, reviewed_at=NULL WHERE id=:id'
                );
                $update->execute([
                    'title'=>$title,'subtitle'=>$subtitle,'description'=>$description,
                    'creators'=>json_encode($creators, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'subjects'=>json_encode($subjects, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'language'=>$language,'year'=>$year,'isbn10'=>$isbn10,'isbn13'=>$isbn13,'doi'=>$doi,
                    'rights'=>$rightsBasis,'license'=>$licenseId,'evidence'=>$rightsEvidence,
                    'source'=>$sourceUrl,'rightsUrl'=>$rightsUrl,'digest'=>$digest,
                    'status'=>'pending_review','updated'=>$now,'id'=>$existing['id'],
                ]);
                if ($existing['status'] !== 'pending_review') {
                    $audit = $this->db->prepare(
                        'INSERT INTO resilience_library_review_events
                         (item_id, from_status, to_status, action, reason, operator_id, created_at)
                         VALUES (:item,:from,:to,:action,:reason,:operator,:created)'
                    );
                    $audit->execute([
                        'item'=>$existing['id'],'from'=>$existing['status'],'to'=>'pending_review',
                        'action'=>'metadata_changed','reason'=>'Provider metadata changed; rights review is required again.',
                        'operator'=>'system-connector','created'=>$now,
                    ]);
                }
                if ($existing['status'] !== 'pending_review') {
                    // Invalidate prior indexed content when a previous decision is reopened.
                    $this->queueIndexPurge((string) $existing['id'], $now);
                }
                $id = $existing['id'];
                $status = 'pending_review';
                $created = false;
            } else {
                $id = self::uuid();
                $insert = $this->db->prepare(
                    'INSERT INTO resilience_library_items
                     (id,provider,external_id,title,subtitle,description,creators_json,subjects_json,language,
                      publication_year,isbn10,isbn13,doi,rights_basis,license_id,rights_evidence,source_url,
                      rights_url,metadata_sha256,status,created_at,updated_at)
                     VALUES (:id,:provider,:external,:title,:subtitle,:description,:creators,:subjects,:language,
                      :year,:isbn10,:isbn13,:doi,:rights,:license,:evidence,:source,:rightsUrl,:digest,
                      :status,:created,:updated)'
                );
                $insert->execute([
                    'id'=>$id,'provider'=>$provider,'external'=>$externalId,'title'=>$title,
                    'subtitle'=>$subtitle,'description'=>$description,
                    'creators'=>json_encode($creators, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'subjects'=>json_encode($subjects, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'language'=>$language,'year'=>$year,'isbn10'=>$isbn10,'isbn13'=>$isbn13,'doi'=>$doi,
                    'rights'=>$rightsBasis,'license'=>$licenseId,'evidence'=>$rightsEvidence,
                    'source'=>$sourceUrl,'rightsUrl'=>$rightsUrl,'digest'=>$digest,
                    'status'=>'pending_review','created'=>$now,'updated'=>$now,
                ]);
                $status = 'pending_review';
                $created = true;
            }
            $this->db->commit();
            return $this->response($created ? 201 : 202, [
                'id'=>$id,'status'=>$status,'metadataSha256'=>$digest,'unchanged'=>false,
            ]);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            if ($e instanceof PDOException && ((string) $e->getCode() === '23000' ||
                str_contains(strtolower($e->getMessage()), 'unique constraint'))) {
                $lookup = $this->db->prepare('SELECT id, metadata_sha256, status FROM resilience_library_items WHERE provider = :provider AND external_id = :external');
                $lookup->execute(['provider'=>$provider,'external'=>$externalId]);
                $raced = $lookup->fetch();
                if ($raced && hash_equals($raced['metadata_sha256'], $digest)) {
                    return $this->response(200, [
                        'id'=>$raced['id'],'status'=>$raced['status'],
                        'metadataSha256'=>$digest,'unchanged'=>true,
                    ]);
                }
                return $this->response(409, ['error'=>'catalog_item_conflict']);
            }
            throw $e;
        }
    }

    /** @return array{status:int,body:array<string,mixed>} */
    public function reviewQueue(array $headers): array
    {
        if (!$this->operatorAuthorized($headers)) {
            return $this->response(401, ['error'=>'operator_unauthorized']);
        }
        $stmt = $this->db->query(
            "SELECT id, provider, external_id AS externalId, title, subtitle, description,
                    creators_json AS creatorsJson, subjects_json AS subjectsJson, language,
                    publication_year AS publicationYear, isbn10, isbn13, doi, rights_basis AS rightsBasis,
                    license_id AS licenseId, rights_evidence AS rightsEvidence, source_url AS sourceUrl,
                    rights_url AS rightsUrl, metadata_sha256 AS metadataSha256, created_at AS createdAt
             FROM resilience_library_items WHERE status = 'pending_review'
             ORDER BY created_at ASC LIMIT 100"
        );
        $items = $stmt->fetchAll();
        foreach ($items as &$item) {
            $item['creators'] = json_decode($item['creatorsJson'], true) ?: [];
            $item['subjects'] = json_decode($item['subjectsJson'], true) ?: [];
            unset($item['creatorsJson'], $item['subjectsJson']);
        }
        unset($item);
        return $this->response(200, ['data'=>$items]);
    }

    /** @return array{status:int,body:array<string,mixed>} */
    public function decide(string $itemId, string $rawBody, array $headers): array
    {
        if (!$this->operatorAuthorized($headers)) {
            return $this->response(401, ['error'=>'operator_unauthorized']);
        }
        $authorization = $headers['authorization'] ?? $headers['Authorization'] ?? '';
        preg_match('/^Bearer (.+)$/D', $authorization, $credential);
        $operatorId = 'credential-' . substr(hash('sha256', $credential[1]), 0, 16);
        $data = $this->jsonObject($rawBody);
        if (!$data || array_diff(array_keys($data), ['action','reason']) ||
            !in_array($data['action'] ?? null, ['approve','reject'], true) ||
            !is_string($data['reason'] ?? null) ||
            strlen(trim($data['reason'])) < 10 || strlen(trim($data['reason'])) > 500) {
            return $this->response(422, ['error'=>'invalid_library_review_decision']);
        }
        $action = $data['action'];
        $reason = trim($data['reason']);
        $to = $action === 'approve' ? 'approved' : 'rejected';
        $now = gmdate('c');

        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare('SELECT status FROM resilience_library_items WHERE id = :id');
            $find->execute(['id'=>$itemId]);
            $item = $find->fetch();
            if (!$item) {
                $this->db->rollBack();
                return $this->response(404, ['error'=>'library_item_not_found']);
            }
            if ($item['status'] !== 'pending_review') {
                $this->db->rollBack();
                return $this->response(409, ['error'=>'invalid_library_item_state','currentStatus'=>$item['status']]);
            }
            $update = $this->db->prepare(
                'UPDATE resilience_library_items SET status=:status, updated_at=:updated, reviewed_at=:reviewed
                 WHERE id=:id AND status=:from'
            );
            $update->execute(['status'=>$to,'updated'=>$now,'reviewed'=>$now,'id'=>$itemId,'from'=>'pending_review']);
            if ($update->rowCount() !== 1) {
                $this->db->rollBack();
                return $this->response(409, ['error'=>'library_item_state_changed']);
            }
            $audit = $this->db->prepare(
                'INSERT INTO resilience_library_review_events
                 (item_id,from_status,to_status,action,reason,operator_id,created_at)
                 VALUES (:item,:from,:to,:action,:reason,:operator,:created)'
            );
            $audit->execute([
                'item'=>$itemId,'from'=>'pending_review','to'=>$to,'action'=>$action,
                'reason'=>$reason,'operator'=>$operatorId,'created'=>$now,
            ]);
            if ($to === 'rejected') {
                $this->queueIndexPurge($itemId, $now);
            } elseif ($to === 'approved') {
                // Re-publication after a prior revocation must restore every retained text document.
                $this->queueIndexReindex($itemId, $now);
            }
            $this->db->commit();
            return $this->response(200, [
                'id'=>$itemId,'status'=>$to,'reviewedAt'=>$now,
                'operatorId'=>$operatorId,
            ]);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            throw $e;
        }
    }

    /**
     * Queue deletion for all extracted documents when an item's approval is revoked.
     * This table is deliberately separate from the indexing outbox.
     */
    /**
     * Requeue retained extracted documents on renewed approval. This also repairs
     * the race where approval occurs while a remote delete is already in flight.
     */
    private function queueIndexReindex(string $itemId, string $now): void
    {
        // Pending tombstones are superseded by the renewed approval. In-flight
        // tombstones recheck status and repair any delete/index race themselves.
        $cancel = $this->db->prepare(
            "UPDATE resilience_library_index_purge_outbox SET status='cancelled',lease_token=NULL,
             lease_owner=NULL,lease_until=NULL,updated_at=:updated
             WHERE item_id=:item AND status='pending'"
        );
        $cancel->execute(['updated'=>$now,'item'=>$itemId]);
        $select = $this->db->prepare(
            'SELECT d.id,d.content_sha256 FROM resilience_library_text_documents d
             INNER JOIN resilience_library_files f ON f.id=d.file_id
             WHERE f.item_id=:item'
        );
        $select->execute(['item'=>$itemId]);
        $insert = $this->db->prepare(
            "INSERT INTO resilience_library_index_outbox
             (id,document_id,payload_sha256,status,attempts,available_at,created_at,updated_at)
             VALUES (:id,:document,:digest,'pending',0,:available,:created,:updated)
             ON CONFLICT(document_id,payload_sha256) DO UPDATE SET
                status='pending',attempts=0,available_at=excluded.available_at,
                lease_until=NULL,lease_token=NULL,lease_owner=NULL,last_error=NULL,
                updated_at=excluded.updated_at"
        );
        $mark = $this->db->prepare(
            "UPDATE resilience_library_text_documents SET index_status='pending',updated_at=:updated WHERE id=:id"
        );
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $document) {
            $insert->execute(['id'=>self::uuid(),'document'=>$document['id'],'digest'=>$document['content_sha256'],
                'available'=>$now,'created'=>$now,'updated'=>$now]);
            $mark->execute(['updated'=>$now,'id'=>$document['id']]);
        }
    }

    private function queueIndexPurge(string $itemId, string $now): void
    {
        $select = $this->db->prepare(
            'SELECT d.id FROM resilience_library_text_documents d
             INNER JOIN resilience_library_files f ON f.id=d.file_id
             WHERE f.item_id=:item'
        );
        $select->execute(['item'=>$itemId]);
        $exists = $this->db->prepare(
            "SELECT 1 FROM resilience_library_index_purge_outbox
             WHERE document_id=:document AND status IN ('pending','processing') LIMIT 1"
        );
        $insert = $this->db->prepare(
            "INSERT INTO resilience_library_index_purge_outbox
             (id,item_id,document_id,status,attempts,available_at,created_at,updated_at)
             VALUES (:id,:item,:document,'pending',0,:available,:created,:updated)"
        );
        foreach ($select->fetchAll(PDO::FETCH_COLUMN) as $documentId) {
            $exists->execute(['document'=>$documentId]);
            if ($exists->fetchColumn()) { continue; }
            $insert->execute(['id'=>self::uuid(),'item'=>$itemId,'document'=>$documentId,
                'available'=>$now,'created'=>$now,'updated'=>$now]);
        }
    }

    private function providerAllowed(string $provider): bool
    {
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/D', $provider)) {
            return false;
        }
        $configured = array_filter(array_map('trim', explode(',', strtolower(getenv('RESILIENCE_LIBRARY_PROVIDERS') ?: ''))));
        return in_array($provider, $configured, true);
    }

    private function validHttpsUrl(string $url): bool
    {
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url)) {
            return false;
        }
        $parts = parse_url($url);
        return is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https' &&
            isset($parts['host']) && App::validHost(strtolower($parts['host'])) &&
            !isset($parts['user']) && !isset($parts['pass']) &&
            (!isset($parts['port']) || $parts['port'] === 443) && !isset($parts['fragment']);
    }

    private function optionalText(array $data, string $key, int $max): string|null|false
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }
        if (!is_string($data[$key]) || strlen($data[$key]) > $max ||
            preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $data[$key])) {
            return false;
        }
        $value = trim($data[$key]);
        return $value === '' ? null : $value;
    }

    private function stringList(mixed $value, int $maxItems, int $maxLength): ?array
    {
        if (!is_array($value) || count($value) > $maxItems) {
            return null;
        }
        $result = [];
        foreach ($value as $item) {
            if (!is_string($item) || trim($item) === '' || strlen($item) > $maxLength ||
                preg_match('/[\x00-\x1F\x7F]/', $item)) {
                return null;
            }
            $normalized = trim($item);
            if (!in_array($normalized, $result, true)) {
                $result[] = $normalized;
            }
        }
        return $result;
    }

    private function validIsbn13(string $isbn): bool
    {
        if (!preg_match('/^97[89][0-9]{10}$/D', $isbn)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $isbn[$i] * ($i % 2 === 0 ? 1 : 3);
        }
        return ((10 - ($sum % 10)) % 10) === (int) $isbn[12];
    }

    private function validIsbn10(string $isbn): bool
    {
        if (!preg_match('/^[0-9]{9}[0-9X]$/D', $isbn)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $digit = $isbn[$i] === 'X' ? 10 : (int) $isbn[$i];
            $sum += $digit * (10 - $i);
        }
        return $sum % 11 === 0;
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

    private function operatorAuthorized(array $headers): bool
    {
        $expected = getenv('RESILIENCE_OPERATOR_TOKEN') ?: '';
        $authorization = $headers['authorization'] ?? $headers['Authorization'] ?? '';
        if (strlen($expected) < 32 ||
            !preg_match('/^Bearer ([A-Za-z0-9._~+\/-]{32,512})$/D', $authorization, $match)) {
            return false;
        }
        $service = getenv('RESILIENCE_SERVICE_TOKEN') ?: '';
        if ($service !== '' && hash_equals(hash('sha256', $service), hash('sha256', $expected))) {
            return false;
        }
        return hash_equals(hash('sha256', $expected), hash('sha256', $match[1]));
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
        return ['status'=>$status,'body'=>$body];
    }
}
