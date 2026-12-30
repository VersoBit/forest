<?php

use Forest\Identity\Contracts\Role;
use Forest\Identity\Domain\Models\AuditEntry;
use Forest\Projects\Contracts\ProjectDirectory;
use Forest\Servers\Contracts\ServerType;
use Forest\Sites\Application\SiteRules;
use Forest\Sites\Contracts\BuildMode;
use Forest\Sites\Contracts\SiteDirectory;
use Forest\Sites\Contracts\SiteRuntime;
use Forest\Sites\Contracts\TargetRole;
use Forest\Sites\Contracts\TargetStatus;
use Forest\Sites\Domain\Models\Site;
use Forest\Sites\Events\SiteCreated;
use Forest\SourceControl\Contracts\ProviderType;
use Forest\SourceControl\Contracts\SourceControlGateway;
use Forest\Volumes\Contracts\VolumeMounts;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/../Support/helpers.php';

beforeEach(function () {
    [$this->user, $this->organization] = actingAsMember(Role::Developer);
    $this->agents = sites_fake_agents();
    $this->git = sites_fake_source_control();
    config(['sites.test_domain' => 'forest.test']);
});

it('creates a Laravel site on several servers with a leader, preset defaults and an initial environment', function () {
    Event::fake([SiteCreated::class]);
    $a = sites_server($this->organization->id, ['name' => 'web-1']);
    $b = sites_server($this->organization->id, ['name' => 'web-2']);
    $connection = $this->git->addConnection($this->organization->id);

    $this->post('/sites', sites_input([$a->id, $b->id], [
        'leader_server_id' => $b->id,
        'source_connection_id' => $connection->id,
        'repository' => 'acme/shop',
        'branch' => 'main',
        'push_to_deploy' => true,
    ]))->assertSessionHasNoErrors()->assertRedirect();

    $site = Site::query()->with('targets')->firstOrFail();

    expect($site->slug)->toBe('shop')
        ->and($site->runtime)->toBe(SiteRuntime::FrankenPhp)
        ->and($site->build_mode)->toBe(BuildMode::Native)
        ->and($site->web_directory)->toBe('public')
        ->and($site->unix_user)->toBe('forest')
        ->and($site->laravel->scheduler)->toBeTrue()
        ->and(array_map(fn ($p) => $p->path, app(VolumeMounts::class)->sharedPaths($site->id)))->toBe(['storage', '.env'])
        ->and($site->deploy_script)->toContain('$FOREST_FETCH')->toContain('$FOREST_ACTIVATE')->toContain('artisan migrate --force')
        ->and($site->testDomain())->toBe('shop.forest.test')
        ->and($site->deploy_key_id)->not->toBeNull()
        ->and($this->git->webhooks)->toHaveCount(1)
        ->and($site->targets)->toHaveCount(2)
        ->and($site->leaderTarget()->server_id)->toBe($b->id)
        ->and($site->targets->firstWhere('server_id', $a->id)->role)->toBe(TargetRole::Member)
        // FrankenPHP + shared unix user: nothing to prepare on the servers (Processes then converges the scheduler).
        ->and($site->targets->every(fn ($t) => $t->status === TargetStatus::Ready))->toBeTrue()
        ->and(array_values(array_filter($this->agents->dispatched(), fn ($c) => ! in_array($c['handle']->type, ['proc.apply', 'cron.apply'], true))))->toBe([]);

    $env = app(SiteDirectory::class)->environment($site->id);
    expect($env->version)->toBe(1)
        ->and($env->variables['APP_NAME'])->toBe('Shop')
        ->and($env->variables['APP_KEY'])->toStartWith('base64:')
        ->and($env->variables['APP_URL'])->toBe('https://shop.forest.test');

    Event::assertDispatched(SiteCreated::class, fn (SiteCreated $e) => $e->siteId === $site->id && $e->serverIds === [$a->id, $b->id]);
    expect(AuditEntry::query()->where('action', 'site.created')->exists())->toBeTrue();
});

