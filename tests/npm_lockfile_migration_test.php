<?php

declare(strict_types=1);

use Raasaad\Resilience\NpmLockfileMigrationService;

function npmLockfileMigrationTests(): void
{
    $service = new NpmLockfileMigrationService();
    $integrity = 'sha512-' . base64_encode(str_repeat('a',64)) .
        ' sha384-' . base64_encode(str_repeat('b',48));
    $scopedIntegrity = 'sha512-' . base64_encode(str_repeat('c',64));
    $lockfile = [
        'name'=>'raasaad-test-app',
        'lockfileVersion'=>3,
        'packages'=>[
            ''=>['name'=>'raasaad-test-app','version'=>'1.0.0'],
            'node_modules/lodash'=>[
                'version'=>'4.17.21',
                'resolved'=>'https://registry.npmjs.org/lodash/-/lodash-4.17.21.tgz',
                'integrity'=>$integrity,
                'dev'=>true,
            ],
            'node_modules/@raasaad-test/local-package'=>[
                'version'=>'2.1.0',
                'resolved'=>'https://registry.npmjs.org/@raasaad-test/local-package/-/local-package-2.1.0.tgz',
            ],
            'node_modules/missing-package'=>[
                'version'=>'1.2.3',
                'resolved'=>'https://registry.npmjs.org/missing-package/-/missing-package-1.2.3.tgz',
            ],
            'node_modules/private-package'=>[
                'name'=>'private-package','version'=>'3.0.0',
                'resolved'=>'https://packages.example/private-package-3.0.0.tgz',
            ],
            'node_modules/git-package'=>[
                'name'=>'git-package','version'=>'1.0.0',
                'resolved'=>'git+https://github.com/example/git-package.git#abc123',
            ],
            'node_modules/unresolved-package'=>[
                'name'=>'unresolved-package','version'=>'1.0.0',
            ],
        ],
    ];
    $calls = 0;
    $availability = static function (array $batch) use (&$calls,$integrity,$scopedIntegrity): array {
        $calls++;
        $results = [];
        foreach ($batch as $entry) {
            $available = in_array($entry['name'],['lodash','@raasaad-test/local-package','unresolved-package'],true);
            $results[] = [
                'name'=>$entry['name'],'version'=>$entry['version'],'available'=>$available,
                'reason'=>$available?null:'not_available_locally',
                'tarball'=>$available?'https://cdn.raasaad.ir/npm/'.rawurlencode($entry['name']).'/-/'.rawurlencode($entry['version']).'.tgz':null,
                'integrity'=>$entry['name']==='@raasaad-test/local-package'?$scopedIntegrity:$integrity,
            ];
        }
        return $results;
    };
    $result = $service->migrate($lockfile,$availability,true);
    $migrated = $result['lockfile'];
    $report = $result['report'];
    if ($calls !== 1 || $report['rewrittenPackageEntries'] !== 3 ||
        $report['missing'] !== 1 || $report['externalDependenciesLeftUntouched'] !== 2 ||
        $report['complete'] !== false) {
        throw new RuntimeException('lockfile migration report must distinguish mirrored, missing and external dependencies.');
    }
    if ($migrated['packages']['node_modules/lodash']['resolved'] !==
        'https://cdn.raasaad.ir/npm/lodash/-/4.17.21.tgz' ||
        $migrated['packages']['node_modules/lodash']['integrity'] !== $integrity ||
        $migrated['packages']['node_modules/@raasaad-test/local-package']['resolved'] !==
        'https://cdn.raasaad.ir/npm/%40raasaad-test%2Flocal-package/-/2.1.0.tgz' ||
        $migrated['packages']['node_modules/@raasaad-test/local-package']['integrity'] !== $scopedIntegrity) {
        throw new RuntimeException('lockfile migration must rewrite exact local URLs and preserve/add verified integrity.');
    }
    if ($migrated['packages']['node_modules/private-package']['resolved'] !==
        $lockfile['packages']['node_modules/private-package']['resolved'] ||
        $migrated['packages']['node_modules/git-package']['resolved'] !==
        $lockfile['packages']['node_modules/git-package']['resolved'] ||
        $migrated['packages']['node_modules/missing-package']['resolved'] !==
        $lockfile['packages']['node_modules/missing-package']['resolved']) {
        throw new RuntimeException('private, git and missing dependencies must remain untouched.');
    }

    try {
        $service->migrate(['lockfileVersion'=>1,'dependencies'=>[]],$availability);
        throw new RuntimeException('v1 lockfiles must be rejected explicitly.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='v1 lockfiles must be rejected explicitly.') { throw $e; }
    }

    $unsafe = static fn (array $batch): array => array_map(
        static fn (array $entry): array => [
            'name'=>$entry['name'],'version'=>$entry['version'],'available'=>true,
            'tarball'=>'https://evil.example/npm/pkg/-/1.0.0.tgz',
            'integrity'=>'sha512-'.base64_encode(str_repeat('z',64)),
        ],$batch
    );
    try {
        $service->migrate([
            'lockfileVersion'=>3,
            'packages'=>[''=>[],'node_modules/pkg'=>['version'=>'1.0.0','resolved'=>'https://registry.npmjs.org/pkg/-/pkg-1.0.0.tgz']],
        ],$unsafe);
        throw new RuntimeException('migration planner must reject an untrusted returned tarball host.');
    } catch (RuntimeException $e) {
        if ($e->getMessage()==='migration planner must reject an untrusted returned tarball host.') { throw $e; }
    }
}
