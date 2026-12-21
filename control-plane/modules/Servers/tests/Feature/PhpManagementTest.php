<?php

use Forest\Fleet\Infrastructure\ProtocolSchemas;
use Forest\Identity\Application\Actions\CreateApiToken;
use Forest\Identity\Contracts\Role;
use Forest\Servers\Contracts\ServerStatus;
use Forest\Servers\Contracts\ServerType;
use Forest\Servers\Domain\Enums\PhpVersionStatus;
use Forest\Servers\Domain\Models\Server;
use Forest\Servers\Events\PhpVersionChanged;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/../Support/helpers.php';

beforeEach(function () {
    config(['fleet.ca_path' => sys_get_temp_dir().'/forest-ca-test']);
    [$this->user, $this->organization] = actingAsMember(Role::Developer);

    $this->post('/servers', ['name' => 'web-1', 'type' => 'web', 'provider' => 'custom', 'stack' => ['php' => ['runtime' => 'fpm', 'versions' => ['8.4'], 'default' => '8.4']]]);
    $this->server = Server::query()->firstOrFail();
    $this->agent = servers_enroll_agent($this->server, ['memory_bytes' => 4 * 1024 ** 3]);
    servers_poll($this->agent['headers']);
    servers_finish($this->agent['headers'], $this->server->refresh()->provision_command_id);
    servers_poll($this->agent['headers']); // ssh key syncs
});

function schemaErrorsFor(array $envelope): array
{
    return app(ProtocolSchemas::class)->validateCommand($envelope['type'], ProtocolSchemas::toJson($envelope['payload']));
}

it('installs a PHP version through runtime.php.install', function () {
    Event::fake([PhpVersionChanged::class]);

    $this->post("/servers/{$this->server->id}/php", ['version' => '8.3'])->assertSessionHasNoErrors();

    $php = $this->server->phpVersions()->where('version', '8.3')->firstOrFail();
    expect($php->status)->toBe(PhpVersionStatus::Installing)
        ->and($php->fpm['max_children'])->toBe(38);

    [$envelope] = servers_poll($this->agent['headers']);
    expect($envelope['type'])->toBe('runtime.php.install')
        ->and($envelope['payload'])->toMatchArray(['version' => '8.3', 'fpm' => true, 'cli_default' => false])
        ->and(schemaErrorsFor($envelope))->toBe([]);

    servers_finish($this->agent['headers'], $envelope['id']);

    expect($php->refresh()->status)->toBe(PhpVersionStatus::Installed);
    Event::assertDispatched(PhpVersionChanged::class, fn ($e) => $e->version === '8.3' && $e->change === 'installed');
});

it('marks failed installs and allows retrying', function () {
    $this->post("/servers/{$this->server->id}/php", ['version' => '8.2']);
    [$envelope] = servers_poll($this->agent['headers']);
    servers_finish($this->agent['headers'], $envelope['id'], 100, 'E: Unable to locate package php8.2-fpm');

    $php = $this->server->phpVersions()->where('version', '8.2')->firstOrFail();
    expect($php->status)->toBe(PhpVersionStatus::Failed)
        ->and($php->status_message)->toContain('Unable to locate package');

    $this->post("/servers/{$this->server->id}/php", ['version' => '8.2'])->assertSessionHasNoErrors();
    expect($php->refresh()->status)->toBe(PhpVersionStatus::Installing);
});

it('rejects duplicate and unsupported versions', function () {
    $this->post("/servers/{$this->server->id}/php", ['version' => '8.4'])->assertSessionHasErrors('version');
    $this->post("/servers/{$this->server->id}/php", ['version' => '5.6'])->assertSessionHasErrors('version');
});