it('never gives an isolated site a unix user in Forest\'s forest- namespace (Redis / Valkey instance users)', function () {
    $server = sites_server($this->organization->id, php: ['8.4'], phpRuntime: 'fpm');

    foreach (['forest-redis-cache' => 'site-forest-redis-cache' /* forest-* slugs are reserved */, 'Forest' => 'site-forest', 'forestworks' => 's-forestworks'] as $name => $user) {
        $this->post('/sites', sites_input([$server->id], ['runtime' => 'php-fpm', 'php_version' => '8.4', 'isolated' => true, 'name' => $name]))->assertSessionHasNoErrors();
        expect(Site::query()->where('name', $name)->value('unix_user'))->toBe($user);
    }
});

it('keeps isolated site unix usernames within the 32-character Linux limit', function () {
    $server = sites_server($this->organization->id, php: ['8.4'], phpRuntime: 'fpm');
    $name = 'forest'.str_repeat('x', 45);

    $this->post('/sites', sites_input([$server->id], ['runtime' => 'php-fpm', 'php_version' => '8.4', 'isolated' => true, 'name' => $name]))->assertSessionHasNoErrors();

    $user = Site::query()->where('name', $name)->value('unix_user');
    expect($user)->toStartWith('s-forest')->and(strlen($user))->toBeLessThanOrEqual(32);
});

it('gives a PHP site without a version the newest one installed on all its servers', function () {
    $a = sites_server($this->organization->id, php: ['8.3', '8.4'], phpRuntime: 'fpm');
    $b = sites_server($this->organization->id, php: ['8.2', '8.3'], phpRuntime: 'fpm');

    $this->post('/sites', sites_input([$a->id, $b->id], ['runtime' => 'php-fpm', 'php_version' => null, 'name' => 'Picker']))->assertSessionHasNoErrors();

    expect(Site::query()->where('name', 'Picker')->value('php_version'))->toBe('8.3');
});

it('prepares isolated php-fpm sites: unix user, then the FPM pool', function () {
    $server = sites_server($this->organization->id, php: ['8.3', '8.4'], phpRuntime: 'fpm');

    $this->post('/sites', sites_input([$server->id], ['runtime' => 'php-fpm', 'php_version' => '8.3', 'isolated' => true, 'name' => '1 Blog']))->assertSessionHasNoErrors();

    $site = Site::query()->with('targets')->firstOrFail();
    $target = $site->targets->first();

    expect($site->unix_user)->toBe('s1-blog')
        ->and($target->status)->toBe(TargetStatus::Provisioning)
        ->and($target->step)->toBe('user');

    $user = $this->agents->last('system.user.create');
    expect($user['payload'])->toBe(['name' => 's1-blog', 'home' => '/srv/forest/sites/1-blog', 'shell' => '/bin/bash', 'isolated' => true]);

    sites_finish($user);

    $pool = $this->agents->last('runtime.fpm.pool');
    expect($pool['payload'])->toMatchArray([
        'php_version' => '8.3',
        'pool' => '1-blog',
        'user' => 's1-blog',
        'listen' => '/run/php/forest-1-blog-8.3.sock',
        'state' => 'present',
    ])->and($pool['payload']['php_admin_values']['open_basedir'])->toStartWith('/srv/forest/sites/1-blog/')
        // The release .env links to the agent's tmpfs (PHP checks the resolved path).
        ->and($pool['payload']['php_admin_values']['open_basedir'])->toEndWith(':/run/forest/env/1-blog.env:/run/forest/env/1-blog.d/')
        ->and($target->refresh()->step)->toBe('pool');

    sites_finish($pool);

    expect($target->refresh()->status)->toBe(TargetStatus::Ready)
        ->and($site->toData()->fpmSocket())->toBe('/run/php/forest-1-blog-8.3.sock');
});

