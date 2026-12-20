<?php

use Forest\Fleet\Infrastructure\ProtocolSchemas;
use Forest\Identity\Application\Actions\CreateApiToken;
use Forest\Identity\Contracts\Role;
use Forest\Servers\Contracts\ServerStatus;
use Forest\Servers\Domain\Models\Server;

require_once __DIR__.'/../Support/helpers.php';

beforeEach(function () {
    config(['fleet.ca_path' => sys_get_temp_dir().'/forest-ca-test']);
    [$this->user, $this->organization] = actingAsMember(Role::Developer);
    $this->token = fn (array $abilities = ['*']) => app(CreateApiToken::class)($this->user, $this->organization->id, 'cli', $abilities)->plainTextToken;
});

function node26_bare_server(object $test, string $name, array $stack = ['php' => null, 'node' => null]): Server
{
    $test->post('/servers', ['name' => $name, 'type' => 'app', 'provider' => 'custom', 'stack' => $stack])->assertSessionHasNoErrors();

    return Server::query()->where('name', $name)->firstOrFail();
}

it('refuses Node 26 on an agent that does not report runtime.node26', function () {
    $server = node26_bare_server($this, 'old-agent');
    $agent = servers_enroll_agent($server, ['memory_bytes' => 4 * 1024 ** 3]);
    [$envelope] = servers_poll($agent['headers']);
    servers_finish($agent['headers'], $envelope['id']);
    servers_poll($agent['headers']);
    expect($server->refresh()->status)->toBe(ServerStatus::Active);

    $response = $this->withToken(($this->token)())->postJson("/api/v1/servers/{$server->id}/stack", ['node' => '26'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['stack.node']);
    expect($response->json('errors')['stack.node'][0])->toContain('too old')
        ->and($server->refresh()->stack->node)->toBeNull();
});

it('provisions Node 26 with checksums, toolchains and libatomic1 for agents with runtime.node26', function () {
    $server = node26_bare_server($this, 'new-agent', ['php' => null, 'node' => '26']);
    $agent = servers_enroll_agent($server, ['memory_bytes' => 4 * 1024 ** 3, 'features' => ['runtime.node26']]);

    [$envelope] = servers_poll($agent['headers']);
    expect($envelope['type'])->toBe('provision.apply');

    $node = $envelope['payload']['runtimes']['node'];
    $version = (string) config('servers.node_versions.26');
    expect($node['versions'])->toBe([$version])
        ->and($node['default'])->toBe($version)
        ->and($node['sha256'][$version]['amd64'])->toBe('1866b4e5a0116e006cdffd40c32980429760613406df18fa5e8900efd0a662cd')
        ->and($node['toolchains'][$version]['npm_version'])->toBe('12.2.3')
        ->and($node['toolchains'][$version]['corepack_version'])->toBe('0.37.0')
        ->and($envelope['payload']['apt']['packages'])->toContain('libatomic1')
        ->and(app(ProtocolSchemas::class)->validateCommand('provision.apply', ProtocolSchemas::toJson($envelope['payload'])))->toBe([]);
});
