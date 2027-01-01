<?php

declare(strict_types=1);

namespace Raasaad\\Resilience;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Private PDF intake gate. Files stay in quarantine unless catalog rights
 * review is approved, PDF framing is valid, and an injected scanner says clean.
 * A clean object is stored privately and is not thereby authorized for serving.
 */
final class LibraryPdfIntakeService
{
    private PDO $db;
    private ContentAddressedFilesystemStore $store;
    private string $quarantineRoot;
    private $scanner;
    private int $maxBytes;

    public function __construct(PDO $db, ContentAddressedFilesystemStore $store, string $quarantineRoot, callable $scanner, int $maxBytes = 26214400)
    {
        if ($quarantineRoot === '' || str_contains($quarantineRoot, "\0") || $maxBytes < 1024 || $maxBytes > 104857600) {
            throw new RuntimeException('Invalid library quarantine configuration.');
        }
        $this->db = $db;
        $this->store = $store;
        $this->quarantineRoot = rtrim($quarantineRoot, DIRECTORY_SEPARATOR);
        $this->scanner = $scanner;
        $this->maxBytes = $maxBytes;
        if (!is_dir($this->quarantineRoot) && !mkdir($this->quarantineRoot, 0700, true) && !is_dir($this->quarantineRoot)) {
            throw new RuntimeException('Library quarantine cannot be created.');
        }
        if (is_link($this->quarantineRoot) || !is_writable($this->quarantineRoot)) {
            throw new RuntimeException('Library quarantine is unsafe or not writable.');
        }
    }

    /** @param resource $input @return array{id:string,sha256:string,bytes:int,status:string} */
    public function ingest(string $itemId, $input, string $filename, string $declaredMime): array
    {
        if (!preg_match('/^[0-9a-f-]{36}$/iD', $itemId) ||
            !is_resource($input) || get_resource_type($input) !== 'stream' ||
            !preg_match('/^[A-Za-z0-9][A-Za-z0-9._ -]{0,180}\\.pdf$/iD', $filename) ||
            $declaredMime !== 'application/pdf') {
            throw new RuntimeException('Only a safely named PDF with application/pdf declaration is accepted.');
        }
        $item = $this->db->prepare("SELECT id FROM resilience_library_items WHERE id = :id AND status = 'approved'");
        $item->execute(['id' => $itemId]);
        if (!$item->fetchColumn()) {
            throw new RuntimeException('Library item must pass operator rights review before file intake.');
        }

        $temporary = tempnam($this->quarantineRoot, 'quarantine-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot allocate quarantine file.');
        }
        @chmod($temporary, 0600);
        $output = fopen($temporary, 'wb');
        if ($output === false) {
            @unlink($temporary);
            throw new RuntimeException('Cannot write quarantine file.');
        }
        $bytes = 0;
        try {
            while (!feof($input)) {
                $chunk = fread($input, 65536);
                if ($chunk === false) {
                    throw new RuntimeException('Upload stream read failed.');
                }
                if ($chunk === '') {
                    if (!feof($input)) {
                        throw new RuntimeException('Upload stream made no progress.');
                    }
                    break;
                }
                $bytes += strlen($chunk);
                if ($bytes > $this->maxBytes) {
                    throw new RuntimeException('PDF exceeds configured size limit.');
                }
                $offset = 0;
                while ($offset < strlen($chunk)) {
                    $written = fwrite($output, substr($chunk, $offset));
                    if ($written === false || $written === 0) {
                        throw new RuntimeException('Quarantine write failed.');
                    }
                    $offset += $written;
                }
            }
            if (!fflush($output)) {
                throw new RuntimeException('Quarantine flush failed.');
            }
        } catch (Throwable $e) {
            fclose($output);
            @unlink($temporary);
            throw $e;
        }
        fclose($output);

        try {
            if ($bytes < 16 || $bytes > $this->maxBytes) {
                throw new RuntimeException('PDF size is outside accepted bounds.');
            }
            $head = file_get_contents($temporary, false, null, 0, 8);
            $tail = file_get_contents($temporary, false, null, max(0, $bytes - 2048), min(2048, $bytes));
            if (!is_string($head) || !str_starts_with($head, '%PDF-') ||
                !is_string($tail) || !str_contains($tail, '%%EOF')) {
                throw new RuntimeException('PDF signature or end marker is invalid.');
            }
            $digest = hash_file('sha256', $temporary);
            if (!is_string($digest)) {
                throw new RuntimeException('Cannot fingerprint quarantined PDF.');
            }

            $id = self::uuid();
            $now = gmdate('c');
            $insert = $this->db->prepare("INSERT INTO resilience_library_files (id,item_id,sha256,byte_size,media_type,original_filename,scan_status,created_at) VALUES (:id,:item,:sha,:bytes,'application/pdf',:name,'quarantined',:created)");
            $insert->execute(['id'=>$id,'item'=>$itemId,'sha'=>$digest,'bytes'=>$bytes,'name'=>$filename,'created'=>$now]);

            $result = ($this->scanner)($temporary);
            if (!is_array($result) || ($result['status'] ?? null) !== 'clean' ||
                !is_string($result['engine'] ?? null) || $result['engine'] === '' ||
                !is_string($result['version'] ?? null) || $result['version'] === '') {
                $status = is_array($result) && ($result['status'] ?? null) === 'infected' ? 'infected' : 'quarantined';
                $update = $this->db->prepare('UPDATE resilience_library_files SET scan_status=:status, scanner_engine=:engine, scanner_version=:version, scanned_at=:scanned WHERE id=:id');
                $update->execute(['status'=>$status,'engine'=>(string)($result['engine'] ?? 'unknown'),'version'=>(string)($result['version'] ?? 'unknown'),'scanned'=>$now,'id'=>$id]);
                if ($status === 'infected') {
                    throw new RuntimeException('PDF was rejected by malware scanning.');
                }
                throw new RuntimeException('Antivirus scan did not produce a clean result; file remains quarantined.');
            }

            $stream = fopen($temporary, 'rb');
            if ($stream === false) {
                throw new RuntimeException('Cannot reopen scanned PDF.');
            }
            try {
                $stored = $this->store->putStream($stream, $this->maxBytes);
            } finally {
                fclose($stream);
            }
            $update = $this->db->prepare("UPDATE resilience_library_files SET sha256=:sha, scan_status='clean', scanner_engine=:engine, scanner_version=:version, scanned_at=:scanned WHERE id=:id");
            $update->execute(['sha'=>$stored['sha256'],'engine'=>$result['engine'],'version'=>$result['version'],'scanned'=>$now,'id'=>$id]);
            @unlink($temporary);
            return ['id'=>$id,'sha256'=>$stored['sha256'],'bytes'=>$stored['bytes'],'status'=>'scanned_clean_private'];
        } catch (Throwable $e) {
            if (is_file($temporary) && !str_contains($e->getMessage(), 'malware scanning') &&
                !str_contains($e->getMessage(), 'quarantined')) {
                // Invalid files and unexpected scanner failures remain isolated for operator inspection.
            }
            throw $e;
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
}
