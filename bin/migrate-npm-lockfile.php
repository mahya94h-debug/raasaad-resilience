<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Raasaad\Resilience\NpmLockfileMigrationService;

try {
    $input = '';
    $output = '';
    $allowPartial = false;
    $overwrite = false;
    $inPlace = false;
    foreach (array_slice($argv,1) as $argument) {
        if (str_starts_with($argument,'--input=')) {
            $input = substr($argument,8);
        } elseif (str_starts_with($argument,'--output=')) {
            $output = substr($argument,9);
        } elseif ($argument === '--allow-partial') {
            $allowPartial = true;
        } elseif ($argument === '--overwrite') {
            $overwrite = true;
        } elseif ($argument === '--in-place') {
            $inPlace = true;
        } else {
            throw new InvalidArgumentException('Unsupported option: ' . $argument);
        }
    }
    if ($input === '' || !is_file($input) || is_link($input) || filesize($input) > 52428800) {
        throw new RuntimeException('A regular package-lock.json file up to 50 MiB is required.');
    }
    if ($inPlace) {
        if (!$overwrite) {
            throw new RuntimeException('--in-place requires --overwrite.');
        }
        $output = $input;
    } elseif ($output === '') {
        $output = dirname($input) . DIRECTORY_SEPARATOR . 'package-lock.raasaad.json';
    }
    if (realpath($input) !== false && realpath($output) === realpath($input) && !$inPlace) {
        throw new RuntimeException('Input and output paths must differ unless --in-place is explicit.');
    }
    if (is_link($output) || (file_exists($output) && !$overwrite)) {
        throw new RuntimeException('Output exists or is a symlink; choose a new path or pass --overwrite.');
    }
    $json = file_get_contents($input);
    if (!is_string($json)) {
        throw new RuntimeException('Cannot read input package lockfile.');
    }
    $lockfile = json_decode($json,true,128,JSON_THROW_ON_ERROR);
    if (!is_array($lockfile)) {
        throw new RuntimeException('package-lock.json root must be a JSON object.');
    }

    $availability = static function (array $packages): array {
        $payload = json_encode(['packages'=>$packages],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $responseBody = '';
        $curl = curl_init('https://cdn.raasaad.ir/v1/cdn/npm/availability');
        if ($curl === false) {
            throw new RuntimeException('Cannot initialize HTTPS availability request.');
        }
        curl_setopt_array($curl,[
            CURLOPT_POST=>true,
            CURLOPT_POSTFIELDS=>$payload,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT=>5,
            CURLOPT_TIMEOUT=>30,
            CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_MAXREDIRS=>0,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_PROXY=>'',
            CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_NOSIGNAL=>true,
            CURLOPT_WRITEFUNCTION=>static function ($handle,string $chunk) use (&$responseBody): int {
                if (strlen($responseBody)+strlen($chunk)>1048576) {
                    return 0;
                }
                $responseBody.=$chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($curl);
        $status = (int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($ok === false || $status !== 200) {
            throw new RuntimeException('RaaSaaD availability request failed (HTTP ' . $status . '): ' . ($error ?: 'non-success response'));
        }
        $decoded = json_decode($responseBody,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || !is_array($decoded['results'] ?? null)) {
            throw new RuntimeException('RaaSaaD availability response is malformed.');
        }
        return $decoded['results'];
    };

    $service = new NpmLockfileMigrationService();
    $result = $service->migrate($lockfile,$availability,$allowPartial);
    fwrite(STDOUT,json_encode(['report'=>$result['report']],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL);
    if (!$result['report']['complete'] && !$allowPartial) {
        fwrite(STDERR,"No lockfile was written: local coverage is incomplete. Mirror missing dependencies or explicitly opt into --allow-partial.\n");
        exit(2);
    }

    $directory = dirname($output);
    if (!is_dir($directory) || !is_writable($directory)) {
        throw new RuntimeException('Output directory does not exist or is not writable.');
    }
    $temporary = tempnam($directory,'.raasaad-lockfile-');
    if ($temporary === false) {
        throw new RuntimeException('Cannot allocate an atomic lockfile output.');
    }
    try {
        $outputJson = json_encode($result['lockfile'],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE) . PHP_EOL;
        if (file_put_contents($temporary,$outputJson,LOCK_EX) !== strlen($outputJson)) {
            throw new RuntimeException('Could not write complete migrated lockfile.');
        }
        $mode = file_exists($output) ? (fileperms($output)&0777) : 0644;
        @chmod($temporary,$mode);
        if (!rename($temporary,$output)) {
            throw new RuntimeException('Could not atomically publish migrated lockfile.');
        }
    } finally {
        if (is_file($temporary)) {
            @unlink($temporary);
        }
    }
    fwrite(STDOUT,'Wrote migrated lockfile: ' . $output . PHP_EOL);
} catch (Throwable $e) {
    error_log('RaaSaaD npm lockfile migration: ' . $e->getMessage());
    fwrite(STDERR,'Lockfile migration failed; the input file was not modified. ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
