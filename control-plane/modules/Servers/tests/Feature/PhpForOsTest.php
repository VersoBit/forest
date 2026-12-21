<?php

use Forest\Fleet\Infrastructure\ProtocolSchemas;
use Forest\Identity\Contracts\Role;
use Forest\Servers\Application\PhpVersionsForOs;
use Forest\Servers\Contracts\ServerStatus;
use Forest\Servers\Domain\Enums\PhpVersionStatus;
use Forest\Servers\Domain\Models\Server;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Support/helpers.php';

beforeEach(function () {
    config(['fleet.ca_path' => sys_get_temp_dir().'/forest-ca-test']);
    [$this->user, $this->organization] = actingAsMember(Role::Developer);
});

it('provisions Ubuntu 26.04 with the default stack using the PHP version the OS has', function () {
    // The default stack (FrankenPHP, PHP 8.4) is chosen before the OS is known.
    $this->post('/servers', ['name' => 'web-1', 'type' => 'web', 'provider' => 'custom'])->assertSessionHasNoErrors();
    $server = Server::query()->firstOrFail();
    expect($server->stack->phpVersions)->toBe(['8.4']);

    $agent = servers_enroll_agent($server, ['os' => ['id' => 'ubuntu', 'version' => '26.04']]);
    $server->refresh();

    [$plan] = servers_poll($agent['headers']);
    expect($plan['type'])->toBe('provision.apply')
        ->and($plan['payload']['runtimes']['php'])->toMatchArray(['versions' => ['8.5'], 'default' => '8.5'])
        ->and($server->status)->toBe(ServerStatus::Provisioning)
        ->and($server->status_message)->toBe('Applying provisioning plan. PHP 8.4 is not available on Ubuntu 26.04; installing PHP 8.5 instead.')
        ->and($server->stack->phpVersions)->toBe(['8.5'])
        ->and($server->stack->phpDefault)->toBe('8.5')
        ->and($server->phpVersions()->pluck('version')->all())->toBe(['8.5'])
        ->and($server->defaultPhp()?->version)->toBe('8.5');

    servers_finish($agent['headers'], $plan['id']);
    expect($server->refresh()->phpVersions()->where('status', PhpVersionStatus::Installed)->pluck('version')->all())->toBe(['8.5'])
        ->and($server->status)->toBe(ServerStatus::Active);
});

it('keeps installable versions and only drops the others', function () {
    $this->post('/servers', ['name' => 'web-2', 'type' => 'web', 'provider' => 'custom', 'stack' => ['php' => ['runtime' => 'fpm', 'versions' => ['8.4', '8.5'], 'default' => '8.4']]]);
    $server = Server::query()->firstOrFail();

    $agent = servers_enroll_agent($server, ['os' => ['id' => 'ubuntu', 'version' => '26.04']]);

    [$plan] = servers_poll($agent['headers']);
    expect($plan['payload']['runtimes']['php'])->toMatchArray(['versions' => ['8.5'], 'default' => '8.5'])
        ->and($server->refresh()->status_message)->toBe('Applying provisioning plan. PHP 8.4 is not available on Ubuntu 26.04; left out of the plan.')
        ->and($server->stack->phpVersions)->toBe(['8.5']);
});

it('changes nothing on releases without restrictions', function () {
    $this->post('/servers', ['name' => 'web-3', 'type' => 'web', 'provider' => 'custom']);
    $server = Server::query()->firstOrFail();

    $agent = servers_enroll_agent($server);

    [$plan] = servers_poll($agent['headers']);
    expect($plan['payload']['runtimes']['php']['versions'])->toBe(['8.4'])
        ->and($server->refresh()->status_message)->toBe('Applying provisioning plan.');
});

it('keeps PHP 8.5 as the implicit replacement on Ubuntu 26.04 when PHP 8.6 is opt-in', function () {
    $this->post('/servers', ['name' => 'web-4', 'type' => 'web', 'provider' => 'custom', 'stack' => ['php' => ['runtime' => 'frankenphp', 'versions' => ['8.4'], 'default' => '8.4']]]);
    $server = Server::query()->firstOrFail();

    $agent = servers_enroll_agent($server, [
        'os' => ['id' => 'ubuntu', 'version' => '26.04'],
        'features' => ['runtime.php86'],
        'runtimes' => ['php' => ['8.5']],
        'php_available' => ['8.5', '8.6'],
    ]);

    [$plan] = servers_poll($agent['headers']);
    expect($plan['payload']['runtimes']['php'])->toMatchArray(['versions' => ['8.5'], 'default' => '8.5'])
        ->and($server->refresh()->status_message)->toBe('Applying provisioning plan. PHP 8.4 is not available on Ubuntu 26.04; installing PHP 8.5 instead.')
        ->and($server->stack->phpVersions)->toBe(['8.5']);
});

