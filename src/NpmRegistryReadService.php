<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use PDO;
use RuntimeException;

final class NpmRegistryReadService
{
    private const CDN_HOST = 'cdn.raasaad.ir';
    private const MAX_PACKUMENT_BYTES = 10485760;

    public function __construct(private PDO $db, private ContentAddressedFilesystemStore $store)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed> */
    public function package(string $encodedName, string $method, array $headers): array
    {
        if (!$this->validHost($headers)) {
            return $this->json(421, ['error'=>'registry_host_required']);
        }
        if (!in_array($method, ['GET','HEAD'], true)) {
            return $this->json(405, ['error'=>'method_not_allowed'], ['Allow'=>'GET, HEAD']);
        }
        $name = rawurldecode($encodedName);
        if (!$this->validPackageName($name)) {
            return $this->json(404, ['error'=>'not_found']);
        }
        if (!$this->providerEnabled()) {
            return $this->json(503, ['error'=>'npm_mirror_disabled']);
        }

        $metadataQuery = $this->db->prepare(
            "SELECT m.metadata_json,m.payload_sha256
             FROM resilience_npm_package_metadata m
             JOIN resilience_npm_change_queue q ON q.package_name=m.package_name
             WHERE m.package_name=:name AND q.is_deleted=0 AND q.status='metadata_fetched'
             LIMIT 1"
        );
        $metadataQuery->execute(['name'=>$name]);
        $stored = $metadataQuery->fetch();
        if (!$stored || !is_string($stored['metadata_json']) ||
            !hash_equals((string)$stored['payload_sha256'], hash('sha256', (string)$stored['metadata_json']))) {
            return $this->json(404, ['error'=>'package_not_available_locally']);
        }

        try {
            $metadata = json_decode((string)$stored['metadata_json'], true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->json(503, ['error'=>'package_metadata_corrupt']);
        }
        if (!is_array($metadata) || ($metadata['name'] ?? null) !== $name ||
            !is_array($metadata['versions'] ?? null)) {
            return $this->json(503, ['error'=>'package_metadata_invalid']);
        }

        [$namespace, $packageName] = $this->coordinate($name);
        $artifactsQuery = $this->db->prepare(
            "SELECT id,version,sha256,object_key,byte_size,sri_sha256,sri_sha384,sri_sha512,verified_at
             FROM resilience_cdn_artifacts
             WHERE provider_id='npm' AND namespace=:namespace AND package_name=:package AND path='package.tgz'
               AND state='available_verified' AND redistribution_status='approved'
             ORDER BY version ASC"
        );
        $artifactsQuery->execute(['namespace'=>$namespace,'package'=>$packageName]);
        $available = [];
        foreach ($artifactsQuery->fetchAll() as $artifact) {
            $version = (string)$artifact['version'];
            $digest = (string)$artifact['sha256'];
            $bytes = (int)$artifact['byte_size'];
            if (!$this->validVersion($version) || !preg_match('/^[a-f0-9]{64}$/D', $digest) ||
                !hash_equals($digest, (string)$artifact['object_key']) || $bytes < 1 ||
                !$this->hasStrongIntegrity($artifact)) {
                continue;
            }
            if (!$this->store->isPresent($digest, $bytes)) {
                $this->quarantineMissingObject($artifact);
                continue;
            }
            $available[$version] = $artifact;
        }

        $sourceVersions = $metadata['versions'];
        $versions = [];
        foreach ($sourceVersions as $version => $manifest) {
            if (!is_string($version) || !isset($available[$version]) || !is_array($manifest) ||
                ($manifest['name'] ?? null) !== $name || ($manifest['version'] ?? null) !== $version) {
                continue;
            }
            $artifact = $available[$version];
            $dist = $manifest['dist'] ?? [];
            if (!is_array($dist)) {
                continue;
            }
            $dist['tarball'] = $this->tarballUrl($name, $version);
            $dist['integrity'] = $this->integrity($artifact);
            unset($dist['shasum']);
            $manifest['dist'] = $dist;
            $versions[$version] = $manifest;
        }
        if ($versions === []) {
            return $this->json(404, ['error'=>'package_not_available_locally']);
        }

        $metadata['versions'] = $versions;
        $tags = is_array($metadata['dist-tags'] ?? null) ? $metadata['dist-tags'] : [];
        foreach ($tags as $tag => $version) {
            if (!is_string($version) || !isset($versions[$version])) {
                unset($tags[$tag]);
            }
        }
        if (!isset($tags['latest'])) {
            $versionNames = array_keys($versions);
            usort($versionNames, static fn(string $a, string $b): int => version_compare($b, $a));
            $tags['latest'] = $versionNames[0];
        }
        $metadata['dist-tags'] = $tags;

        $body = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (strlen($body) > self::MAX_PACKUMENT_BYTES) {
            return $this->json(503, ['error'=>'local_packument_exceeds_limit']);
        }
        $etag = '"' . hash('sha256', $body) . '"';
        $responseHeaders = [
            'Content-Type'=>'application/vnd.npm.install-v1+json; charset=utf-8',
            'Content-Length'=>(string)strlen($body),
            'ETag'=>$etag,
            'Cache-Control'=>'public, max-age=60',
            'Vary'=>'Accept',
            'X-Content-Type-Options'=>'nosniff',
            'Referrer-Policy'=>'no-referrer',
        ];
        if ($this->etagMatches($this->header($headers, 'if-none-match'), $etag)) {
            unset($responseHeaders['Content-Length']);
            return ['status'=>304,'headers'=>$responseHeaders,'body'=>''];
        }
        return ['status'=>200,'headers'=>$responseHeaders,'body'=>$method === 'HEAD' ? '' : $body];
    }

    /** @return array<string,mixed> */
    public function tarball(string $encodedName, string $encodedVersion, string $method, array $headers): array
    {
        if (!$this->validHost($headers)) {
            return $this->json(421, ['error'=>'registry_host_required']);
        }
        if (!in_array($method, ['GET','HEAD'], true)) {
            return $this->json(405, ['error'=>'method_not_allowed'], ['Allow'=>'GET, HEAD']);
        }
        $name = rawurldecode($encodedName);
        $version = rawurldecode($encodedVersion);
        if (!$this->validPackageName($name) || !$this->validVersion($version)) {
            return $this->json(404, ['error'=>'not_found']);
        }
        if (!$this->providerEnabled()) {
            return $this->json(503, ['error'=>'npm_mirror_disabled']);
        }
        [$namespace, $packageName] = $this->coordinate($name);
        $stmt = $this->db->prepare(
            "SELECT id,sha256,object_key,byte_size,verified_at,sri_sha256,sri_sha384,sri_sha512
             FROM resilience_cdn_artifacts
             WHERE provider_id='npm' AND namespace=:namespace AND package_name=:package
               AND version=:version AND path='package.tgz'
               AND state='available_verified' AND redistribution_status='approved'
             LIMIT 1"
        );
        $stmt->execute(['namespace'=>$namespace,'package'=>$packageName,'version'=>$version]);
        $artifact = $stmt->fetch();
        if (!$artifact) {
            return $this->json(404, ['error'=>'tarball_not_available_locally']);
        }
        $digest = (string)$artifact['sha256'];
        $bytes = (int)$artifact['byte_size'];
        if (!preg_match('/^[a-f0-9]{64}$/D', $digest) || !hash_equals($digest, (string)$artifact['object_key']) ||
            $bytes < 1 || !$this->hasStrongIntegrity($artifact) || !$this->store->isPresent($digest, $bytes)) {
            $this->quarantineMissingObject($artifact);
            return $this->json(503, ['error'=>'tarball_temporarily_unavailable']);
        }
        $etag = '"' . $digest . '"';
        $responseHeaders = [
            'Content-Type'=>'application/octet-stream',
            'Content-Length'=>(string)$bytes,
            'ETag'=>$etag,
            'Cache-Control'=>'public, max-age=3600',
            'Accept-Ranges'=>'bytes',
            'Content-Disposition'=>'attachment',
            'X-Content-Type-Options'=>'nosniff',
            'Referrer-Policy'=>'no-referrer',
        ];
        $verified = strtotime((string)$artifact['verified_at']);
        if ($verified !== false) {
            $responseHeaders['Last-Modified'] = gmdate('D, d M Y H:i:s', $verified) . ' GMT';
        }
        if ($this->etagMatches($this->header($headers, 'if-none-match'), $etag)) {
            unset($responseHeaders['Content-Length']);
            return ['status'=>304,'headers'=>$responseHeaders,'body'=>''];
        }
        return [
            'status'=>200,
            'headers'=>$responseHeaders,
            'internalRedirect'=>'/_cdn_objects/' . $this->store->relativePathFor($digest),
            'body'=>'',
        ];
    }

    /** @return array<string,mixed> */
    public function availability(string $rawBody, array $headers): array
    {
        if (!$this->validHost($headers)) {
            return $this->json(421, ['error'=>'registry_host_required']);
        }
        try {
            $request = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->json(422, ['error'=>'invalid_availability_request']);
        }
        if (!is_array($request) || array_is_list($request) ||
            array_diff(array_keys($request), ['packages']) ||
            !is_array($request['packages'] ?? null) || !array_is_list($request['packages']) ||
            count($request['packages']) < 1 || count($request['packages']) > 100) {
            return $this->json(422, ['error'=>'invalid_availability_request']);
        }
        if (!$this->providerEnabled()) {
            return $this->json(503, ['error'=>'npm_mirror_disabled']);
        }

        $validated = [];
        foreach ($request['packages'] as $entry) {
            if (!is_array($entry) || array_is_list($entry) ||
                array_diff(array_keys($entry), ['name','version','integrity']) ||
                !is_string($entry['name'] ?? null) || !$this->validPackageName($entry['name']) ||
                !is_string($entry['version'] ?? null) || !$this->validVersion($entry['version']) ||
                (isset($entry['integrity']) && (!is_string($entry['integrity']) || strlen($entry['integrity']) > 2048))) {
                return $this->json(422, ['error'=>'invalid_package_coordinate']);
            }
            $validated[] = [
                'name'=>$entry['name'],
                'version'=>$entry['version'],
                'integrity'=>$entry['integrity'] ?? null,
            ];
        }

        $lookup = $this->db->prepare(
            "SELECT id,sha256,object_key,byte_size,sri_sha256,sri_sha384,sri_sha512
             FROM resilience_cdn_artifacts
             WHERE provider_id='npm' AND namespace=:namespace AND package_name=:package
               AND version=:version AND path='package.tgz'
               AND state='available_verified' AND redistribution_status='approved'
             LIMIT 1"
        );
        $results = [];
        foreach ($validated as $entry) {
            [$namespace,$package] = $this->coordinate($entry['name']);
            $lookup->execute(['namespace'=>$namespace,'package'=>$package,'version'=>$entry['version']]);
            $artifact = $lookup->fetch();
            if (!$artifact) {
                $results[] = [
                    'name'=>$entry['name'],'version'=>$entry['version'],'available'=>false,
                    'reason'=>'not_available_locally',
                ];
                continue;
            }
            $digest = (string)$artifact['sha256'];
            $bytes = (int)$artifact['byte_size'];
            if (!preg_match('/^[a-f0-9]{64}$/D',$digest) ||
                !hash_equals($digest,(string)$artifact['object_key']) || $bytes < 1 ||
                !$this->hasStrongIntegrity($artifact)) {
                $results[] = [
                    'name'=>$entry['name'],'version'=>$entry['version'],'available'=>false,
                    'reason'=>'integrity_metadata_invalid',
                ];
                continue;
            }
            if (!$this->store->isPresent($digest,$bytes)) {
                $this->quarantineMissingObject($artifact);
                $results[] = [
                    'name'=>$entry['name'],'version'=>$entry['version'],'available'=>false,
                    'reason'=>'object_missing',
                ];
                continue;
            }
            if (!$this->lockfileIntegrityMatches($entry['integrity'],$artifact)) {
                $results[] = [
                    'name'=>$entry['name'],'version'=>$entry['version'],'available'=>false,
                    'reason'=>'integrity_mismatch',
                ];
                continue;
            }
            $results[] = [
                'name'=>$entry['name'],'version'=>$entry['version'],'available'=>true,
                'tarball'=>$this->tarballUrl($entry['name'],$entry['version']),
                'integrity'=>$this->integrity($artifact),
            ];
        }
        return [
            'status'=>200,
            'headers'=>[
                'Content-Type'=>'application/json; charset=utf-8',
                'Cache-Control'=>'no-store',
                'X-Content-Type-Options'=>'nosniff',
            ],
            'body'=>['results'=>$results],
        ];
    }

    private function lockfileIntegrityMatches(?string $integrity, array $artifact): bool
    {
        if ($integrity === null || trim($integrity) === '') {
            return true;
        }
        if (strlen($integrity) > 2048 || preg_match('/[\\x00-\\x08\\x0B-\\x1F\\x7F]/',$integrity)) {
            return false;
        }
        $local = [
            'sha256'=>$artifact['sri_sha256'] ?? null,
            'sha384'=>$artifact['sri_sha384'] ?? null,
            'sha512'=>$artifact['sri_sha512'] ?? null,
        ];
        $foundStrong = false;
        foreach (preg_split('/\\s+/',trim($integrity)) ?: [] as $token) {
            if (!preg_match('/^(sha1|sha256|sha384|sha512)-([A-Za-z0-9+\\/]+={0,2})$/D',$token,$match)) {
                return false;
            }
            $raw = base64_decode($match[2],true);
            $length = ['sha1'=>20,'sha256'=>32,'sha384'=>48,'sha512'=>64][$match[1]];
            if ($raw === false || strlen($raw) !== $length) {
                return false;
            }
            if ($match[1] === 'sha1') {
                continue;
            }
            if (!is_string($local[$match[1]]) || !hash_equals($local[$match[1]],$token)) {
                return false;
            }
            $foundStrong = true;
        }
        return $foundStrong;
    }

    private function providerEnabled(): bool
    {
        $stmt = $this->db->query("SELECT enabled FROM resilience_cdn_providers WHERE provider_id='npm'");
        return (int)$stmt->fetchColumn() === 1;
    }

    private function validHost(array $headers): bool
    {
        $host = strtolower(trim(explode(':', $this->header($headers, 'host'), 2)[0]));
        return $host === self::CDN_HOST;
    }

    private function validPackageName(string $name): bool
    {
        if ($name === '' || strlen($name) > 214 || preg_match('/[\\x00-\\x20\\x7F]/', $name)) {
            return false;
        }
        $segment = '[a-z0-9][a-z0-9._~-]*';
        return (bool)(preg_match('#^' . $segment . '$#D', $name) ||
            preg_match('#^@[a-z0-9][a-z0-9._~-]*/' . $segment . '$#D', $name));
    }

    private function validVersion(string $version): bool
    {
        return strlen($version) <= 160 && (bool)preg_match(
            '#^(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)(?:-[0-9A-Za-z.-]+)?(?:\\+[0-9A-Za-z.-]+)?$#D',
            $version
        );
    }

    /** @return array{string,string} */
    private function coordinate(string $name): array
    {
        if (str_starts_with($name, '@')) {
            [$scope, $package] = explode('/', $name, 2);
            return [$scope, $package];
        }
        return ['', $name];
    }

    private function hasStrongIntegrity(array $artifact): bool
    {
        $lengths = ['sri_sha256'=>32,'sri_sha384'=>48,'sri_sha512'=>64];
        $found = false;
        foreach ($lengths as $field=>$length) {
            $value = $artifact[$field] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (!is_string($value) || !preg_match('/^sha(256|384|512)-([A-Za-z0-9+\\/]+={0,2})$/D', $value, $match)) {
                return false;
            }
            $raw = base64_decode($match[2], true);
            if ($raw === false || strlen($raw) !== $length) {
                return false;
            }
            if ($field === 'sri_sha256') {
                $digest = hex2bin((string)($artifact['sha256'] ?? ''));
                if ($digest === false || !hash_equals($digest, $raw)) {
                    return false;
                }
            }
            $found = true;
        }
        return $found;
    }

    private function integrity(array $artifact): string
    {
        $values = [];
        foreach (['sri_sha512','sri_sha384','sri_sha256'] as $field) {
            if (is_string($artifact[$field] ?? null) && $artifact[$field] !== '') {
                $values[] = $artifact[$field];
            }
        }
        return implode(' ', $values);
    }

    private function tarballUrl(string $name, string $version): string
    {
        return 'https://' . self::CDN_HOST . '/npm/' . rawurlencode($name) . '/-/' . rawurlencode($version) . '.tgz';
    }

    private function etagMatches(string $header, string $etag): bool
    {
        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || preg_replace('/^W\\//', '', $candidate) === $etag) {
                return true;
            }
        }
        return false;
    }

    private function header(array $headers, string $name): string
    {
        foreach ($headers as $key => $value) {
            if (strtolower((string)$key) === strtolower($name) && is_string($value)) {
                return $value;
            }
        }
        return '';
    }

    private function quarantineMissingObject(array $artifact): void
    {
        $now = gmdate('c');
        $this->db->beginTransaction();
        try {
            $update = $this->db->prepare(
                "UPDATE resilience_cdn_artifacts SET state='quarantined',updated_at=:updated
                 WHERE id=:id AND provider_id='npm' AND state='available_verified'
                   AND redistribution_status='approved'"
            );
            $update->execute(['updated'=>$now,'id'=>$artifact['id']]);
            if ($update->rowCount() === 1) {
                $policy = $this->db->query("SELECT policy_revision FROM resilience_cdn_providers WHERE provider_id='npm'")->fetchColumn();
                $audit = $this->db->prepare(
                    "INSERT INTO resilience_cdn_audit_events
                     (artifact_id,provider_id,action,actor_id,reason,policy_revision,metadata_json,created_at)
                     VALUES (:artifact,'npm','object_missing','npm-registry-edge',
                      'Verified npm object missing or size mismatch. ',:policy,'{}',:created)"
                );
                $audit->execute(['artifact'=>$artifact['id'],'policy'=>(string)($policy ?: 'unversioned'),'created'=>$now]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private function json(int $status, array $body, array $headers = []): array
    {
        return ['status'=>$status,'headers'=>$headers,'body'=>$body];
    }
}
