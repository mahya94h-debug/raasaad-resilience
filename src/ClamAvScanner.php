<?php

declare(strict_types=1);

namespace Raasaad\\Resilience;

use RuntimeException;

/**
 * Minimal ClamAV clamd INSTREAM client. Any protocol, timeout or daemon error
 * is a hard failure; callers must never interpret an unavailable scanner as clean.
 */
final class ClamAvScanner
{
    private string $endpoint;
    private float $timeout;

    public function __construct(string $endpoint = 'unix:///run/clamav/clamd.ctl', float $timeout = 15.0)
    {
        if ($endpoint === '' || $timeout <= 0 || $timeout > 120) {
            throw new RuntimeException('Invalid antivirus scanner configuration.');
        }
        $this->endpoint = $endpoint;
        $this->timeout = $timeout;
    }

    /** @return array{status:string,engine:string,version:string} */
    public function scan(string $path): array
    {
        if (!is_file($path) || is_link($path) || !is_readable($path)) {
            throw new RuntimeException('Quarantined file is unavailable to scanner.');
        }
        $input = fopen($path, 'rb');
        if ($input === false) {
            throw new RuntimeException('Cannot open quarantined file for scanning.');
        }
        $socket = @stream_socket_client($this->endpoint, $errno, $error, $this->timeout, STREAM_CLIENT_CONNECT);
        if ($socket === false) {
            fclose($input);
            throw new RuntimeException('Antivirus scanner is unavailable.');
        }
        stream_set_timeout($socket, (int) $this->timeout, (int) (($this->timeout - (int) $this->timeout) * 1000000));
        try {
            $this->writeAll($socket, "zINSTREAM\0");
            while (!feof($input)) {
                $chunk = fread($input, 65536);
                if ($chunk === false) {
                    throw new RuntimeException('Cannot read quarantined file for scanning.');
                }
                if ($chunk === '') {
                    if (!feof($input)) {
                        throw new RuntimeException('Scanner input made no progress.');
                    }
                    break;
                }
                $this->writeAll($socket, pack('N', strlen($chunk)) . $chunk);
            }
            $this->writeAll($socket, pack('N', 0));
            $reply = '';
            while (!str_contains($reply, "\0") && strlen($reply) < 4096) {
                $part = fread($socket, 1024);
                if ($part === false || $part === '') {
                    $meta = stream_get_meta_data($socket);
                    if (!empty($meta['timed_out'])) {
                        throw new RuntimeException('Antivirus scanner timed out.');
                    }
                    throw new RuntimeException('Antivirus scanner returned no result.');
                }
                $reply .= $part;
            }
            $reply = trim(str_replace("\0", '', $reply));
            if (preg_match('/^stream: OK$/iD', $reply)) {
                return ['status' => 'clean', 'engine' => 'clamav', 'version' => 'daemon'];
            }
            if (preg_match('/^stream: .+ FOUND$/iD', $reply)) {
                return ['status' => 'infected', 'engine' => 'clamav', 'version' => 'daemon'];
            }
            throw new RuntimeException('Antivirus scanner returned an invalid response.');
        } finally {
            fclose($input);
            fclose($socket);
        }
    }

    private function writeAll($stream, string $data): void
    {
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $written = fwrite($stream, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Antivirus scanner connection failed.');
            }
            $offset += $written;
        }
    }
}