it('plans opt-in PHP 8.6 with its versioned isolated FrankenPHP executable while keeping the PHP 8.5 default', function () {
    $this->post('/servers', ['name' => 'web-86', 'type' => 'web', 'provider' => 'custom', 'stack' => ['php' => ['runtime' => 'frankenphp', 'versions' => ['8.5', '8.6'], 'default' => '8.5']]]);
    $server = Server::query()->firstOrFail();

    $agent = servers_enroll_agent($server, [
        'os' => ['id' => 'ubuntu', 'version' => '26.04'],
        'arch' => 'amd64',
        'features' => ['runtime.php86'],
        'runtimes' => ['php' => ['8.5']],
        'php_available' => ['8.5', '8.6'],
    ]);

    [$plan] = servers_poll($agent['headers']);
    expect($plan['type'])->toBe('provision.apply')
        ->and($plan['payload']['runtimes']['php'])->toMatchArray(['versions' => ['8.5', '8.6'], 'default' => '8.5', 'fpm' => false])
        ->and($plan['payload']['runtimes']['frankenphp']['version'])->toBe('1.13.6')
        ->and($plan['payload']['runtimes']['frankenphp']['sha256'])->toBe('6fab090e78c2b2da0ba80877113f24d31b831a5ecbeb72ea069dd49f5e5c3174')
        ->and($plan['payload']['runtimes']['frankenphp']['versioned'])->toHaveCount(1)
        ->and($plan['payload']['runtimes']['frankenphp']['versioned'][0]['php_version'])->toBe('8.6')
        ->and($plan['payload']['runtimes']['frankenphp']['versioned'][0]['version'])->toBe('1.14.2')
        ->and($plan['payload']['runtimes']['frankenphp']['versioned'][0]['sha256'])->toBe('24a55149b01b14d6f08d547e765696d5db0cd0091a3db5acfd6c334b31dad540')
        ->and($plan['payload']['runtimes']['frankenphp']['versioned'][0]['ini']['memory_limit'])->toBe('512M')
        ->and($server->stack->phpVersions)->toBe(['8.5', '8.6'])
        ->and($server->stack->phpDefault)->toBe('8.5')
        ->and(app(ProtocolSchemas::class)->validateCommand('provision.apply', ProtocolSchemas::toJson($plan['payload'])))->toBe([]);
});

it('never makes PHP 8.6 the implicit default when a dropped default leaves only opt-in PHP 8.6', function () {
    $this->post('/servers', ['name' => 'web-85', 'type' => 'web', 'provider' => 'custom', 'stack' => ['php' => ['runtime' => 'frankenphp', 'versions' => ['8.4', '8.6'], 'default' => '8.4']]]);
    $server = Server::query()->firstOrFail();

    $agent = servers_enroll_agent($server, [
        'os' => ['id' => 'ubuntu', 'version' => '26.04'],
        'arch' => 'amd64',
        'features' => ['runtime.php86'],
        'runtimes' => ['php' => ['8.5']],
        'php_available' => ['8.5', '8.6'],
    ]);

    [$plan] = servers_poll($agent['headers']);
    expect($plan['payload']['runtimes']['php'])->toMatchArray(['versions' => ['8.5', '8.6'], 'default' => '8.5'])
        ->and($server->refresh()->status_message)->toBe('Applying provisioning plan. PHP 8.4 is not available on Ubuntu 26.04; installing PHP 8.5 instead.')
        ->and($server->stack->phpVersions)->toBe(['8.5', '8.6'])
        ->and($server->stack->phpDefault)->toBe('8.5')
        ->and($server->defaultPhp()?->version)->toBe('8.5')
        ->and(app(ProtocolSchemas::class)->validateCommand('provision.apply', ProtocolSchemas::toJson($plan['payload'])))->toBe([]);
});

