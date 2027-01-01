<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

use RuntimeException;

final class NpmLockfileMigrationService
{
    /** @return array{lockfile:array<string,mixed>,report:array<string,mixed>} */
    public function migrate(array $lockfile, callable $availability, bool $allowPartial = false): array
    {
        $lockfileVersion = $lockfile['lockfileVersion'] ?? null;
        if (!in_array($lockfileVersion,[2,3],true) || !is_array($lockfile['packages'] ?? null) ||
            array_is_list($lockfile['packages'])) {
            throw new RuntimeException('Only npm package-lock v2/v3 files with a packages map are supported.');
        }

        $candidates = [];
        $registryPaths = [];
        $external = [];
        $skipped = [];
        foreach ($lockfile['packages'] as $path=>$record) {
            if ($path === '' || !is_array($record) || ($record['link'] ?? false) === true) {
                continue;
            }
            $resolved = $record['resolved'] ?? null;
            if ($resolved !== null && (!is_string($resolved) || !$this->isNpmRegistryUrl($resolved))) {
                $externalParts = is_string($resolved) ? parse_url($resolved) : false;
                $external[] = ['path'=>$path,'resolvedHost'=>is_array($externalParts)?(string)($externalParts['host']??''):'unresolved'];
                continue;
            }
            $name = is_string($record['name'] ?? null) ? $record['name'] : $this->inferPackageName((string)$path);
            $version = $record['version'] ?? null;
            if (!$this->validPackageName($name) || !is_string($version) || !$this->validVersion($version)) {
                $skipped[] = ['path'=>$path,'reason'=>'package_name_or_version_unavailable'];
                continue;
            }
            $integrity = $record['integrity'] ?? null;
            if ($integrity !== null && !is_string($integrity)) {
                $skipped[] = ['path'=>$path,'reason'=>'invalid_integrity_field'];
                continue;
            }
            $key = $name . "\0" . $version . "\0" . (string)$integrity;
            $candidates[$key] = [
                'name'=>$name,'version'=>$version,'integrity'=>$integrity,
            ];
            $registryPaths[$key][] = (string)$path;
        }

        $unique = array_values($candidates);
        $results = [];
        foreach (array_chunk($unique,100) as $batch) {
            $response = $availability($batch);
            if (!is_array($response) || count($response) !== count($batch)) {
                throw new RuntimeException('RaaSaaD availability API returned an invalid batch response.');
            }
            foreach ($batch as $index=>$candidate) {
                $result = $response[$index] ?? null;
                if (!is_array($result) || ($result['name'] ?? null) !== $candidate['name'] ||
                    ($result['version'] ?? null) !== $candidate['version'] ||
                    !is_bool($result['available'] ?? null)) {
                    throw new RuntimeException('RaaSaaD availability API returned a mismatched package result.');
                }
                $key = $candidate['name'] . "\0" . $candidate['version'] . "\0" . (string)$candidate['integrity'];
                $results[$key] = $result;
            }
        }

        $rewritten = 0;
        $missing = [];
        foreach ($results as $key=>$result) {
            if (!$result['available']) {
                $missing[] = [
                    'name'=>$candidates[$key]['name'],
                    'version'=>$candidates[$key]['version'],
                    'reason'=>is_string($result['reason'] ?? null) ? $result['reason'] : 'not_available_locally',
                    'paths'=>$registryPaths[$key],
                ];
                continue;
            }
            $url = $result['tarball'] ?? null;
            $integrity = $result['integrity'] ?? null;
            if (!is_string($url) || !$this->isRaaSaaDTarballUrl($url) ||
                !is_string($integrity) || !$this->validStrongIntegrity($integrity)) {
                throw new RuntimeException('Availability API returned an unsafe tarball URL or invalid SRI value.');
            }
            foreach ($registryPaths[$key] as $path) {
                $lockfile['packages'][$path]['resolved'] = $url;
                if (!isset($lockfile['packages'][$path]['integrity'])) {
                    $lockfile['packages'][$path]['integrity'] = $integrity;
                }
                $rewritten++;
            }
        }

        $report = [
            'lockfileVersion'=>$lockfileVersion,
            'registryPackages'=>count($registryPaths),
            'rewrittenPackageEntries'=>$rewritten,
            'missing'=>count($missing),
            'missingPackages'=>$missing,
            'externalDependenciesLeftUntouched'=>count($external),
            'externalDependencies'=>$external,
            'skipped'=>count($skipped),
            'skippedEntries'=>$skipped,
            'complete'=>count($missing)===0 && count($skipped)===0 && count($external)===0,
            'partialOutputAllowed'=>$allowPartial,
        ];
        return ['lockfile'=>$lockfile,'report'=>$report];
    }

    private function inferPackageName(string $path): string
    {
        $marker = strrpos($path,'/node_modules/');
        if ($marker !== false) {
            $tail = substr($path,$marker+strlen('/node_modules/'));
        } elseif (str_starts_with($path,'node_modules/')) {
            $tail = substr($path,strlen('node_modules/'));
        } else {
            return '';
        }
        $parts = explode('/',$tail);
        if (($parts[0] ?? '') === '' || str_starts_with((string)($parts[0] ?? ''),'node_modules')) {
            return '';
        }
        if (str_starts_with($parts[0],'@')) {
            return isset($parts[1]) ? $parts[0] . '/' . $parts[1] : '';
        }
        return $parts[0];
    }

    private function isNpmRegistryUrl(string $url): bool
    {
        if (strlen($url)>2048 || trim($url)!==$url) {
            return false;
        }
        $parts = parse_url($url);
        return is_array($parts) && strtolower((string)($parts['scheme']??''))==='https' &&
            strtolower((string)($parts['host']??''))==='registry.npmjs.org' &&
            (!isset($parts['port']) || $parts['port']===443) &&
            !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment']);
    }

    private function isRaaSaaDTarballUrl(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts) && strtolower((string)($parts['scheme']??''))==='https' &&
            strtolower((string)($parts['host']??''))==='cdn.raasaad.ir' &&
            !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['query']) &&
            !isset($parts['fragment']) && str_starts_with((string)($parts['path']??''),'/npm/');
    }

    private function validPackageName(string $name): bool
    {
        if ($name==='' || strlen($name)>214 || preg_match('/[\\x00-\\x20\\x7F]/',$name)) {
            return false;
        }
        $segment='[a-z0-9][a-z0-9._~-]*';
        return (bool)(preg_match('#^'.$segment.'$#D',$name) ||
            preg_match('#^@[a-z0-9][a-z0-9._~-]*/'.$segment.'$#D',$name));
    }

    private function validVersion(string $version): bool
    {
        return strlen($version)<=160 && (bool)preg_match(
            '#^(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)\\.(0|[1-9][0-9]*)(?:-[0-9A-Za-z.-]+)?(?:\\+[0-9A-Za-z.-]+)?$#D',
            $version
        );
    }

    private function validStrongIntegrity(string $integrity): bool
    {
        $found=false;
        foreach (preg_split('/\\s+/',trim($integrity)) ?: [] as $token) {
            if (!preg_match('/^(sha256|sha384|sha512)-([A-Za-z0-9+\\/]+={0,2})$/D',$token,$match)) {
                return false;
            }
            $raw=base64_decode($match[2],true);
            $length=['sha256'=>32,'sha384'=>48,'sha512'=>64][$match[1]];
            if ($raw===false || strlen($raw)!==$length) {
                return false;
            }
            $found=true;
        }
        return $found;
    }
}