it('marks a target failed when a preparation command fails and retries it', function () {
    $server = sites_server($this->organization->id, phpRuntime: 'fpm');
    $this->post('/sites', sites_input([$server->id], ['runtime' => 'php-fpm']));
    $site = Site::query()->with('targets')->firstOrFail();
    $target = $site->targets->first();

    sites_finish($this->agents->last('runtime.fpm.pool'), success: false, error: 'php8.4-fpm is not installed');

    expect($target->refresh()->status)->toBe(TargetStatus::Failed)
        ->and($target->status_message)->toContain('PHP-FPM pool')->toContain('not installed');

    $this->post("/sites/{$site->id}/targets/{$target->id}/retry")->assertSessionHasNoErrors();

    expect($this->agents->dispatched('runtime.fpm.pool'))->toHaveCount(2)
        ->and($target->refresh()->status)->toBe(TargetStatus::Provisioning);
});

it('fails the target when the agent is offline', function () {
    $server = sites_server($this->organization->id, phpRuntime: 'fpm');
    $this->agents->unavailable($server->id);

    $this->post('/sites', sites_input([$server->id], ['runtime' => 'php-fpm']))->assertSessionHasNoErrors();

    expect(Site::query()->firstOrFail()->targets()->first()->status)->toBe(TargetStatus::Failed);
});

it('allocates distinct app ports for node sites sharing a server', function () {
    $server = sites_server($this->organization->id);

    $this->post('/sites', sites_input([$server->id], ['name' => 'App', 'framework' => 'next', 'runtime' => 'node', 'php_version' => null]))->assertSessionHasNoErrors();
    $this->post('/sites', sites_input([$server->id], ['name' => 'Web', 'framework' => 'nuxt', 'runtime' => 'bun', 'php_version' => null]))->assertSessionHasNoErrors();
    $this->post('/sites', sites_input([$server->id], ['name' => 'Api', 'framework' => 'node', 'runtime' => 'deno', 'php_version' => null, 'app_port' => 3000]))->assertSessionHasErrors('app_port');

    $sites = Site::query()->orderBy('app_port')->get();
    expect($sites->pluck('app_port')->all())->toBe([3000, 3001])
        ->and($sites->first()->php_version)->toBeNull()
        ->and($sites->first()->web_directory)->toBe('')
        ->and(app(SiteDirectory::class)->environment($sites->first()->id)->variables['PORT'])->toBe('3000');
});

it('serves static sites from the release root, which is the build output forest-builder packages', function () {
    $server = sites_server($this->organization->id);

    $this->post('/sites', sites_input([$server->id], ['name' => 'Shopfront', 'framework' => 'static', 'runtime' => 'static', 'php_version' => null]))->assertSessionHasNoErrors();

    $site = app(SiteDirectory::class)->find(Site::query()->firstOrFail()->id);
    expect($site->webDirectory)->toBe('')->and($site->documentRoot())->toBe($site->currentPath());
});

it('validates runtime compatibility with the servers', function () {
    $fpm = sites_server($this->organization->id, phpRuntime: 'fpm');
    $lb = sites_server($this->organization->id, ['type' => ServerType::LoadBalancer]);
    $plain = sites_server($this->organization->id);

    $this->post('/sites', sites_input([$fpm->id]))->assertSessionHasErrors('server_ids');
    expect(session('errors')->first('server_ids'))->toContain('does not run FrankenPHP');
    $this->post('/sites', sites_input([$fpm->id], ['runtime' => 'php-fpm', 'php_version' => '8.2']))->assertSessionHasErrors('server_ids');
    expect(session('errors')->first('server_ids'))->toContain('PHP 8.2 is not installed');
    $this->post('/sites', sites_input([$lb->id]))->assertSessionHasErrors('server_ids');
    $this->post('/sites', sites_input([$plain->id], ['runtime' => 'node']))->assertSessionHasErrors('runtime');
    $this->post('/sites', sites_input([$plain->id], ['build_mode' => 'docker']))->assertSessionHasErrors('build_mode');
    $this->post('/sites', sites_input([$plain->id], ['leader_server_id' => $fpm->id]))->assertSessionHasErrors('leader_server_id');

    expect(Site::query()->count())->toBe(0);
});

