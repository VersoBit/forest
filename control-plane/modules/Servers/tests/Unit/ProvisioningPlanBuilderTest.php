<?php

use Forest\Fleet\Infrastructure\ProtocolSchemas;
use Forest\Servers\Contracts\ServerType;
use Forest\Servers\Domain\Enums\PhpVersionStatus;
use Forest\Servers\Domain\Models\PhpVersion;
use Forest\Servers\Domain\Models\Server;
use Forest\Servers\Domain\Stack\Stack;
use Forest\Servers\Infrastructure\ProvisioningPlanBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function planFor(ServerType $type, ?Stack $stack = null, array $attributes = []): array
{
    $server = Server::factory()->type($type)->create(['name' => 'Web 01', ...$attributes, ...($stack ? ['stack' => $stack] : [])]);

    foreach ($server->stack->phpVersions as $version) {
        $server->phpVersions()->create([
            'version' => $version,
            'status' => PhpVersionStatus::Installing,
            'is_default' => $version === $server->stack->phpDefault,
            'ini' => PhpVersion::DEFAULT_INI,
            'fpm' => PhpVersion::defaultFpm(null),
        ]);
    }

    return app(ProvisioningPlanBuilder::class)->build($server->refresh());
}

function provisionSchemaErrors(array $plan): array
{
    return app(ProtocolSchemas::class)->validateCommand('provision.apply', ProtocolSchemas::toJson($plan));
}

it('produces a provision.apply payload valid against the contract for every server type', function (ServerType $type) {
    expect(provisionSchemaErrors(planFor($type)))->toBe([]);
})->with(ServerType::cases());

it('builds an all-in-one app server plan', function () {
    $plan = planFor(ServerType::App, attributes: ['memory_bytes' => 4 * 1024 ** 3, 'timezone' => 'Europe/Amsterdam', 'ssh_port' => 2222]);

    expect($plan['hostname'])->toBe('web-01')
        ->and($plan['timezone'])->toBe('Europe/Amsterdam')
        ->and($plan['swap_mb'])->toBe(4096)
        ->and($plan['apt']['packages'])->toContain('git', 'fail2ban')->not->toContain('docker.io')
        ->and($plan['apt']['packages'])->not->toContain('postgresql', 'redis-server')
        ->and($plan['runtimes']['php'])->toMatchArray(['versions' => ['8.4'], 'default' => '8.4', 'fpm' => false])
        ->and($plan['runtimes']['php']['extensions'])->toContain('mbstring', 'pgsql', 'redis')
        ->and($plan['runtimes']['frankenphp']['version'])->toBe(config('servers.frankenphp.version'))
        ->and($plan['runtimes']['node'])->toBe(['versions' => [config('servers.node_versions.22')], 'default' => config('servers.node_versions.22')])
        ->and($plan['runtimes']['caddy'])->toBe(['enabled' => false])
        ->and(array_column($plan['services'], 'name'))->toBe(['fail2ban', 'docker'])
        ->and($plan['docker'])->toBe(['live_restore' => true, 'min_version' => '28'])
        ->and($plan['users'][0])->toMatchArray(['name' => 'forest', 'groups' => ['www-data'], 'sudo' => 'none'])
        ->and($plan['ssh'])->toBe(['port' => 2222, 'permit_root_login' => 'prohibit-password', 'password_authentication' => false])
        ->and($plan['unattended_upgrades']['enabled'])->toBeTrue();
});

it('uses php-fpm + Caddy for the FPM runtime with multiple PHP versions', function () {
    $plan = planFor(ServerType::Web, new Stack('fpm', ['8.4', '8.2', '8.3'], '8.3', null));

    expect($plan['runtimes']['php'])->toMatchArray(['versions' => ['8.2', '8.3', '8.4'], 'default' => '8.3', 'fpm' => true])
        ->and($plan['runtimes'])->not->toHaveKey('frankenphp')
        ->and($plan['runtimes'])->not->toHaveKey('node')
        ->and($plan['runtimes']['caddy'])->toBe(['enabled' => true])
        ->and(provisionSchemaErrors($plan))->toBe([]);
});

it('gives every server Docker with live-restore and no database or cache engine', function (ServerType $type) {
    $plan = planFor($type);

    // Docker comes from Docker's repository through the agent's docker step, never from apt's package list.
    expect($plan['apt']['packages'])->not->toContain('docker.io', 'docker-ce', 'docker-compose-v2', 'docker-buildx')
        ->and($plan['apt']['packages'])->not->toContain('postgresql', 'postgresql-contrib', 'mysql-server', 'mariadb-server', 'redis-server', 'valkey-server')
        ->and(array_column($plan['services'], 'name'))->toBe(['fail2ban', 'docker'])
        ->and($plan['docker'])->toBe(['live_restore' => true, 'min_version' => '28'])
        ->and($plan['users'][0]['groups'])->toBe(['www-data'])
        // No site user ever gets the Docker socket (root on the server).
        ->and(collect($plan['users'])->pluck('groups')->flatten()->all())->not->toContain('docker');
})->with(ServerType::cases());

