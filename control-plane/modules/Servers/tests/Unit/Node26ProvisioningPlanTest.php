<?php

use Forest\Fleet\Infrastructure\ProtocolSchemas;
use Forest\Servers\Contracts\ServerType;
use Forest\Servers\Domain\Models\Server;
use Forest\Servers\Domain\Stack\Stack;
use Forest\Servers\Infrastructure\ProvisioningPlanBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function node26_provision_plan(?Stack $stack = null, array $attributes = []): array
{
    $server = Server::factory()->type(ServerType::App)->create([
        'name' => 'node-26',
        'arch' => 'amd64',
        'stack' => $stack ?? new Stack('frankenphp', ['8.4'], '8.4', '26'),
        ...$attributes,
    ]);

    return app(ProvisioningPlanBuilder::class)->build($server->refresh());
}

function node26_schema_errors(array $plan): array
{
    return app(ProtocolSchemas::class)->validateCommand('provision.apply', ProtocolSchemas::toJson($plan));
}

it('plans Node 26 with verified checksums, isolated npm/Corepack pins and libatomic1', function () {
    $plan = node26_provision_plan();
    $node = $plan['runtimes']['node'];
    $version = (string) config('servers.node_versions.26');

    expect($version)->toBe('26.15.1')
        ->and($node['versions'])->toBe([$version])
        ->and($node['default'])->toBe($version)
        ->and($node['sha256'][$version])->toBe([
            'amd64' => '1866b4e5a0116e006cdffd40c32980429760613406df18fa5e8900efd0a662cd',
            'arm64' => '445cbe20f8dd106dabd470c81bcb0f7758684dac81dc2b68dffcb8af6de927b5',
        ])
        ->and($node['toolchains'][$version])->toBe([
            'npm_version' => '12.2.3',
            'npm_sha256' => 'fa0711dd513fa1386bbad3962a292cb813461cb57dedf07d6eb7efe76dffe897',
            'npm_integrity' => 'sha512-ovmNRRe76Jvcp1E6iOePQ6H9Zr4XMOrqgfaeGNhtRvP3XSl2Lo/a9C1N5/jRlLLrsqCem/omgGdZHpZ5a6yn1Q==',
            'corepack_version' => '0.37.0',
            'corepack_sha256' => '6d6d915f2ff791d251248003ba839842735be525adec278f7058755c51f5ef60',
            'corepack_integrity' => 'sha512-UUwGVbTx7z3torUdJiXulXyhbU5T1KCpXamE5ol0COoO17+brpf26jy5ehZvG0Lo4tj2KRI1/c7oQkhYGWrTiw==',
        ])
        ->and($plan['apt']['packages'])->toContain('libatomic1')
        ->and(node26_schema_errors($plan))->toBe([]);
});

it('keeps the existing 22/24 plans unchanged (no toolchain fields, no libatomic1)', function () {
    $plan = node26_provision_plan(new Stack('frankenphp', ['8.4'], '8.4', '22'));

    expect($plan['runtimes']['node'])->toBe(['versions' => [config('servers.node_versions.22')], 'default' => config('servers.node_versions.22')])
        ->and($plan['apt']['packages'])->not->toContain('libatomic1')
        ->and(node26_schema_errors($plan))->toBe([]);
});

it('points the Node 26 plan at configured mirrors', function () {
    config([
        'servers.mirrors.node' => 'https://mirror.example.test/nodejs/',
        'servers.mirrors.npm' => 'https://mirror.example.test/npm/',
        'servers.mirrors.corepack' => 'https://mirror.example.test/corepack/',
    ]);

    $plan = node26_provision_plan();
    $toolchain = $plan['runtimes']['node']['toolchains']['26.15.1'];

    expect($plan['runtimes']['node']['mirror'])->toBe('https://mirror.example.test/nodejs')
        ->and($toolchain['npm_mirror'])->toBe('https://mirror.example.test/npm')
        ->and($toolchain['corepack_mirror'])->toBe('https://mirror.example.test/corepack')
        ->and(node26_schema_errors($plan))->toBe([]);
});