it('never lets opt-in PHP 8.6 become the implicit site default', function () {
    $server = sites_server($this->organization->id, ['name' => 'mixed'], php: ['8.4', '8.5', '8.6'], phpRuntime: 'frankenphp');
    $this->post('/sites', sites_input([$server->id], ['php_version' => null, 'name' => 'Default 85']))->assertSessionHasNoErrors();
    expect(Site::query()->where('name', 'Default 85')->value('php_version'))->toBe('8.5');

    // A server that only has opt-in 8.6 installed cannot silently receive the default 8.5 or 8.6.
    $only86 = sites_server($this->organization->id, ['name' => 'only86'], php: ['8.6'], phpRuntime: 'frankenphp');
    $this->post('/sites', sites_input([$only86->id], ['php_version' => null, 'name' => 'Default Fail']))->assertSessionHasErrors('server_ids');
    expect(session('errors')->first('server_ids'))->toContain('PHP 8.5 is not installed');
    expect(Site::query()->where('name', 'Default Fail')->exists())->toBeFalse();
});

it('gates opt-in PHP 8.6 selection on a capable agent, available packages and versioned FrankenPHP', function () {
    $server = sites_server($this->organization->id, ['name' => 'php86'], php: ['8.6'], phpRuntime: 'frankenphp');
    $base = ['runtimes' => ['php' => ['8.6']], 'php_available' => ['8.5', '8.6']];

    sites_fake_agent_facts(['features' => [], ...$base]);
    $this->post('/sites', sites_input([$server->id], ['php_version' => '8.6', 'name' => 'Old Agent']))->assertSessionHasErrors('server_ids');
    expect(session('errors')->first('server_ids'))->toContain('does not support PHP 8.6');

    sites_fake_agent_facts(['features' => ['runtime.php86'], 'runtimes' => ['php' => []], 'php_available' => ['8.5']]);
    $this->post('/sites', sites_input([$server->id], ['php_version' => '8.6', 'name' => 'No Packages']))->assertSessionHasErrors('server_ids');
    expect(session('errors')->first('server_ids'))->toContain('packages are not available');

    sites_fake_agent_facts(['features' => ['runtime.php86'], ...$base]);
    $this->post('/sites', sites_input([$server->id], ['php_version' => '8.6', 'name' => 'No Binary']))->assertSessionHasErrors('server_ids');
    expect(session('errors')->first('server_ids'))->toContain('versioned FrankenPHP executable is missing');

    sites_fake_agent_facts([
        'features' => ['runtime.php86'],
        ...$base,
        'frankenphp' => [
            'binary' => '/usr/local/bin/frankenphp', 'version' => '1.13.6', 'php_version' => '8.5.13',
            'versioned' => [['binary' => '/opt/forest/frankenphp/1.14.2/frankenphp', 'version' => '1.14.2', 'php_version' => '8.6.1']],
        ],
    ]);
    $this->post('/sites', sites_input([$server->id], ['php_version' => '8.6', 'name' => 'Opt In']))->assertSessionHasNoErrors();
    $site = Site::query()->where('name', 'Opt In')->firstOrFail();
    expect($site->php_version)->toBe('8.6')
        ->and($site->php_port)->toBeGreaterThanOrEqual(7000)->toBeLessThanOrEqual(7999)
        ->and($site->app_port)->toBeNull()
        ->and($site->toData()->usesDedicatedFrankenPhp())->toBeTrue()
        ->and($site->toData()->dedicatedFrankenPhpBinary())->toBe('/opt/forest/frankenphp/1.14.2/frankenphp')
        ->and($site->toData()->dedicatedFrankenPhpDial())->toBe("127.0.0.1:{$site->php_port}");
});