it('provisions dedicated servers with only their runtimes', function () {
    $db = planFor(ServerType::Database);
    $lb = planFor(ServerType::LoadBalancer);
    $builder = planFor(ServerType::Builder);

    expect($db)->not->toHaveKey('runtimes')
        ->and($lb['runtimes'])->toBe(['caddy' => ['enabled' => true]])
        ->and($builder['runtimes'])->toHaveKey('node')->not->toHaveKey('php');
});

it('excludes PHP versions being removed and includes ones being installed', function () {
    $server = Server::factory()->type(ServerType::Web)->create(['stack' => new Stack('frankenphp', ['8.3', '8.4'], '8.4')]);
    $server->phpVersions()->create(['version' => '8.4', 'status' => PhpVersionStatus::Installed, 'is_default' => true, 'ini' => [], 'fpm' => PhpVersion::defaultFpm(null)]);
    $server->phpVersions()->create(['version' => '8.3', 'status' => PhpVersionStatus::Removing, 'is_default' => false, 'ini' => [], 'fpm' => PhpVersion::defaultFpm(null)]);
    $server->phpVersions()->create(['version' => '8.5', 'status' => PhpVersionStatus::Installing, 'is_default' => false, 'ini' => [], 'fpm' => PhpVersion::defaultFpm(null)]);

    $plan = app(ProvisioningPlanBuilder::class)->build($server);

    expect($plan['runtimes']['php']['versions'])->toBe(['8.4', '8.5'])
        ->and($plan['runtimes']['php']['default'])->toBe('8.4');
});

it('derives RFC 1123 hostnames', function (string $name, string $hostname) {
    expect(app(ProvisioningPlanBuilder::class)->hostname($name))->toBe($hostname);
})->with([
    ['Web 01', 'web-01'],
    ['api.prod', 'api-prod'],
    ['--Ünïcode__box--', 'unicode-box'],
    ['___', 'forest-server'],
    [str_repeat('a', 80), str_repeat('a', 63)],
]);

it('sizes swap by memory', function (?int $memory, int $swap) {
    expect(app(ProvisioningPlanBuilder::class)->swapMb($memory))->toBe($swap);
})->with([
    [null, 2048],
    [1024 ** 3, 2048],
    [4 * 1024 ** 3, 4096],
    [32 * 1024 ** 3, 0],
]);

it('points FrankenPHP and Node downloads at configured mirrors', function () {
    config([
        'servers.mirrors.frankenphp' => 'https://mirror.example.test/github/php/frankenphp/releases/download/',
        'servers.mirrors.node' => 'https://mirror.example.test/nodejs',
    ]);

    $plan = planFor(ServerType::App);

    expect($plan['runtimes']['frankenphp']['mirror'])->toBe('https://mirror.example.test/github/php/frankenphp/releases/download')
        ->and($plan['runtimes']['node']['mirror'])->toBe('https://mirror.example.test/nodejs')
        ->and(provisionSchemaErrors($plan))->toBe([]);
});

it('uses the upstream download URLs when no mirror is configured', function () {
    config(['servers.mirrors' => ['frankenphp' => null, 'node' => '']]);

    $plan = planFor(ServerType::App);

    expect($plan['runtimes']['frankenphp'])->not->toHaveKey('mirror')
        ->and($plan['runtimes']['node'])->not->toHaveKey('mirror');
});

it('selects the verified managed FrankenPHP checksum for the server architecture', function (?string $arch, ?string $sum) {
    config(['servers.frankenphp.sha256' => null]);

    $plan = planFor(ServerType::App, attributes: ['arch' => $arch]);

    expect($plan['runtimes']['frankenphp']['version'])->toBe('1.13.6')
        ->and($plan['runtimes']['frankenphp']['sha256'] ?? null)->toBe($sum)
        ->and(provisionSchemaErrors($plan))->toBe([]);
})->with([
    'amd64' => ['amd64', '6fab090e78c2b2da0ba80877113f24d31b831a5ecbeb72ea069dd49f5e5c3174'],
    'x86_64 alias' => ['x86_64', '6fab090e78c2b2da0ba80877113f24d31b831a5ecbeb72ea069dd49f5e5c3174'],
    'x64 alias' => ['x64', '6fab090e78c2b2da0ba80877113f24d31b831a5ecbeb72ea069dd49f5e5c3174'],
    'arm64' => ['arm64', 'b5e7ac2b78cf7ce806051c5c9d85fd757c126cd36e9a17767fcbd4b1c6119803'],
    'aarch64 alias' => ['aarch64', 'b5e7ac2b78cf7ce806051c5c9d85fd757c126cd36e9a17767fcbd4b1c6119803'],
    'unknown arch' => [null, null],
    'unrecognized arch' => ['mips', null],
]);