it('only offers and installs the PHP versions the server OS has', function () {
    $this->server->forceFill(['os' => 'ubuntu 26.04'])->save();

    $this->get("/servers/{$this->server->id}/php")->assertInertia(fn ($page) => $page->where('phpOptions', ['8.5']));

    $this->post("/servers/{$this->server->id}/php", ['version' => '8.3'])
        ->assertSessionHasErrors(['version' => 'PHP 8.3 cannot be installed on Ubuntu 26.04: it offers PHP 8.5.']);
    expect($this->server->phpVersions()->where('version', '8.3')->exists())->toBeFalse();

    $this->post("/servers/{$this->server->id}/php", ['version' => '8.5'])->assertSessionHasNoErrors();
    expect(servers_poll($this->agent['headers'])[0]['payload']['version'])->toBe('8.5');

    $this->server->forceFill(['os' => 'ubuntu 24.04'])->save();
    $this->get("/servers/{$this->server->id}/php")->assertInertia(fn ($page) => $page->where('phpOptions', ['8.1', '8.2', '8.3']));
});

it('switches the CLI default', function () {
    $this->post("/servers/{$this->server->id}/php", ['version' => '8.3']);
    [$install] = servers_poll($this->agent['headers']);
    servers_finish($this->agent['headers'], $install['id']);

    $this->put("/servers/{$this->server->id}/php/8.3/default")->assertSessionHasNoErrors();

    [$envelope] = servers_poll($this->agent['headers']);
    expect($envelope['payload'])->toMatchArray(['version' => '8.3', 'cli_default' => true])
        ->and(schemaErrorsFor($envelope))->toBe([])
        ->and($this->server->phpVersions()->where('is_default', true)->pluck('version')->all())->toBe(['8.3'])
        ->and($this->server->refresh()->stack->phpDefault)->toBe('8.3');
});

it('updates php.ini through runtime.php.configure and stores FPM defaults', function () {
    $fpm = ['pm' => 'static', 'max_children' => 20, 'start_servers' => 5, 'min_spare_servers' => 2, 'max_spare_servers' => 8, 'max_requests' => 1000];

    $this->put("/servers/{$this->server->id}/php/8.4/settings", [
        'ini' => ['memory_limit' => '1G', 'max_execution_time' => 120, 'opcache.enable' => true],
        'fpm' => $fpm,
    ])->assertSessionHasNoErrors();

    [$envelope] = servers_poll($this->agent['headers']);
    expect($envelope['type'])->toBe('runtime.php.configure')
        ->and($envelope['payload'])->toBe(['version' => '8.4', 'sapi' => 'all', 'ini' => ['memory_limit' => '1G', 'max_execution_time' => 120, 'opcache.enable' => true]])
        ->and(schemaErrorsFor($envelope))->toBe([])
        ->and($this->server->phpVersions()->first()->fpm)->toBe($fpm);

    // FPM-only change does not touch the host.
    $this->put("/servers/{$this->server->id}/php/8.4/settings", ['ini' => ['memory_limit' => '1G', 'max_execution_time' => 120, 'opcache.enable' => true], 'fpm' => [...$fpm, 'max_children' => 30]])->assertSessionHasNoErrors();
    expect(servers_poll($this->agent['headers']))->toBe([]);
});

it('validates php settings', function () {
    $fpm = ['pm' => 'dynamic', 'max_children' => 5, 'start_servers' => 10, 'min_spare_servers' => 1, 'max_spare_servers' => 3, 'max_requests' => 0];
    $this->put("/servers/{$this->server->id}/php/8.4/settings", ['ini' => [], 'fpm' => $fpm])->assertSessionHasErrors('fpm.start_servers');
    $this->put("/servers/{$this->server->id}/php/8.4/settings", ['ini' => ['Bad Key!' => '1'], 'fpm' => [...$fpm, 'start_servers' => 2]])->assertSessionHasErrors('ini');
});

