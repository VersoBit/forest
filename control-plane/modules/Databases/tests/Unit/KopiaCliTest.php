<?php

use Forest\Databases\Domain\Enums\StorageDriver;
use Forest\Databases\Domain\Models\KopiaRepository;
use Forest\Databases\Domain\Models\StorageProvider;
use Forest\Databases\Infrastructure\Kopia\KopiaCli;
use Forest\Databases\Infrastructure\Kopia\KopiaEndpoint;
use Forest\Kernel\Network\EndpointGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

function fakeKopiaEnv(): array
{
    $dir = rtrim(sys_get_temp_dir(), '/').'/kopia-cli-test-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    $log = "{$dir}/calls.jsonl";
    $script = "{$dir}/fake-kopia";

    $php = <<<'PHP'
#!/usr/bin/env php
<?php
$args = array_slice($argv, 1);
$log = __DIR__.'/calls.jsonl';
$record = [
    'args' => $args,
    'env' => [
        'AWS_ACCESS_KEY_ID' => getenv('AWS_ACCESS_KEY_ID') ?: null,
        'AWS_SECRET_ACCESS_KEY' => getenv('AWS_SECRET_ACCESS_KEY') ?: null,
        'KOPIA_PASSWORD' => getenv('KOPIA_PASSWORD') ?: null,
        'KOPIA_CHECK_FOR_UPDATES' => getenv('KOPIA_CHECK_FOR_UPDATES') ?: null,
    ],
];
file_put_contents($log, json_encode($record)."\n", FILE_APPEND);

$modeFile = __DIR__.'/mode';
$mode = is_file($modeFile) ? trim((string) file_get_contents($modeFile)) : 'ok';
$cmd = $args[0] ?? '';
$sub = $args[1] ?? '';

if ($mode === 'secret_fail') {
    fwrite(STDERR, 'failed with pass='.getenv('KOPIA_PASSWORD').' key='.getenv('AWS_ACCESS_KEY_ID').' sec='.getenv('AWS_SECRET_ACCESS_KEY'));
    exit(1);
}

if ($cmd === 'repository' && $sub === 'connect' && $mode === 'missing_once') {
    $marker = dirname($log).'/connected-once';
    if (! is_file($marker)) {
        file_put_contents($marker, '1');
        fwrite(STDERR, 'ERROR repository not found in storage');
        exit(1);
    }
}

if ($cmd === 'repository' && $sub === 'status') {
    echo json_encode(['uniqueIDHex' => 'deadbeef0123456789abcdef']);
    exit(0);
}

if ($cmd === 'show') {
    $target = $args[1] ?? '';
    if ($target === 'root123') {
        echo json_encode([
            'stream' => 'kopia:directory',
            'entries' => [
                ['name' => 'zebra.txt', 'type' => 'f', 'size' => 12, 'mtime' => '2026-12-23T01:00:00Z', 'obj' => 'obj_z'],
                ['name' => 'uploads', 'type' => 'd', 'size' => 0, 'mtime' => '2026-12-23T02:00:00Z', 'obj' => 'dir_uploads'],
                ['name' => 'link', 'type' => 's', 'size' => 4, 'mtime' => '2026-12-23T02:00:00Z', 'obj' => 'obj_l'],
            ],
            'summary' => ['size' => 16, 'files' => 1, 'dirs' => 1],
        ]);
        exit(0);
    }
    if ($target === 'dir_uploads') {
        echo json_encode([
            'stream' => 'kopia:directory',
            'entries' => [
                ['name' => 'logo.png', 'type' => 'f', 'size' => 4096, 'mtime' => '2026-12-23T03:00:00Z', 'obj' => 'obj_logo'],
            ],
            'summary' => ['size' => 4096, 'files' => 1, 'dirs' => 0],
        ]);
        exit(0);
    }
    fwrite(STDERR, 'object not found');
    exit(1);
}

exit(0);
PHP;

    file_put_contents($script, $php);
    chmod($script, 0755);

    config()->set('databases.kopia.binary', $script);
    app()->instance(EndpointGuard::class, new EndpointGuard(fn () => ['93.184.216.34']));

    return ['dir' => $dir, 'log' => $log, 'mode' => "{$dir}/mode"];
}