it('gives opt-in PHP 8.6 FrankenPHP sites distinct dedicated ports and keeps FPM sites off the port pool', function () {
    $agent = [
        'features' => ['runtime.php86'], 'runtimes' => ['php' => ['8.4', '8.6']], 'php_available' => ['8.5', '8.6'],
        'frankenphp' => [
            'binary' => '/usr/local/bin/frankenphp', 'version' => '1.13.6', 'php_version' => '8.5.13',
            'versioned' => [['binary' => '/opt/forest/frankenphp/1.14.2/frankenphp', 'version' => '1.14.2', 'php_version' => '8.6.1']],
        ],
    ];
    sites_fake_agent_facts($agent);
    $web = sites_server($this->organization->id, ['name' => 'web'], php: ['8.4', '8.6'], phpRuntime: 'frankenphp');
    $this->post('/sites', sites_input([$web->id], ['php_version' => '8.6', 'name' => 'One']))->assertSessionHasNoErrors();
    $this->post('/sites', sites_input([$web->id], ['php_version' => '8.6', 'name' => 'Two']))->assertSessionHasNoErrors();
    $ports = Site::query()->whereIn('name', ['One', 'Two'])->pluck('php_port')->all();
    expect($ports)->toHaveCount(2)->and(array_unique($ports))->toHaveCount(2);
    // Switching back to a non-opt-in version on the shared edge releases the dedicated port.
    $one = Site::query()->where('name', 'One')->firstOrFail();
    $this->patch("/sites/{$one->id}", ['runtime' => 'frankenphp', 'php_version' => '8.4'])->assertSessionHasNoErrors();
    expect($one->refresh()->php_port)->toBeNull();

    $fpm = sites_server($this->organization->id, ['name' => 'fpm'], php: ['8.4', '8.6'], phpRuntime: 'fpm');
    $this->post('/sites', sites_input([$fpm->id], ['runtime' => 'php-fpm', 'php_version' => '8.6', 'name' => 'Fpm 86']))->assertSessionHasNoErrors();
    expect(Site::query()->where('name', 'Fpm 86')->value('php_port'))->toBeNull();
    $pool = $this->agents->last('runtime.fpm.pool');
    expect($pool['payload']['php_version'])->toBe('8.6');
});

it('moves a dedicated PHP 8.6 port when the site joins a server where another site uses it', function () {
    sites_fake_agent_facts([
        'features' => ['runtime.php86'], 'runtimes' => ['php' => ['8.6']], 'php_available' => ['8.6'],
        'frankenphp' => [
            'binary' => '/usr/local/bin/frankenphp', 'version' => '1.13.6', 'php_version' => '8.5.13',
            'versioned' => [['binary' => '/opt/forest/frankenphp/1.14.2/frankenphp', 'version' => '1.14.2', 'php_version' => '8.6.1']],
        ],
    ]);
    $a = sites_server($this->organization->id, ['name' => 'a'], php: ['8.6'], phpRuntime: 'frankenphp');
    $b = sites_server($this->organization->id, ['name' => 'b'], php: ['8.6'], phpRuntime: 'frankenphp');
    $this->post('/sites', sites_input([$a->id], ['php_version' => '8.6', 'name' => 'Alpha']))->assertSessionHasNoErrors();
    $this->post('/sites', sites_input([$b->id], ['php_version' => '8.6', 'name' => 'Beta']))->assertSessionHasNoErrors();
    $alpha = Site::query()->where('name', 'Alpha')->firstOrFail();
    $beta = Site::query()->where('name', 'Beta')->firstOrFail();
    expect($alpha->php_port)->toBe($beta->php_port); // isolated servers both allocate the first free port

    $this->put("/sites/{$alpha->id}/targets", ['server_ids' => [$a->id, $b->id], 'leader_server_id' => $a->id])->assertSessionHasNoErrors();
    expect($alpha->refresh()->php_port)->not->toBe($beta->php_port)
        ->and($alpha->toData()->dedicatedFrankenPhpDial())->toBe("127.0.0.1:{$alpha->php_port}");
});

