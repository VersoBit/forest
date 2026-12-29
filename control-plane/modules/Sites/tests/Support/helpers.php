<?php

use Forest\Fleet\Contracts\AgentGateway;
use Forest\Fleet\Contracts\Data\CommandHandle;
use Forest\Servers\Contracts\ServerType;
use Forest\Servers\Domain\Enums\PhpVersionStatus;
use Forest\Servers\Domain\Models\PhpVersion;
use Forest\Servers\Domain\Models\Server;
use Forest\Servers\Domain\Stack\Stack;
use Forest\Sites\Tests\Support\FakeSourceControlGateway;
use Forest\SourceControl\Contracts\SourceControlGateway;
use Tests\Support\FakeAgentDirectory;
use Tests\Support\FakeAgentGateway;

/**
 * Bind an AgentGateway double that schema-validates every dispatched payload.
 */
function sites_fake_agents(): FakeAgentGateway
{
    return FakeAgentGateway::install();
}

function sites_fake_source_control(): FakeSourceControlGateway
{
    $fake = new FakeSourceControlGateway;
    app()->instance(SourceControlGateway::class, $fake);

    return $fake;
}

/**
 * Memory facts reported by fake agents, keyed by server id.
 *
 * @param  array<string, int>  $memory
 */
function sites_fake_agent_memory(array $memory): void
{
    FakeAgentDirectory::install(array_map(fn (int $bytes) => ['memory_bytes' => $bytes], $memory));
}

/**
 * Agent facts (features, runtimes, frankenphp, php_available) for fake agents; optionally only for given servers.
 */
function sites_fake_agent_facts(array $facts, string ...$serverIds): void
{
    FakeAgentDirectory::install($serverIds === []
        ? ['*' => $facts]
        : array_combine($serverIds, array_fill(0, count($serverIds), $facts)));
}

/**
 * An active site-hosting server with installed PHP versions.
 *
 * @param  list<string>  $php
 * @param  bool  $docker  ignored: every server runs Docker
 */
function sites_server(string $organizationId, array $attributes = [], array $php = ['8.4'], string $phpRuntime = 'frankenphp', bool $docker = false): Server
{
    $server = Server::factory()->create([
        'organization_id' => $organizationId,
        'type' => ServerType::Web,
        'stack' => new Stack($phpRuntime, $php, $php[0] ?? null, '22'),
        'private_ipv4' => '10.0.0.'.random_int(2, 250),
        ...$attributes,
    ]);

    foreach ($php as $index => $version) {
        PhpVersion::query()->create([
            'server_id' => $server->id,
            'version' => $version,
            'status' => PhpVersionStatus::Installed,
            'is_default' => $index === 0,
            'ini' => PhpVersion::DEFAULT_INI,
            'fpm' => PhpVersion::defaultFpm(4 * 1024 ** 3),
        ]);
    }

    return $server;
}

/**
 * Simulate the agent finishing a recorded command.
 *
 * @param  array{handle: CommandHandle}  $command
 */
function sites_finish(array $command, bool $success = true, ?string $error = null, int $exitCode = 0): void
{
    $gateway = app(AgentGateway::class);

    if ($success) {
        $gateway->succeed($command['handle'], null, $exitCode);
    } else {
        $gateway->fail($command['handle'], $error ?? 'boom', $exitCode ?: 1);
    }
}

/**
 * Valid site creation input.
 *
 * @param  list<string>  $serverIds
 * @return array<string, mixed>
 */
function sites_input(array $serverIds, array $overrides = []): array
{
    return array_replace([
        'name' => 'Shop',
        'framework' => 'laravel',
        'runtime' => 'frankenphp',
        'php_version' => '8.4',
        'server_ids' => $serverIds,
    ], $overrides);
}