function readKopiaCalls(string $log): array
{
    if (! is_file($log)) {
        return [];
    }

    return array_values(array_filter(array_map(
        fn (string $line) => json_decode($line, true),
        file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [],
    )));
}

function makeCliModels(bool $objectLock = true): array
{
    $provider = new StorageProvider;
    $provider->id = '01h0000000000000000000002';
    $provider->fill([
        'organization_id' => '01h0000000000000000000001',
        'name' => 'S3',
        'driver' => StorageDriver::S3,
        'endpoint' => 'https://s3.eu-central-1.amazonaws.com',
        'region' => 'eu-central-1',
        'bucket' => 'forest-backups',
        'prefix' => 'acme',
        'access_key_id' => 'AKIA_TEST_KEY_123456',
        'secret_access_key' => 'SECRET_TEST_KEY_abcdef',
    ]);

    $repo = new KopiaRepository;
    $repo->id = '01h0000000000000000000003';
    $repo->fill([
        'organization_id' => '01h0000000000000000000001',
        'storage_provider_id' => $provider->id,
        'prefix' => 'kopia',
        'compression' => 'zstd',
        'object_lock_enabled' => $objectLock,
        'object_lock_days' => 30,
        'retention_hourly' => 24,
        'retention_daily' => 14,
        'retention_weekly' => 4,
        'retention_monthly' => 6,
        'retention_annual' => 0,
        'repository_password' => str_repeat('p', 64),
    ]);
    $repo->setRelation('storageProvider', $provider);

    return [$repo, $provider];
}

it('creates a missing repo with Object Lock, sets policy and maintenance owner, and never leaks secrets in CLI args', function () {
    $env = fakeKopiaEnv();
    file_put_contents($env['mode'], 'missing_once');
    [$repo, $provider] = makeCliModels(objectLock: true);

    try {
        $id = (new KopiaCli)->initializeOrConnect($repo, $provider);
        $calls = readKopiaCalls($env['log']);

        expect($id)->toBe('deadbeef0123456789abcdef')
            ->and(count($calls))->toBe(5);

        $createArgs = $calls[1]['args'];
        expect(array_slice($createArgs, 0, 3))->toBe(['repository', 'create', 's3'])
            ->and($createArgs)->toContain('--retention-mode', 'COMPLIANCE', '--retention-period', '720h', '--no-persist-credentials');

        $policyArgs = $calls[2]['args'];
        expect($policyArgs)->toContain('policy', 'set', '--global', '--compression', 'zstd', '--keep-latest', '1', '--keep-hourly', '24', '--keep-daily', '14');

        $maintArgs = $calls[3]['args'];
        expect($maintArgs)->toContain('maintenance', 'set', '--owner', 'forest@forest-cp', '--extend-object-locks=true');

        foreach ($calls as $call) {
            $joined = implode(' ', $call['args']);
            expect($joined)->not->toContain($provider->access_key_id)
                ->and($joined)->not->toContain($provider->secret_access_key)
                ->and($joined)->not->toContain($repo->repository_password)
                ->and($call['env']['AWS_ACCESS_KEY_ID'])->toBe($provider->access_key_id)
                ->and($call['env']['AWS_SECRET_ACCESS_KEY'])->toBe($provider->secret_access_key)
                ->and($call['env']['KOPIA_PASSWORD'])->toBe($repo->repository_password)
                ->and($call['env']['KOPIA_CHECK_FOR_UPDATES'])->toBe('false');
        }

        $configArgIdx = array_search('--config-file', $calls[0]['args'], true);
        expect($configArgIdx)->not->toBeFalse()
            ->and(file_exists(dirname($calls[0]['args'][$configArgIdx + 1])))->toBeFalse();
    } finally {
        File::deleteDirectory($env['dir']);
    }
});