it('rejects servers of other organizations and foreign source control connections', function () {
    [, $other] = memberOf();
    $foreign = sites_server($other->id);
    $mine = sites_server($this->organization->id);
    $connection = $this->git->addConnection($other->id);

    $this->post('/sites', sites_input([$foreign->id]))->assertSessionHasErrors('server_ids');
    $this->post('/sites', sites_input([$mine->id], ['source_connection_id' => $connection->id, 'repository' => 'acme/shop', 'branch' => 'main']))->assertSessionHasErrors('source_connection_id');
});

it('only allows on-server builds with at least 2 GB of RAM', function () {
    $small = sites_server($this->organization->id, ['name' => 'small']);
    $big = sites_server($this->organization->id, ['name' => 'big']);
    sites_fake_agent_memory([$small->id => 1024 ** 3, $big->id => 4 * 1024 ** 3]);

    $this->post('/sites', sites_input([$small->id], ['build_mode' => 'on-server']))->assertSessionHasErrors('build_mode');
    expect(session('errors')->first('build_mode'))->toContain('has 1 GB');
    $this->post('/sites', sites_input([$big->id], ['build_mode' => 'on-server']))->assertSessionHasNoErrors();

    expect(Site::query()->firstOrFail()->build_mode)->toBe(BuildMode::OnServer);
});

it('refuses Docker on-server builds led by the control-plane machine (its builder is native only)', function () {
    $cp = sites_server($this->organization->id, ['name' => 'this-machine', 'control_plane_host' => true]);
    $web = sites_server($this->organization->id, ['name' => 'web']);
    sites_fake_agent_memory([$cp->id => 8 * 1024 ** 3, $web->id => 8 * 1024 ** 3]);
    $docker = ['framework' => 'docker', 'runtime' => 'docker', 'php_version' => null, 'build_mode' => 'on-server'];

    $this->post('/sites', sites_input([$cp->id], $docker))->assertSessionHasErrors(['build_mode' => SiteRules::DOCKER_ON_CONTROL_PLANE]);
    $this->post('/sites', sites_input([$cp->id, $web->id], [...$docker, 'leader_server_id' => $cp->id]))->assertSessionHasErrors('build_mode');

    // Native on-server builds run on the control plane's builder; another leader builds the image itself.
    $this->post('/sites', sites_input([$cp->id], ['build_mode' => 'on-server']))->assertSessionHasNoErrors();
    $this->post('/sites', sites_input([$web->id, $cp->id], [...$docker, 'name' => 'api', 'leader_server_id' => $web->id]))->assertSessionHasNoErrors();
});

it('never gives a site the control plane\'s compose project name', function () {
    $server = sites_server($this->organization->id);

    foreach (['forest', 'forest-control', 'forest-docs'] as $slug) {
        $this->post('/sites', sites_input([$server->id], ['slug' => $slug]))->assertSessionHasErrors(['slug' => 'Names starting with "forest" are reserved for Forest\'s own control plane.']);
    }

    // Generated slugs step around them; "forestworks" is not Forest's.
    foreach (['Forest', 'Forest Agent', 'Forest docs', 'forestworks'] as $name) {
        $this->post('/sites', sites_input([$server->id], ['name' => $name]))->assertSessionHasNoErrors();
    }

    expect(Site::query()->orderBy('created_at')->pluck('slug')->all())->toBe(['site-forest', 'site-forest-agent', 'site-forest-docs', 'forestworks']);
});

