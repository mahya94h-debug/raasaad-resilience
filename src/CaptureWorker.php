<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use RuntimeException;
use Throwable;

final class CaptureWorker
{
    private const MAX_ARCHIVE_BYTES = 10485760 + 32768;
    /** @var callable():array */
    private $claim;

    /** @var callable(string,string):array */
    private $fetch;

    /** @var callable(string,string,string):array */
    private $complete;

    /** @var callable(string,string,string):array */
    private $fail;

    public function __construct(
        callable $claim,
        callable $fetch,
        callable $complete,
        callable $fail,
        private ContentAddressedFilesystemStore $store
    ) {
        $this->claim = $claim;
        $this->fetch = $fetch;
        $this->complete = $complete;
        $this->fail = $fail;
    }

    /** @return array{status:string,captureId?:string,sha256?:string,bytes?:int} */
    public function runOnce(): array
    {
        $claim = ($this->claim)();
        if (!is_array($claim)) {
            return ['status'=>'control_plane_error'];
        }
        if (($claim['status'] ?? 0) === 204) {
            return ['status'=>'empty'];
        }
        if (($claim['status'] ?? 0) !== 200 || !is_array($claim['body'] ?? null)) {
            return ['status'=>'control_plane_error'];
        }
        $job = $claim['body'];
        if (!is_string($job['id'] ?? null) || !is_string($job['leaseToken'] ?? null) ||
            !is_string($job['host'] ?? null) || !is_string($job['path'] ?? null)) {
            return ['status'=>'invalid_lease'];
        }
        $captureId = $job['id'];
        $leaseToken = $job['leaseToken'];
        $host = $job['host'];
        $path = $job['path'];
        if (!preg_match('/^[0-9a-f-]{36}$/iD', $captureId) ||
            !preg_match('/^[a-f0-9]{64}$/D', $leaseToken) ||
            !App::validHost($host) || !App::validRelativePath($path)) {
            return ['status'=>'invalid_lease'];
        }

        try {
            $response = ($this->fetch)($host, $path);
        } catch (Throwable) {
            return $this->reportFailure($captureId, $leaseToken, 'fetch_failed');
        }
        if (!is_array($response) || ($response['status'] ?? 0) !== 200 || !is_string($response['body'] ?? null) ||
            !is_array($response['headers'] ?? null) || !is_string($response['finalUrl'] ?? null)) {
            return $this->reportFailure($captureId, $leaseToken, 'upstream_http_error');
        }
        try {
            $archiveRecord = (new WarcResponseWriter())->encode(
                $response['finalUrl'], $response['status'], $response['headers'], $response['body']
            );
        } catch (Throwable) {
            return $this->reportFailure($captureId, $leaseToken, 'archive_format_failed');
        }

        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            return $this->reportFailure($captureId, $leaseToken, 'storage_failed');
        }
        try {
            $body = $archiveRecord;
            $offset = 0;
            $length = strlen($body);
            while ($offset < $length) {
                $written = fwrite($stream, substr($body, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Capture stream write failed.');
                }
                $offset += $written;
            }
            rewind($stream);
            $stored = $this->store->putStream($stream, self::MAX_ARCHIVE_BYTES);
            fclose($stream);
        } catch (Throwable) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            return $this->reportFailure($captureId, $leaseToken, 'storage_failed');
        }

        try {
            $completed = ($this->complete)($captureId, $leaseToken, $stored['sha256']);
        } catch (Throwable) {
            return ['status'=>'completion_pending','captureId'=>$captureId,'sha256'=>$stored['sha256'],'bytes'=>$stored['bytes']];
        }
        if (!is_array($completed) || ($completed['status'] ?? 0) !== 200) {
            return ['status'=>'completion_pending','captureId'=>$captureId,'sha256'=>$stored['sha256'],'bytes'=>$stored['bytes']];
        }
        return ['status'=>'stored','captureId'=>$captureId,'sha256'=>$stored['sha256'],'bytes'=>$stored['bytes']];
    }

    private function reportFailure(string $captureId, string $leaseToken, string $errorCode): array
    {
        try {
            $result = ($this->fail)($captureId, $leaseToken, $errorCode);
            return ($result['status'] ?? 0) === 200
                ? ['status'=>'failed','captureId'=>$captureId,'errorCode'=>$errorCode]
                : ['status'=>'failure_report_pending','captureId'=>$captureId,'errorCode'=>$errorCode];
        } catch (Throwable) {
            return ['status'=>'failure_report_pending','captureId'=>$captureId,'errorCode'=>$errorCode];
        }
    }
}
