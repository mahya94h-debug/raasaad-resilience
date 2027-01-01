<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;
use Throwable;

/**
 * EPUB intake gate: approved catalog record -> private quarantine -> bounded
 * structural validation -> malware scan -> private content-addressed storage.
 * No member is extracted and no public serving capability is provided.
 */
final class LibraryEpubIntakeService
{
    private PDO $db;
    private ContentAddressedFilesystemStore $store;
    private EpubArchiveValidator $validator;
    private string $quarantineRoot;
    private $scanner;
    private int $maxBytes;

    public function __construct(PDO $db, ContentAddressedFilesystemStore $store, EpubArchiveValidator $validator, string $quarantineRoot, callable $scanner, int $maxBytes = 52428800)
    {
        if ($quarantineRoot === '' || str_contains($quarantineRoot, "\0") || $maxBytes < 1024 || $maxBytes > 104857600) {
            throw new RuntimeException('Invalid EPUB quarantine configuration.');
        }
        $this->db = $db;
        $this->store = $store;
        $this->validator = $validator;
        $this->quarantineRoot = rtrim($quarantineRoot, DIRECTORY_SEPARATOR);
        $this->scanner = $scanner;
        $this->maxBytes = $maxBytes;
        if (!is_dir($this->quarantineRoot) && !mkdir($this->quarantineRoot, 0700, true) && !is_dir($this->quarantineRoot)) {
            throw new RuntimeException('EPUB quarantine cannot be created.');
        }
        if (is_link($this->quarantineRoot) || !is_writable($this->quarantineRoot)) {
            throw new RuntimeException('EPUB quarantine is unsafe or not writable.');
        }
    }

    /** @param resource $input @return array{id:string,sha256:string,bytes:int,status:string,package_path:string} */
    public function ingest(string $itemId, $input, string $filename, string $declaredMime): array
    {
        if (!preg_match('/^[0-9a-f-]{36}$/iD', $itemId) ||
            !is_resource($input) || get_resource_type($input) !== 'stream' ||
            !preg_match('/^[A-Za-z0-9][A-Za-z0-9._ -]{0,180}\.epub$/iD', $filename) ||
            $declaredMime !== 'application/epub+zip') {
            throw new RuntimeException('Only a safely named EPUB with application/epub+zip declaration is accepted.');
        }
        $item = $this->db->prepare("SELECT id FROM resilience_library_items WHERE id = :id AND status = 'approved'");
        $item->execute(['id' => $itemId]);
        if (!$item->fetchColumn()) {
            throw new RuntimeException('Library item must pass operator rights review before EPUB intake.');
        }

        $temporary = tempnam($this->quarantineRoot, 'quarantine-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot allocate EPUB quarantine file.');
        }
        @chmod($temporary, 0600);
        $output = fopen($temporary, 'wb');
        if ($output === false) {
            @unlink($temporary);
            throw new RuntimeException('Cannot write EPUB quarantine file.');
        }
        $bytes = 0;
        try {
            while (!feof($input)) {
                $chunk = fread($input, 65536);
                if ($chunk === false) {
                    throw new RuntimeException('EPUB upload stream read failed.');
                }
                if ($chunk === '') {
                    if (!feof($input)) {
                        throw new RuntimeException('EPUB upload stream made no progress.');
                    }
                    break;
                }
                $bytes += strlen($chunk);
                if ($bytes > $this->maxBytes) {
                    throw new RuntimeException('EPUB exceeds configured size limit.');
                }
                $offset = 0;
                while ($offset < strlen($chunk)) {
                    $written = fwrite($output, substr($chunk, $offset));
                    if ($written === false || $written === 0) {
                        throw new RuntimeException('EPUB quarantine write failed.');
                    }
                    $offset += $written;
                }
            }
            if (!fflush($output)) {
                throw new RuntimeException('EPUB quarantine flush failed.');
            }
        } catch (Throwable $e) {
            fclose($output);
            @unlink($temporary);
            throw $e;
        }
        fclose($output);

        $validated = $this->validator->validate($temporary);
        $digest = hash_file('sha256', $temporary);
        if (!is_string($digest)) {
            throw new RuntimeException('Cannot fingerprint quarantined EPUB.');
        }
        $id = self::uuid();
        $now = gmdate('c');
        $insert = $this->db->prepare("INSERT INTO resilience_library_files (id,item_id,sha256,byte_size,media_type,original_filename,scan_status,created_at) VALUES (:id,:item,:sha,:bytes,'application/epub+zip',:name,'quarantined',:created)");
        $insert->execute(['id'=>$id,'item'=>$itemId,'sha'=>$digest,'bytes'=>$bytes,'name'=>$filename,'created'=>$now]);

        $result = ($this->scanner)($temporary);
        if (!is_array($result) || ($result['status'] ?? null) !== 'clean' ||
            !is_string($result['engine'] ?? null) || $result['engine'] === '' ||
            !is_string($result['version'] ?? null) || $result['version'] === '') {
            $status = is_array($result) && ($result['status'] ?? null) === 'infected' ? 'infected' : 'quarantined';
            $update = $this->db->prepare('UPDATE resilience_library_files SET scan_status=:status, scanner_engine=:engine, scanner_version=:version, scanned_at=:scanned WHERE id=:id');
            $update->execute(['status'=>$status,'engine'=>(string)($result['engine'] ?? 'unknown'),'version'=>(string)($result['version'] ?? 'unknown'),'scanned'=>$now,'id'=>$id]);
            if ($status === 'infected') {
                throw new RuntimeException('EPUB was rejected by malware scanning.');
            }
            throw new RuntimeException('EPUB antivirus scan did not produce a clean result; file remains quarantined.');
        }

        $stream = fopen($temporary, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Cannot reopen scanned EPUB.');
        }
        try {
            $stored = $this->store->putStream($stream, $this->maxBytes);
        } finally {
            fclose($stream);
        }
        $update = $this->db->prepare("UPDATE resilience_library_files SET sha256=:sha, scan_status='clean', scanner_engine=:engine, scanner_version=:version, scanned_at=:scanned WHERE id=:id");
        $update->execute(['sha'=>$stored['sha256'],'engine'=>$result['engine'],'version'=>$result['version'],'scanned'=>$now,'id'=>$id]);
        @unlink($temporary);
        return ['id'=>$id,'sha256'=>$stored['sha256'],'bytes'=>$stored['bytes'],'status'=>'scanned_clean_private','package_path'=>$validated['package_path']];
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
