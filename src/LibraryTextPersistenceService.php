<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Converts an already-clean, rights-approved EPUB into durable text documents
 * and a transactional search-index outbox. This service never serves text.
 */
final class LibraryTextPersistenceService
{
    private PDO $db;
    private ContentAddressedFilesystemStore $store;
    private EpubTextExtractor $extractor;
    private string $workRoot;
    private int $maxObjectBytes;
    private const EXTRACTOR_VERSION = 'epub-xhtml-v1';

    public function __construct(PDO $db, ContentAddressedFilesystemStore $store, EpubTextExtractor $extractor, string $workRoot, int $maxObjectBytes = 104857600)
    {
        if ($workRoot === '' || str_contains($workRoot, "\0") || $maxObjectBytes < 1024 || $maxObjectBytes > 104857600) {
            throw new RuntimeException('Invalid library text extraction workspace configuration.');
        }
        $this->db = $db;
        $this->store = $store;
        $this->extractor = $extractor;
        $this->workRoot = rtrim($workRoot, DIRECTORY_SEPARATOR);
        $this->maxObjectBytes = $maxObjectBytes;
        if (!is_dir($this->workRoot) && !mkdir($this->workRoot, 0700, true) && !is_dir($this->workRoot)) {
            throw new RuntimeException('Library extraction workspace cannot be created.');
        }
        if (is_link($this->workRoot) || !is_writable($this->workRoot)) {
            throw new RuntimeException('Library extraction workspace is unsafe or not writable.');
        }
    }