it('sets --extend-object-locks=false when Object Lock is disabled and runs verify only on full maintenance', function () {
    $env = fakeKopiaEnv();
    [$repo, $provider] = makeCliModels(objectLock: false);

    try {
        $cli = new KopiaCli;
        $cli->applyPolicy($repo, $provider);
        $cli->runMaintenance($repo, $provider, full: false);
        $cli->runMaintenance($repo, $provider, full: true);

        $calls = readKopiaCalls($env['log']);
        $maintSet = $calls[2]['args'];
        expect($maintSet)->toContain('--extend-object-locks=false');

        // Quick maintenance: connect + maintenance run (no --full, no snapshot verify)
        expect($calls[4]['args'])->toContain('maintenance', 'run')
            ->and($calls[4]['args'])->not->toContain('--full');

        // Full maintenance: connect + maintenance run --full + snapshot verify --verify-files-percent=1
        expect($calls[6]['args'])->toContain('maintenance', 'run', '--full')
            ->and($calls[7]['args'])->toContain('snapshot', 'verify', '--verify-files-percent=1');
    } finally {
        File::deleteDirectory($env['dir']);
    }
});

it('browses nested snapshot directories, sorts dirs first, and rejects traversal', function () {
    $env = fakeKopiaEnv();
    [$repo, $provider] = makeCliModels();

    try {
        $cli = new KopiaCli;
        $root = $cli->browse($repo, $provider, 'root123');

        expect($root['path'])->toBe('')
            ->and($root['total'])->toBe(3)
            ->and($root['truncated'])->toBeFalse()
            ->and(array_column($root['entries'], 'name'))->toBe(['uploads', 'link', 'zebra.txt'])
            ->and($root['entries'][0]['type'])->toBe('dir')
            ->and($root['entries'][1]['type'])->toBe('symlink')
            ->and($root['entries'][2]['type'])->toBe('file');

        $sub = $cli->browse($repo, $provider, 'root123', 'uploads');
        expect($sub['path'])->toBe('uploads')
            ->and($sub['entries'])->toHaveCount(1)
            ->and($sub['entries'][0])->toMatchArray(['name' => 'logo.png', 'path' => 'uploads/logo.png', 'type' => 'file', 'size' => 4096]);

        expect(fn () => $cli->browse($repo, $provider, 'root123', '../etc'))->toThrow(RuntimeException::class, 'Invalid snapshot path.');
    } finally {
        File::deleteDirectory($env['dir']);
    }
});

it('masks secrets in CLI error messages and checks private endpoints via EndpointGuard', function () {
    $env = fakeKopiaEnv();
    file_put_contents($env['mode'], 'secret_fail');
    [$repo, $provider] = makeCliModels();

    try {
        $caught = null;
        try {
            (new KopiaCli)->verify($repo, $provider);
        } catch (RuntimeException $e) {
            $caught = $e->getMessage();
        }

        expect($caught)->not->toBeNull()
            ->and($caught)->not->toContain($provider->access_key_id)
            ->and($caught)->not->toContain($provider->secret_access_key)
            ->and($caught)->not->toContain($repo->repository_password)
            ->and($caught)->toContain('***');

        // Private endpoint refused when allow_private_endpoints is false.
        config()->set('databases.allow_private_endpoints', false);
        app()->instance(EndpointGuard::class, new EndpointGuard(fn () => ['10.0.0.5']));
        $private = clone $provider;
        $private->endpoint = 'https://minio.internal';
        expect(fn () => KopiaEndpoint::fromProvider($private))->toThrow(RuntimeException::class);

        // Allowed when explicitly enabled outside managed mode (HTTPS required by EndpointGuard).
        config()->set('databases.allow_private_endpoints', true);
        config()->set('controlplane.managed', false);
        $privateHttps = clone $provider;
        $privateHttps->endpoint = 'https://minio.internal:9000';
        expect(KopiaEndpoint::fromProvider($privateHttps))->toMatchArray([
            'endpoint' => 'minio.internal:9000',
            'disable_tls' => false,
        ]);

        // Un-guarded HTTP endpoint is rejected by EndpointGuard and sets disable_tls when guard is bypassed.
        $privateHttp = clone $provider;
        $privateHttp->endpoint = 'http://minio.internal:9000';
        expect(fn () => KopiaEndpoint::fromProvider($privateHttp))->toThrow(RuntimeException::class, 'https://');
        expect(KopiaEndpoint::fromProvider($privateHttp, guard: false))->toMatchArray([
            'endpoint' => 'minio.internal:9000',
            'disable_tls' => true,
        ]);
    } finally {
        File::deleteDirectory($env['dir']);
    }
});