it('makes slugs unique and keeps a manual deploy key for custom git', function () {
    $server = sites_server($this->organization->id);
    $custom = $this->git->addConnection($this->organization->id, ProviderType::Custom);

    $this->post('/sites', sites_input([$server->id], ['name' => 'Shop']));
    $this->post('/sites', sites_input([$server->id], ['name' => 'Shop.', 'source_connection_id' => $custom->id, 'repository' => 'git@git.example.com:acme/shop.git', 'branch' => 'main']))->assertSessionHasNoErrors();

    $site = Site::query()->where('name', 'Shop.')->firstOrFail();
    expect($site->slug)->toBe('shop-2');

    // The site page now lives in the project canvas panel.
    $this->get("/sites/{$site->id}")->assertRedirect(app(ProjectDirectory::class)->serviceUrl('site', $site->id));
    expect($site->deploy_key_id)->not->toBeNull()
        ->and(app(SourceControlGateway::class)->deployKey($site->deploy_key_id)?->installed)->toBeFalse();
});

it('surfaces source control failures as warnings without blocking creation', function () {
    $server = sites_server($this->organization->id);
    $connection = $this->git->addConnection($this->organization->id);
    $this->git->failKeysWith = 'Bad credentials';

    $response = $this->post('/sites', sites_input([$server->id], ['source_connection_id' => $connection->id, 'repository' => 'acme/shop', 'branch' => 'main']));

    $response->assertSessionHas('sites.warnings', fn (array $warnings) => str_contains($warnings[0], 'Bad credentials'));
    expect(Site::query()->count())->toBe(1);
});

it('forbids viewers from creating sites', function () {
    [$viewer] = memberOf($this->organization, Role::Viewer);
    $server = sites_server($this->organization->id);

    $this->actingAs($viewer)->post('/sites', sites_input([$server->id]))->assertForbidden();
    $this->actingAs($viewer)->get('/sites/create')->assertForbidden();
});

it('installs the Bun or Deno runtime on each target before it is ready', function (string $runtime, string $command, string $version) {
    config(['sites.bun_version' => '1.5.0', 'sites.deno_version' => '2.9.9']);
    $server = sites_server($this->organization->id);

    $this->post('/sites', sites_input([$server->id], ['name' => 'api', 'framework' => 'node', 'runtime' => $runtime, 'php_version' => null]))->assertSessionHasNoErrors();

    $target = Site::query()->with('targets')->firstOrFail()->targets->first();
    $install = $this->agents->last($command);

    expect($install['payload'])->toBe(['version' => $version, 'default' => true])
        ->and($target->status)->toBe(TargetStatus::Provisioning)
        ->and($target->step)->toBe('runtime');

    sites_finish($install);

    expect($target->refresh()->status)->toBe(TargetStatus::Ready);
})->with([
    'bun' => ['bun', 'runtime.bun.install', '1.5.0'],
    'deno' => ['deno', 'runtime.deno.install', '2.9.9'],
]);

it('downloads Bun or Deno from a configured mirror', function (string $runtime, string $command, string $key) {
    config(["sites.{$key}" => 'https://mirror.example.test/github/runtime/releases/download/']);
    $server = sites_server($this->organization->id);

    $this->post('/sites', sites_input([$server->id], ['name' => 'api', 'framework' => 'node', 'runtime' => $runtime, 'php_version' => null]))->assertSessionHasNoErrors();

    expect($this->agents->last($command)['payload']['mirror'])->toBe('https://mirror.example.test/github/runtime/releases/download');
})->with([
    'bun' => ['bun', 'runtime.bun.install', 'bun_mirror'],
    'deno' => ['deno', 'runtime.deno.install', 'deno_mirror'],
]);

it('reports a failed runtime install on the target', function () {
    $server = sites_server($this->organization->id);
    $this->post('/sites', sites_input([$server->id], ['name' => 'api', 'framework' => 'node', 'runtime' => 'bun', 'php_version' => null]));
    $target = Site::query()->with('targets')->firstOrFail()->targets->first();

    sites_finish($this->agents->last('runtime.bun.install'), success: false, error: 'sha256 mismatch');

    expect($target->refresh()->status)->toBe(TargetStatus::Failed)
        ->and($target->status_message)->toBe('Installing the Bun runtime failed: sha256 mismatch');
});