it('keeps an explicitly selected PHP 8.6 default', function () {
    $this->post('/servers', ['name' => 'web-86-default', 'type' => 'web', 'provider' => 'custom', 'stack' => ['php' => ['runtime' => 'frankenphp', 'versions' => ['8.6'], 'default' => '8.6']]]);
    $server = Server::query()->firstOrFail();

    $agent = servers_enroll_agent($server, [
        'os' => ['id' => 'ubuntu', 'version' => '26.04'],
        'arch' => 'amd64',
        'features' => ['runtime.php86'],
        'runtimes' => ['php' => ['8.5']],
        'php_available' => ['8.5', '8.6'],
    ]);

    [$plan] = servers_poll($agent['headers']);
    expect($plan['payload']['runtimes']['php'])->toMatchArray(['versions' => ['8.6'], 'default' => '8.6'])
        ->and($server->refresh()->stack->phpDefault)->toBe('8.6')
        ->and($server->defaultPhp()?->version)->toBe('8.6');
});

it('drops opt-in PHP 8.6 when the agent is not capable and fails back to 8.5', function () {
    $this->post('/servers', ['name' => 'old-agent', 'type' => 'web', 'provider' => 'custom', 'stack' => ['php' => ['runtime' => 'frankenphp', 'versions' => ['8.6'], 'default' => '8.6']]]);
    $server = Server::query()->firstOrFail();

    $agent = servers_enroll_agent($server, ['os' => ['id' => 'ubuntu', 'version' => '26.04'], 'runtimes' => ['php' => ['8.5']], 'php_available' => ['8.5']]);
    [$plan] = servers_poll($agent['headers']);

    expect($plan['payload']['runtimes']['php'])->toMatchArray(['versions' => ['8.5'], 'default' => '8.5'])
        ->and($server->refresh()->status_message)->toContain('PHP 8.6 is not available on Ubuntu 26.04')
        ->and($server->stack->phpVersions)->toBe(['8.5']);
});

it('requires an agent upgrade before reprovisioning when opt-in PHP 8.6 is already installed on a downgraded agent', function () {
    $this->post('/servers', ['name' => 'web-86-installed', 'type' => 'web', 'provider' => 'custom', 'stack' => ['php' => ['runtime' => 'frankenphp', 'versions' => ['8.5', '8.6'], 'default' => '8.5']]])->assertSessionHasNoErrors();
    $server = Server::query()->where('name', 'web-86-installed')->firstOrFail();
    $agent = servers_enroll_agent($server, [
        'os' => ['id' => 'ubuntu', 'version' => '26.04'],
        'arch' => 'amd64',
        'features' => ['runtime.php86'],
        'runtimes' => ['php' => ['8.5']],
        'php_available' => ['8.5', '8.6'],
    ]);
    [$plan] = servers_poll($agent['headers']);
    expect($plan['type'])->toBe('provision.apply');
    servers_finish($agent['headers'], $plan['id']);
    servers_poll($agent['headers']); // SSH key syncs
    $server->refresh();

    $row = $server->phpVersions()->where('version', '8.6')->firstOrFail();
    $before = $row->only(['version', 'status', 'is_default', 'ini', 'fpm']);
    expect($server->status)->toBe(ServerStatus::Active)
        ->and($row->status)->toBe(PhpVersionStatus::Installed);

    // Downgraded agent: still runs the machine check, but no longer reports opt-in PHP 8.6 support.
    $this->postJson('/agent/v1/heartbeat', fleet_heartbeat(['facts' => fleet_facts([
        'os' => ['id' => 'ubuntu', 'version' => '26.04'],
        'arch' => 'amd64',
        'features' => ['provision.v2'],
        'runtimes' => ['php' => ['8.5']],
        'php_available' => ['8.5'],
    ])]), $agent['headers'])->assertNoContent();

    $this->post("/servers/{$server->id}/reprovision")->assertSessionHasErrors(['server']);
    $message = (string) session('errors')->first('server');
    expect($message)->toContain('PHP 8.6')->and($message)->toContain('upgrade the agent');
    expect(servers_poll($agent['headers']))->toBe([]);

    $server->refresh();
    expect($server->status)->toBe(ServerStatus::Active)
        ->and($server->stack->phpVersions)->toBe(['8.5', '8.6'])
        ->and($server->stack->phpDefault)->toBe('8.5')
        ->and($server->phpVersions()->where('version', '8.6')->firstOrFail()->only(['version', 'status', 'is_default', 'ini', 'fpm']))->toBe($before);

    expect(fn () => app(PhpVersionsForOs::class)->fit($server))
        ->toThrow(ValidationException::class, 'upgrade the agent');
    expect($server->phpVersions()->where('version', '8.6')->firstOrFail()->only(['version', 'status', 'is_default', 'ini', 'fpm']))->toBe($before);
});