it('removes a PHP version by converging the plan without it', function () {
    Event::fake([PhpVersionChanged::class]);
    $this->post("/servers/{$this->server->id}/php", ['version' => '8.3']);
    [$install] = servers_poll($this->agent['headers']);
    servers_finish($this->agent['headers'], $install['id']);

    $this->delete("/servers/{$this->server->id}/php/8.4")->assertSessionHasErrors('version'); // default

    $this->delete("/servers/{$this->server->id}/php/8.3")->assertSessionHasNoErrors();
    [$envelope] = servers_poll($this->agent['headers']);

    expect($envelope['type'])->toBe('provision.apply')
        ->and($envelope['payload']['runtimes']['php']['versions'])->toBe(['8.4'])
        ->and($this->server->refresh()->status->value)->toBe('active');

    servers_finish($this->agent['headers'], $envelope['id']);

    expect($this->server->phpVersions()->pluck('version')->all())->toBe(['8.4'])
        ->and($this->server->refresh()->status->value)->toBe('active');
    Event::assertDispatched(PhpVersionChanged::class, fn ($e) => $e->version === '8.3' && $e->change === 'removed');
});

it('installs opt-in PHP 8.6 with versioned FrankenPHP on a capable Ubuntu 26.04 agent', function () {
    Event::fake([PhpVersionChanged::class]);
    $this->post('/servers', ['name' => 'web-86', 'type' => 'web', 'provider' => 'custom', 'stack' => ['php' => ['runtime' => 'frankenphp', 'versions' => ['8.5'], 'default' => '8.5']]]);
    $server = Server::query()->where('name', 'web-86')->firstOrFail();
    $agent = servers_enroll_agent($server, [
        'os' => ['id' => 'ubuntu', 'version' => '26.04'],
        'arch' => 'amd64',
        'features' => ['runtime.php86'],
        'runtimes' => ['php' => ['8.5']],
        'php_available' => ['8.5', '8.6'],
    ]);
    servers_poll($agent['headers']);
    servers_finish($agent['headers'], $server->refresh()->provision_command_id);

    $this->get("/servers/{$server->id}/php")->assertInertia(fn ($page) => $page->where('phpOptions', ['8.6']));

    $this->post("/servers/{$server->id}/php", ['version' => '8.6'])->assertSessionHasNoErrors();
    $envelopes = collect(servers_poll($agent['headers']))->where('type', 'runtime.php.install')->values();
    expect($envelopes)->toHaveCount(1);
    $envelope = $envelopes[0];
    expect($envelope['payload'])->toMatchArray(['version' => '8.6', 'fpm' => false, 'cli_default' => false])
        ->and($envelope['payload']['frankenphp'])->toHaveKeys(['version', 'sha256', 'ini'])
        ->and($envelope['payload']['frankenphp']['version'])->toBe('1.14.2')
        ->and($envelope['payload']['frankenphp']['sha256'])->toBe('24a55149b01b14d6f08d547e765696d5db0cd0091a3db5acfd6c334b31dad540')
        ->and($envelope['payload']['frankenphp']['ini']['memory_limit'])->toBe('512M')
        ->and(schemaErrorsFor($envelope))->toBe([]);

    servers_finish($agent['headers'], $envelope['id']);
    expect($server->phpVersions()->where('version', '8.6')->value('status'))->toBe(PhpVersionStatus::Installed);
});

it('omits FrankenPHP from PHP 8.6 installs on PHP-FPM servers and includes FPM only there', function () {
    $this->post('/servers', ['name' => 'fpm-86', 'type' => 'web', 'provider' => 'custom', 'stack' => ['php' => ['runtime' => 'fpm', 'versions' => ['8.4'], 'default' => '8.4']]]);
    $server = Server::query()->where('name', 'fpm-86')->firstOrFail();
    $agent = servers_enroll_agent($server, [
        'os' => ['id' => 'ubuntu', 'version' => '26.04'],
        'features' => ['runtime.php86'],
        'runtimes' => ['php' => ['8.5']],
        'php_available' => ['8.5', '8.6'],
    ]);
    servers_poll($agent['headers']);
    servers_finish($agent['headers'], $server->refresh()->provision_command_id);

    $this->post("/servers/{$server->id}/php", ['version' => '8.6'])->assertSessionHasNoErrors();
    $envelope = collect(servers_poll($agent['headers']))->firstWhere('type', 'runtime.php.install');
    expect($envelope['payload'])->toMatchArray(['version' => '8.6', 'fpm' => true])
        ->and($envelope['payload'])->not->toHaveKey('frankenphp')
        ->and(schemaErrorsFor($envelope))->toBe([]);
});