    /** @return array{file_id:string,documents:int,characters:int,outbox_events:int,extractor_version:string} */
    public function extractEpub(string $fileId): array
    {
        if (!preg_match('/^[0-9a-f-]{36}$/iD', $fileId)) {
            throw new RuntimeException('Invalid library file identifier.');
        }
        $query = $this->db->prepare(
            "SELECT f.id,f.sha256,f.byte_size,f.media_type,f.scan_status,i.status AS item_status
             FROM resilience_library_files f
             INNER JOIN resilience_library_items i ON i.id=f.item_id
             WHERE f.id=:id"
        );
        $query->execute(['id'=>$fileId]);
        $file = $query->fetch(PDO::FETCH_ASSOC);
        if (!$file || $file['item_status'] !== 'approved' || $file['scan_status'] !== 'clean' ||
            $file['media_type'] !== 'application/epub+zip') {
            throw new RuntimeException('Only rights-approved, malware-clean EPUB objects may be extracted.');
        }
        $bytes = (int)$file['byte_size'];
        if ($bytes < 1 || $bytes > $this->maxObjectBytes || !$this->store->verify((string)$file['sha256'])) {
            throw new RuntimeException('EPUB object is outside limits or failed integrity verification.');
        }

        $temporary = tempnam($this->workRoot, 'extract-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot allocate extraction workspace file.');
        }
        @chmod($temporary, 0600);
        try {
            $input = $this->store->open((string)$file['sha256']);
            $output = fopen($temporary, 'wb');
            if ($output === false) {
                fclose($input);
                throw new RuntimeException('Cannot open extraction workspace file.');
            }
            $copied = 0;
            try {
                while (!feof($input)) {
                    $chunk = fread($input, 65536);
                    if ($chunk === false) {
                        throw new RuntimeException('Cannot read verified EPUB object.');
                    }
                    if ($chunk === '') {
                        if (!feof($input)) {
                            throw new RuntimeException('Verified EPUB stream made no progress.');
                        }
                        break;
                    }
                    $copied += strlen($chunk);
                    if ($copied > $this->maxObjectBytes) {
                        throw new RuntimeException('EPUB object exceeded extraction byte ceiling.');
                    }
                    $offset = 0;
                    while ($offset < strlen($chunk)) {
                        $written = fwrite($output, substr($chunk, $offset));
                        if ($written === false || $written === 0) {
                            throw new RuntimeException('Cannot write extraction workspace file.');
                        }
                        $offset += $written;
                    }
                }
                if (!fflush($output) || $copied !== $bytes || !hash_equals((string)$file['sha256'], (string)hash_file('sha256', $temporary))) {
                    throw new RuntimeException('EPUB workspace copy failed integrity verification.');
                }
            } finally {
                fclose($input);
                fclose($output);
            }

            $extracted = $this->extractor->extract($temporary);
            $now = gmdate('c');
            $outboxCount = 0;
            $this->db->beginTransaction();
            try {
                foreach ($extracted['documents'] as $ordinal => $document) {
                    $text = (string)$document['text'];
                    $digest = hash('sha256', $text);
                    $id = self::documentId($fileId, self::EXTRACTOR_VERSION, (string)$document['path']);
                    $script = self::scriptHint($text);
                    $upsert = $this->db->prepare(
                        "INSERT INTO resilience_library_text_documents
                         (id,file_id,extractor_version,source_path,ordinal,text_content,character_count,script_hint,content_sha256,index_status,created_at,updated_at)
                         VALUES (:id,:file,:version,:path,:ordinal,:text,:characters,:script,:digest,'pending',:created,:updated)
                         ON CONFLICT(file_id,extractor_version,source_path) DO UPDATE SET
                         ordinal=excluded.ordinal,text_content=excluded.text_content,
                         character_count=excluded.character_count,script_hint=excluded.script_hint,
                         content_sha256=excluded.content_sha256,index_status=CASE WHEN resilience_library_text_documents.content_sha256<>excluded.content_sha256 THEN 'pending' ELSE resilience_library_text_documents.index_status END,updated_at=excluded.updated_at"
                    );
                    $upsert->execute([
                        'id'=>$id,'file'=>$fileId,'version'=>self::EXTRACTOR_VERSION,
                        'path'=>$document['path'],'ordinal'=>$ordinal,'text'=>$text,
                        'characters'=>(int)$document['characters'],'script'=>$script,
                        'digest'=>$digest,'created'=>$now,'updated'=>$now,
                    ]);
                    $event = $this->db->prepare(
                        "INSERT INTO resilience_library_index_outbox
                         (id,document_id,payload_sha256,status,attempts,available_at,created_at,updated_at)
                         VALUES (:id,:document,:digest,'pending',0,:available,:created,:updated)
                         ON CONFLICT(document_id,payload_sha256) DO NOTHING"
                    );
                    $event->execute([
                        'id'=>self::uuid(),'document'=>$id,'digest'=>$digest,
                        'available'=>$now,'created'=>$now,'updated'=>$now,
                    ]);
                    $outboxCount += $event->rowCount();
                }
                $this->db->commit();
            } catch (Throwable $e) {
                if ($this->db->inTransaction()) { $this->db->rollBack(); }
                throw $e;
            }
            return [
                'file_id'=>$fileId,
                'documents'=>count($extracted['documents']),
                'characters'=>(int)$extracted['total_characters'],
                'outbox_events'=>$outboxCount,
                'extractor_version'=>self::EXTRACTOR_VERSION,
            ];
        } finally {
            if (is_file($temporary) && !is_link($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private static function scriptHint(string $text): string
    {
        $arabic = preg_match_all('/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{08A0}-\x{08FF}]/u', $text) ?: 0;
        $latin = preg_match_all('/[A-Za-z]/', $text) ?: 0;
        if ($arabic > 0 && $latin > 0) { return 'mixed'; }
        if ($arabic > 0) { return 'arabic'; }
        if ($latin > 0) { return 'latin'; }
        return trim($text) === '' ? 'unknown' : 'other';
    }

    private static function documentId(string $fileId, string $version, string $path): string
    {
        $hex = substr(hash('sha256', $fileId . "\0" . $version . "\0" . $path), 0, 32);
        return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
    }
}
