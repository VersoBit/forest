<?php

use Forest\Identity\Application\Actions\CreateApiToken;
use Forest\Identity\Contracts\Role;
use Forest\Identity\Domain\Models\User;
use Forest\Servers\Application\Actions\CreateServer;
use Forest\Servers\Domain\Models\Server;

require_once __DIR__.'/../../../ControlPlane/tests/Support/helpers.php';

beforeEach(function () {
    config(['fleet.ca_path' => sys_get_temp_dir().'/forest-ca-test', 'app.url' => 'https://panel.forest.test']);
    $this->dir = host_channel();
    [, $this->organization] = memberOf();
    config(['recovery.operator_organization' => $this->organization->id]);
});

afterEach(fn () => exec('rm -rf '.escapeshellarg($this->dir)));

/** @return array<string, string> */
function servers_api_headers(User $user, string $organizationId, array $abilities): array
{
    $token = app(CreateApiToken::class)($user, $organizationId, 'api-test', $abilities)->plainTextToken;

    return ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
}

/** @return array<string, mixed> */
function servers_api_this_machine_input(array $overrides = []): array
{
    return ['name' => 'this-machine', 'type' => 'app', 'provider' => 'custom', 'control_plane_host' => true, ...$overrides];
}

it('rejects control-plane-host creation from a non-operator organization', function () {
    [$owner, $otherOrganization] = memberOf();
    $headers = servers_api_headers($owner, $otherOrganization->id, ['servers.create']);

    $this->postJson('/api/v1/servers', servers_api_this_machine_input(), $headers)->assertForbidden();

    expect(Server::query()->count())->toBe(0)
        ->and(file_exists("{$this->dir}/request.json"))->toBeFalse();
});

it('rejects control-plane-host creation from an operator developer or a token without controlplane.update', function () {
    [$developer] = memberOf($this->organization, Role::Developer);
    $this->postJson('/api/v1/servers', servers_api_this_machine_input(), servers_api_headers($developer, $this->organization->id, ['servers.create']))
        ->assertForbidden();

    // An admin holds controlplane.update, but the token must be granted it too.
    [$admin] = memberOf($this->organization, Role::Admin);
    $this->postJson('/api/v1/servers', servers_api_this_machine_input(['name' => 'again']), servers_api_headers($admin, $this->organization->id, ['servers.create']))
        ->assertForbidden();

    expect(Server::query()->count())->toBe(0)
        ->and(file_exists("{$this->dir}/request.json"))->toBeFalse();
});

it('creates the control plane host from an operator admin token with controlplane.update', function () {
    [$admin] = memberOf($this->organization, Role::Admin);
    $headers = servers_api_headers($admin, $this->organization->id, ['servers.create', 'controlplane.update']);

    $this->postJson('/api/v1/servers', servers_api_this_machine_input(), $headers)
        ->assertCreated()
        ->assertJsonPath('data.control_plane_host', true)
        ->assertJsonPath('data.provider', 'custom');

    $server = Server::query()->where('name', 'this-machine')->sole();
    $request = json_decode((string) file_get_contents("{$this->dir}/request.json"), true);

    expect($server->control_plane_host)->toBeTrue()
        ->and($request)->toMatchArray(['action' => 'local-server', 'requested_by' => $admin->id]);

    // Once per install, like the web form.
    $this->postJson('/api/v1/servers', servers_api_this_machine_input(['name' => 'again']), $headers)->assertForbidden();
    expect(Server::query()->count())->toBe(1);
});

it('leaves normal server creation unaffected for non-operator organizations and developers', function () {
    [$otherOwner, $otherOrganization] = memberOf();
    $this->postJson('/api/v1/servers', ['name' => 'other-normal', 'type' => 'worker', 'provider' => 'custom'], servers_api_headers($otherOwner, $otherOrganization->id, ['servers.create']))
        ->assertCreated()
        ->assertJsonPath('data.control_plane_host', false);

    [$developer] = memberOf($this->organization, Role::Developer);
    $this->postJson('/api/v1/servers', ['name' => 'dev-normal', 'type' => 'worker', 'provider' => 'custom', 'control_plane_host' => false], servers_api_headers($developer, $this->organization->id, ['servers.create']))
        ->assertCreated()
        ->assertJsonPath('data.control_plane_host', false);

    expect(Server::query()->count())->toBe(2)
        ->and(Server::query()->where('control_plane_host', true)->exists())->toBeFalse()
        ->and(file_exists("{$this->dir}/request.json"))->toBeFalse();
});

it('applies the same control-plane-host precondition checks as the web form', function () {
    [$admin] = memberOf($this->organization, Role::Admin);
    $headers = servers_api_headers($admin, $this->organization->id, ['servers.create', 'controlplane.update']);

    // Non-custom provider is refused by CreateServer's validation.
    $this->postJson('/api/v1/servers', servers_api_this_machine_input(['name' => 'hetzner-cp', 'provider' => 'hetzner']), $headers)
        ->assertUnprocessable()
        ->assertJsonPath('errors.control_plane_host.0', 'The control plane\'s machine is a custom server.');

    // localServerAllowed disabled on the host: validation error, nothing created or written.
    $channel = json_decode((string) file_get_contents("{$this->dir}/channel.json"), true);
    file_put_contents("{$this->dir}/channel.json", json_encode([...$channel, 'local_server_allowed' => false]));

    $this->postJson('/api/v1/servers', servers_api_this_machine_input(['name' => 'disabled-cp']), $headers)
        ->assertUnprocessable()
        ->assertJsonPath('errors.control_plane_host.0', CreateServer::RUN_ALLOW);

    // No host channel units: forbidden, as on the web form.
    config(['controlplane.host_channel_dir' => $this->dir.'/missing']);
    $this->postJson('/api/v1/servers', servers_api_this_machine_input(['name' => 'no-channel-cp']), $headers)->assertForbidden();

    expect(Server::query()->count())->toBe(0)
        ->and(file_exists("{$this->dir}/request.json"))->toBeFalse();
});