it('rejects PHP 8.6 on incapable agents and where packages are unavailable', function () {
    $this->post('/servers', ['name' => 'old-86', 'type' => 'web', 'provider' => 'custom', 'stack' => ['php' => ['runtime' => 'frankenphp', 'versions' => ['8.4'], 'default' => '8.4']]]);
    $server = Server::query()->where('name', 'old-86')->firstOrFail();
    $agent = servers_enroll_agent($server, ['os' => ['id' => 'ubuntu', 'version' => '26.04']]);
    servers_poll($agent['headers']);
    servers_finish($agent['headers'], $server->refresh()->provision_command_id);

    $this->post("/servers/{$server->id}/php", ['version' => '8.6'])
        ->assertSessionHasErrors(['version' => 'PHP 8.6 needs a newer Forest agent (opt-in PHP 8.6 support such as the Sury repository and versioned FrankenPHP); update the agent first.']);
    expect(collect(servers_poll($agent['headers']))->where('type', 'runtime.php.install'))->toHaveCount(0);

    // A capable agent on a release with neither reported packages nor a repository it can configure fails closed.
    $this->postJson('/agent/v1/heartbeat', fleet_heartbeat(['facts' => fleet_facts([
        'os' => ['id' => 'debian', 'version' => '12'],
        'features' => ['runtime.php86'],
        'runtimes' => ['php' => ['8.4']],
        'php_available' => ['8.4'],
    ])]), $agent['headers'])->assertNoContent();
    $this->post("/servers/{$server->id}/php", ['version' => '8.6'])
        ->assertSessionHasErrors('version');
    expect(session('errors')->first('version'))->toContain('packages are not available');
    expect($server->phpVersions()->where('version', '8.6')->exists())->toBeFalse();
});

it('refuses PHP management on servers that do not run PHP or are not active', function () {
    $db = Server::factory()->type(ServerType::Database)->create(['organization_id' => $this->organization->id]);
    $this->post("/servers/{$db->id}/php", ['version' => '8.3'])->assertSessionHasErrors('version');

    $pending = Server::factory()->status(ServerStatus::Provisioning)->create(['organization_id' => $this->organization->id]);
    $this->post("/servers/{$pending->id}/php", ['version' => '8.3'])->assertSessionHasErrors('version');
});

it('installs a PHP version over the API', function () {
    $token = fn ($user, array $abilities = ['*']) => app(CreateApiToken::class)($user, $this->organization->id, 'cli', $abilities)->plainTextToken;

    $this->withToken($token($this->user))->postJson("/api/v1/servers/{$this->server->id}/php", ['version' => '8.3'])
        ->assertStatus(202)->assertJsonPath('data.version', '8.3')->assertJsonPath('data.status', 'installing');
    [$envelope] = servers_poll($this->agent['headers']);
    expect($envelope['type'])->toBe('runtime.php.install');

    app('auth')->forgetGuards();
    $this->withToken($token($this->user))->postJson("/api/v1/servers/{$this->server->id}/php", ['version' => '8.3'])->assertStatus(422)->assertJsonValidationErrors(['version']);
    $this->postJson("/api/v1/servers/{$this->server->id}/php", ['version' => '5.6'])->assertStatus(422)->assertJsonValidationErrors(['version']);

    app('auth')->forgetGuards();
    $this->withToken($token($this->user, ['servers.view']))->postJson("/api/v1/servers/{$this->server->id}/php", ['version' => '8.2'])->assertForbidden();

    app('auth')->forgetGuards();
    [$viewer] = memberOf($this->organization, Role::Viewer);
    $this->withToken($token($viewer))->postJson("/api/v1/servers/{$this->server->id}/php", ['version' => '8.2'])->assertForbidden();

    app('auth')->forgetGuards();
    [$outsider, $other] = memberOf();
    $this->withToken(app(CreateApiToken::class)($outsider, $other->id, 'cli', ['*'])->plainTextToken)
        ->postJson("/api/v1/servers/{$this->server->id}/php", ['version' => '8.2'])->assertNotFound();
});
