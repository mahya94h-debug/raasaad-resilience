<?php

declare(strict_types=1);

use Raasaad\Resilience\ContentAddressedFilesystemStore;
use Raasaad\Resilience\LibraryPdfIntakeService;

function libraryPdfIntakeTests(PDO $pdo): void
{
    $item = $pdo->query("SELECT id FROM resilience_library_items WHERE status='pending_review' ORDER BY created_at LIMIT 1")->fetchColumn();
    if (!$item) {
        throw new RuntimeException('Library PDF intake fixture requires a pending catalog item.');
    }
    $gateRoot = sys_get_temp_dir() . '/raasaad-library-deny-' . bin2hex(random_bytes(4));
    $notApproved = new LibraryPdfIntakeService($pdo, new ContentAddressedFilesystemStore($gateRoot . '/objects'), $gateRoot . '/quarantine', static fn(string $path): array => ['status'=>'clean','engine'=>'test-av','version'=>'1.0'], 4096);
    $pendingInput = fopen('php://temp','w+b'); fwrite($pendingInput,"%PDF-1.7\\n%%EOF\\n"); rewind($pendingInput);
    try {
        $notApproved->ingest((string)$item,$pendingInput,'pending.pdf','application/pdf');
        throw new RuntimeException('Pending rights review must block file intake.');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'Pending rights review must block file intake.') { throw $e; }
    } finally { fclose($pendingInput); }
    // Test fixture simulates a separately completed operator rights decision.
    $pdo->prepare("UPDATE resilience_library_items SET status='approved' WHERE id=:id")->execute(['id'=>$item]);
    $root = sys_get_temp_dir() . '/raasaad-library-pdf-' . bin2hex(random_bytes(6));
    $store = new ContentAddressedFilesystemStore($root . '/objects');
    $scannerCalls = 0;
    $cleanScanner = static function (string $path) use (&$scannerCalls): array {
        $scannerCalls++;
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('Scanner must receive a regular quarantined file.');
        }
        return ['status'=>'clean','engine'=>'test-av','version'=>'1.0'];
    };
    $service = new LibraryPdfIntakeService($pdo, $store, $root . '/quarantine', $cleanScanner, 4096);
    $pdf = "%PDF-1.7\n1 0 obj<<>>endobj\n%%EOF\n";
    $input = fopen('php://temp','w+b');
    fwrite($input,$pdf); rewind($input);
    $stored = $service->ingest((string)$item,$input,'book-edition.pdf','application/pdf');
    fclose($input);
    if ($stored['status'] !== 'scanned_clean_private' || $stored['sha256'] !== hash('sha256',$pdf) || $scannerCalls !== 1) {
        throw new RuntimeException('Clean PDF must be scanned before private content-addressed storage.');
    }
    $row = $pdo->prepare('SELECT scan_status, scanner_engine, media_type FROM resilience_library_files WHERE id=:id');
    $row->execute(['id'=>$stored['id']]);
    $record = $row->fetch(PDO::FETCH_ASSOC);
    if (!$record || $record['scan_status'] !== 'clean' || $record['scanner_engine'] !== 'test-av' || $record['media_type'] !== 'application/pdf') {
        throw new RuntimeException('Clean scan evidence must be persisted.');
    }

    $before = count(glob($root . '/quarantine/*') ?: []);
    $infected = new LibraryPdfIntakeService($pdo,$store,$root . '/quarantine',static fn(string $path): array => ['status'=>'infected','engine'=>'test-av','version'=>'1.0'],4096);
    $badInput = fopen('php://temp','w+b'); fwrite($badInput,$pdf); rewind($badInput);
    try {
        $infected->ingest((string)$item,$badInput,'infected.pdf','application/pdf');
        throw new RuntimeException('Infected PDF must be rejected.');
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(),'malware scanning')) { throw $e; }
    } finally { fclose($badInput); }
    $infectedRow = $pdo->query("SELECT scan_status FROM resilience_library_files WHERE original_filename='infected.pdf' ORDER BY created_at DESC LIMIT 1")->fetchColumn();
    if ($infectedRow !== 'infected' || count(glob($root . '/quarantine/*') ?: []) <= $before) {
        throw new RuntimeException('Infected file must remain quarantined and be auditable.');
    }

    $unavailable = new LibraryPdfIntakeService($pdo,$store,$root . '/quarantine',static function (string $path): array {
        throw new RuntimeException('scanner unavailable');
    },4096);
    $offlineInput = fopen('php://temp','w+b'); fwrite($offlineInput,$pdf); rewind($offlineInput);
    try { $unavailable->ingest((string)$item,$offlineInput,'offline.pdf','application/pdf'); throw new RuntimeException('Unavailable scanner must fail closed.'); }
    catch (RuntimeException $e) { if ($e->getMessage() === 'Unavailable scanner must fail closed.') { throw $e; } }
    finally { fclose($offlineInput); }

    foreach ([['../x.pdf','application/pdf'],['file.exe','application/pdf'],['file.pdf','application/octet-stream']] as [$name,$mime]) {
        $invalid = fopen('php://temp','w+b'); fwrite($invalid,$pdf); rewind($invalid);
        try { $service->ingest((string)$item,$invalid,$name,$mime); throw new RuntimeException('Unsafe file declaration must be rejected.'); }
        catch (RuntimeException $e) { if ($e->getMessage() === 'Unsafe file declaration must be rejected.') { throw $e; } }
        finally { fclose($invalid); }
    }
    $oversize = fopen('php://temp','w+b'); fwrite($oversize,str_repeat('A',5000)); rewind($oversize);
    try { $service->ingest((string)$item,$oversize,'large.pdf','application/pdf'); throw new RuntimeException('Oversized upload must be rejected.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'size limit')) { throw $e; } }
    finally { fclose($oversize); }
}