it('never falls back implicitly to PHP 8.6 as the default on a fresh OS', function () {
    $plan = planFor(
        ServerType::Web,
        new Stack('frankenphp', ['8.4', '8.6'], '8.4', null),
        ['os' => 'ubuntu 26.04', 'arch' => 'amd64'],
    );

    expect($plan['runtimes']['php'])->toMatchArray(['versions' => ['8.5', '8.6'], 'default' => '8.5'])
        ->and(provisionSchemaErrors($plan))->toBe([]);
});

it('keeps an explicitly configured PHP 8.6 default', function () {
    $plan = planFor(
        ServerType::Web,
        new Stack('frankenphp', ['8.6'], '8.6', null),
        ['os' => 'ubuntu 26.04', 'arch' => 'amd64'],
    );

    expect($plan['runtimes']['php'])->toMatchArray(['versions' => ['8.6'], 'default' => '8.6'])
        ->and(provisionSchemaErrors($plan))->toBe([]);
});

it('plans opt-in PHP 8.6 with versioned isolated FrankenPHP while keeping the PHP 8.5 edge binary', function (?string $arch, ?string $edgeSum, ?string $sum) {
    $plan = planFor(ServerType::App, new Stack('frankenphp', ['8.5', '8.6'], '8.5', null), ['arch' => $arch]);

    expect($plan['runtimes']['php'])->toMatchArray(['versions' => ['8.5', '8.6'], 'default' => '8.5', 'fpm' => false])
        ->and($plan['runtimes']['frankenphp']['version'])->toBe('1.13.6')
        ->and($plan['runtimes']['frankenphp']['sha256'] ?? null)->toBe($edgeSum)
        ->and($plan['runtimes']['frankenphp']['versioned'])->toHaveCount(1)
        ->and($plan['runtimes']['frankenphp']['versioned'][0])->toMatchArray([
            'php_version' => '8.6', 'version' => '1.14.2',
            'ini' => PhpVersion::DEFAULT_INI,
        ])
        ->and($plan['runtimes']['frankenphp']['versioned'][0]['sha256'] ?? null)->toBe($sum)
        ->and(provisionSchemaErrors($plan))->toBe([]);
})->with([
    'amd64' => ['amd64', '6fab090e78c2b2da0ba80877113f24d31b831a5ecbeb72ea069dd49f5e5c3174', '24a55149b01b14d6f08d547e765696d5db0cd0091a3db5acfd6c334b31dad540'],
    'arm64' => ['arm64', 'b5e7ac2b78cf7ce806051c5c9d85fd757c126cd36e9a17767fcbd4b1c6119803', '424b9e13461be6e71a6d13851d3859e346c96c0d79d75e4509049ef164c3dd0d'],
    'unknown arch' => [null, null, null],
]);

it('does not add versioned FrankenPHP for FPM servers and keeps 8.6 opt-in', function () {
    $plan = planFor(ServerType::Web, new Stack('fpm', ['8.5', '8.6'], '8.5', null), ['arch' => 'amd64']);

    expect($plan['runtimes']['php'])->toMatchArray(['versions' => ['8.5', '8.6'], 'default' => '8.5', 'fpm' => true])
        ->and($plan['runtimes'])->not->toHaveKey('frankenphp')
        ->and($plan['runtimes']['caddy'])->toBe(['enabled' => true])
        ->and(provisionSchemaErrors($plan))->toBe([]);
});

it('respects explicit FrankenPHP version and checksum overrides', function () {
    config(['servers.frankenphp.sha256' => null, 'servers.frankenphp.version' => '1.13.5']);
    $plan = planFor(ServerType::App, attributes: ['arch' => 'arm64']);

    // A different version never inherits the managed release's checksums.
    expect($plan['runtimes']['frankenphp'])->toMatchArray(['version' => '1.13.5'])->not->toHaveKey('sha256')
        ->and(provisionSchemaErrors($plan))->toBe([]);

    $override = str_repeat('a', 64);
    config(['servers.frankenphp.sha256' => $override]);
    $plan = planFor(ServerType::App, attributes: ['arch' => null]);

    // An explicit checksum wins for any version and even when the panel does not know the architecture.
    expect($plan['runtimes']['frankenphp']['sha256'])->toBe($override)
        ->and(provisionSchemaErrors($plan))->toBe([]);
});
