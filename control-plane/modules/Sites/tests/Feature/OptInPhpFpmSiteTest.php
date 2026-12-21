<?php

use Forest\Identity\Contracts\Role;
use Forest\Sites\Contracts\SiteRuntime;
use Forest\Sites\Domain\Models\Site;

require_once __DIR__.'/../Support/helpers.php';

beforeEach(function () {
    [$this->user, $this->organization] = actingAsMember(Role::Developer);
});

function opt_in_agent_facts(): array
{
    return [
        'features' => ['runtime.php86'],
        'runtimes' => ['php' => ['8.5', '8.6']],
        'php_available' => ['8.5', '8.6'],
        'frankenphp' => [
            'binary' => '/usr/local/bin/frankenphp', 'version' => '1.13.6', 'php_version' => '8.5.13',
            'versioned' => [['binary' => '/opt/forest/frankenphp/1.14.2/frankenphp', 'version' => '1.14.2', 'php_version' => '8.6.1']],
        ],
    ];
}

it('rejects PHP 8.6 FPM sites on a FrankenPHP-only server while preserving 8.5 FPM', function () {
    $server = sites_server($this->organization->id, ['name' => 'franken-only'], php: ['8.5', '8.6'], phpRuntime: 'frankenphp');
    sites_fake_agent_facts(opt_in_agent_facts());

    $this->post('/sites', sites_input([$server->id], ['runtime' => 'php-fpm', 'php_version' => '8.6', 'name' => 'FPM 86']))->assertSessionHasErrors('server_ids');
    expect(session('errors')->first('server_ids'))->toContain('PHP 8.6 FPM')->toContain('FrankenPHP');
    expect(Site::query()->where('name', 'FPM 86')->exists())->toBeFalse();

    $this->post('/sites', sites_input([$server->id], ['runtime' => 'php-fpm', 'php_version' => '8.5', 'name' => 'FPM 85']))->assertSessionHasNoErrors();
    expect(Site::query()->where('name', 'FPM 85')->firstOrFail()->runtime)->toBe(SiteRuntime::PhpFpm);
});

it('allows PHP 8.6 FPM sites on an FPM server', function () {
    $server = sites_server($this->organization->id, ['name' => 'fpm-86'], php: ['8.5', '8.6'], phpRuntime: 'fpm');
    sites_fake_agent_facts(opt_in_agent_facts());

    $this->post('/sites', sites_input([$server->id], ['runtime' => 'php-fpm', 'php_version' => '8.6', 'name' => 'FPM OK']))->assertSessionHasNoErrors();
    $site = Site::query()->where('name', 'FPM OK')->firstOrFail();

    expect($site->runtime)->toBe(SiteRuntime::PhpFpm)
        ->and($site->php_version)->toBe('8.6');
});
