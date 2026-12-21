<?php

use Forest\Fleet\Contracts\AgentDirectory;
use Forest\Fleet\Contracts\AgentStatus;
use Forest\Fleet\Contracts\Data\AgentInfo;
use Forest\Identity\Contracts\Role;
use Forest\Identity\Domain\Models\AuditEntry;
use Forest\Sites\Contracts\NodeRuntime;
use Forest\Sites\Contracts\TargetStatus;
use Forest\Sites\Domain\Models\Site;
use Forest\Sites\Events\SiteTargetsChanged;
use Forest\Sites\Events\SiteUpdated;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/../Support/helpers.php';

function node26_fake_agent_directory(array $features = ['runtime.node26'], string $arch = 'amd64'): void
{
    app()->instance(AgentDirectory::class, new class($features, $arch) implements AgentDirectory
    {
        public function __construct(private array $features, private string $arch) {}

        public function forServer(string $serverId): ?AgentInfo
        {
            return new AgentInfo('agent', $serverId, AgentStatus::Online, '1.0.0', 'host', $this->arch, [
                'features' => $this->features,
                'arch' => $this->arch,
                'memory_bytes' => 8 * 1024 ** 3,
            ], [], new DateTimeImmutable, null, null);
        }

        public function forServers(array $serverIds): array
        {
            return array_filter(array_combine($serverIds, array_map(fn ($id) => $this->forServer($id), $serverIds)));
        }

        public function metrics(string $serverId, DateTimeInterface $since): array
        {
            return [];
        }
    });
}

beforeEach(function () {
    [$this->user, $this->organization] = actingAsMember(Role::Developer);
    $this->agents = sites_fake_agents();
    sites_fake_source_control();
});

it('creates a Node 26 site and installs the isolated toolchain on each target', function () {
    node26_fake_agent_directory();
    $server = sites_server($this->organization->id, ['name' => 'web-1', 'arch' => 'amd64']);

    $this->post('/sites', sites_input([$server->id], [
        'name' => 'api26', 'framework' => 'node', 'runtime' => 'node', 'php_version' => null, 'node_version' => '26',
    ]))->assertSessionHasNoErrors();

    $site = Site::query()->with('targets')->where('name', 'api26')->firstOrFail();
    $target = $site->targets->first();

    expect($site->node_version)->toBe('26')
        ->and($target->status)->toBe(TargetStatus::Provisioning)
        ->and($target->step)->toBe('runtime');

    $install = $this->agents->last('runtime.node.install');
    $version = (string) config('servers.node_versions.26');
    $toolchain = (array) config('servers.node_toolchains.26');
    expect($install['payload'])->toBe([
        'version' => $version,
        'default' => false,
        'sha256' => config('servers.node_sha256_by_arch')['26.15.1']['amd64'],
        'npm_version' => $toolchain['npm_version'],
        'npm_sha256' => $toolchain['npm_sha256'],
        'npm_integrity' => $toolchain['npm_integrity'],
        'corepack_version' => $toolchain['corepack_version'],
        'corepack_sha256' => $toolchain['corepack_sha256'],
        'corepack_integrity' => $toolchain['corepack_integrity'],
    ]);

    sites_finish($install);
    expect($target->refresh()->status)->toBe(TargetStatus::Ready);
});

it('passes configured mirrors for the Node 26 toolchain', function () {
    node26_fake_agent_directory();
    config([
        'servers.mirrors.node' => 'https://mirror.example.test/nodejs/',
        'servers.mirrors.npm' => 'https://mirror.example.test/npm/',
        'servers.mirrors.corepack' => 'https://mirror.example.test/corepack/',
    ]);
    $server = sites_server($this->organization->id, ['name' => 'web-1', 'arch' => 'amd64']);

    $this->post('/sites', sites_input([$server->id], [
        'name' => 'api26-mirror', 'framework' => 'node', 'runtime' => 'node', 'php_version' => null, 'node_version' => '26',
    ]))->assertSessionHasNoErrors();

    expect($this->agents->last('runtime.node.install')['payload'])->toMatchArray([
        'mirror' => 'https://mirror.example.test/nodejs',
        'npm_mirror' => 'https://mirror.example.test/npm',
        'corepack_mirror' => 'https://mirror.example.test/corepack',
    ]);
});

it('refuses Node 26 on an old agent but keeps the 22 default working without changes', function () {
    node26_fake_agent_directory([]);
    $server = sites_server($this->organization->id, ['name' => 'web-1']);

    $this->post('/sites', sites_input([$server->id], [
        'name' => 'api-old', 'framework' => 'node', 'runtime' => 'node', 'php_version' => null, 'node_version' => '26',
    ]))->assertSessionHasErrors('server_ids');
    expect(session('errors')->first('server_ids'))->toContain('needs a newer Forest agent')
        ->and(Site::query()->where('name', 'api-old')->exists())->toBeFalse();

    $this->post('/sites', sites_input([$server->id], [
        'name' => 'api-default', 'framework' => 'node', 'runtime' => 'node', 'php_version' => null,
    ]))->assertSessionHasNoErrors();

    $site = Site::query()->with('targets')->where('name', 'api-default')->firstOrFail();
    expect($site->node_version)->toBe('22')
        ->and($this->agents->ofType('runtime.node.install'))->toHaveCount(0)
        ->and($site->targets->first()->status)->toBe(TargetStatus::Ready);
});

it('updates a site to Node 26 by provisioning the toolchain and rejects invalid versions', function () {
    node26_fake_agent_directory();
    $server = sites_server($this->organization->id, ['name' => 'web-1', 'arch' => 'amd64']);

    $this->post('/sites', sites_input([$server->id], [
        'name' => 'api-upgrade', 'framework' => 'node', 'runtime' => 'node', 'php_version' => null,
    ]))->assertSessionHasNoErrors();
    $site = Site::query()->with('targets')->where('name', 'api-upgrade')->firstOrFail();
    expect($site->node_version)->toBe('22');

    $this->patch("/sites/{$site->id}", ['node_version' => '26'])->assertSessionHasNoErrors();
    $target = $site->refresh()->load('targets')->targets->first();
    expect($site->node_version)->toBe('26')
        ->and($target->status)->toBe(TargetStatus::Provisioning)
        ->and($target->step)->toBe('runtime')
        ->and($this->agents->last('runtime.node.install')['payload']['version'])->toBe(config('servers.node_versions.26'));
    sites_finish($this->agents->last('runtime.node.install'));
    expect($target->refresh()->status)->toBe(TargetStatus::Ready);

    $this->patch("/sites/{$site->id}", ['node_version' => '25'])->assertSessionHasErrors('node_version');
    expect($site->refresh()->node_version)->toBe('26');

    $this->patch("/sites/{$site->id}", ['node_version' => '22'])->assertSessionHasNoErrors();
    expect($site->refresh()->node_version)->toBe('22');

    node26_fake_agent_directory([]);
    $this->patch("/sites/{$site->id}", ['node_version' => '26'])->assertSessionHasErrors('server_ids');
    expect($site->refresh()->node_version)->toBe('22');
});

it('rejects adding a server to a Node 26 site when the agent lacks runtime.node26 without mutating state', function () {
    node26_fake_agent_directory();
    $a = sites_server($this->organization->id, ['name' => 'web-1', 'arch' => 'amd64']);
    $b = sites_server($this->organization->id, ['name' => 'web-2', 'arch' => 'amd64']);

    $this->post('/sites', sites_input([$a->id], [
        'name' => 'api26-targets', 'framework' => 'node', 'runtime' => 'node', 'php_version' => null, 'node_version' => '26',
    ]))->assertSessionHasNoErrors();
    $site = Site::query()->with('targets')->where('name', 'api26-targets')->firstOrFail();
    sites_finish($this->agents->last('runtime.node.install'));

    $targetsBefore = $site->targets()->orderBy('server_id')->get(['server_id', 'role', 'status'])->toArray();
    $dispatchesBefore = count($this->agents->dispatched);
    $auditsBefore = AuditEntry::query()->count();
    Event::fake([SiteTargetsChanged::class, SiteUpdated::class]);
    node26_fake_agent_directory([]);

    $this->put("/sites/{$site->id}/targets", ['server_ids' => [$a->id, $b->id], 'leader_server_id' => $a->id])
        ->assertSessionHasErrors('server_ids');
    expect(session('errors')->first('server_ids'))->toContain('needs a newer Forest agent')
        ->and($site->targets()->orderBy('server_id')->get(['server_id', 'role', 'status'])->toArray())->toBe($targetsBefore)
        ->and($site->targets()->where('server_id', $b->id)->exists())->toBeFalse()
        ->and($this->agents->dispatched)->toHaveCount($dispatchesBefore)
        ->and(AuditEntry::query()->count())->toBe($auditsBefore);
    Event::assertNotDispatched(SiteTargetsChanged::class);
    Event::assertNotDispatched(SiteUpdated::class);
});

it('allows Node 26 as a build-only hint for non-Node runtimes without host runtime provisioning or env', function () {
    node26_fake_agent_directory([]);
    $server = sites_server($this->organization->id, ['name' => 'web-1', 'arch' => 'amd64']);

    $cases = [
        ['name' => 'php26-build', 'framework' => 'php', 'runtime' => 'frankenphp', 'php_version' => '8.4'],
        ['name' => 'static26-build', 'framework' => 'static', 'runtime' => 'static', 'php_version' => null],
        ['name' => 'bun26-build', 'framework' => 'node', 'runtime' => 'bun', 'php_version' => null],
        ['name' => 'deno26-build', 'framework' => 'node', 'runtime' => 'deno', 'php_version' => null],
        ['name' => 'docker26-build', 'framework' => 'docker', 'runtime' => 'docker', 'php_version' => null, 'build_mode' => 'docker', 'dockerfile' => 'Dockerfile'],
    ];

    foreach ($cases as $case) {
        $this->post('/sites', sites_input([$server->id], [
            ...$case, 'node_version' => '26',
        ]))->assertSessionHasNoErrors();

        $site = Site::query()->with('targets')->where('name', $case['name'])->firstOrFail();
        expect($site->node_version)->toBe('26');

        if ($case['runtime'] === 'bun') {
            sites_finish($this->agents->last('runtime.bun.install'));
        } elseif ($case['runtime'] === 'deno') {
            sites_finish($this->agents->last('runtime.deno.install'));
        }

        expect($this->agents->ofType('runtime.node.install'))->toHaveCount(0);

        $this->post("/sites/{$site->id}/commands", ['command' => 'npm --version'])->assertSessionHasNoErrors();
        $env = $this->agents->last('system.exec')['payload']['env'];
        expect($env['FOREST_NODE_VERSION'])->toBe('26')
            ->and($env)->not->toHaveKey('PATH')
            ->and($env)->not->toHaveKey('COREPACK_ENABLE_DOWNLOAD_PROMPT')
            ->and(json_encode($env))->not->toContain(NodeRuntime::ROOT);
    }
});

it('gives site commands the isolated Node 26 PATH env and leaves 22 unchanged', function () {
    node26_fake_agent_directory();
    $server = sites_server($this->organization->id, ['name' => 'web-1', 'arch' => 'amd64']);

    $this->post('/sites', sites_input([$server->id], [
        'name' => 'api26-cmd', 'framework' => 'node', 'runtime' => 'node', 'php_version' => null, 'node_version' => '26', 'isolated' => true,
    ]))->assertSessionHasNoErrors();
    $site = Site::query()->with('targets')->where('name', 'api26-cmd')->firstOrFail();
    sites_finish($this->agents->last('system.user.create'));
    sites_finish($this->agents->last('runtime.node.install'));

    $this->post("/sites/{$site->id}/commands", ['command' => 'npm --version'])->assertSessionHasNoErrors();
    $env = $this->agents->last('system.exec')['payload']['env'];
    expect($env)->toMatchArray([
        'PATH' => NodeRuntime::ROOT.'/'.config('servers.node_versions.26').'/bin:/usr/local/bin:/usr/bin:/bin',
        'FOREST_NODE_VERSION' => '26',
        'COREPACK_ENABLE_DOWNLOAD_PROMPT' => '0',
        'COREPACK_DEFAULT_TO_LATEST' => '0',
    ]);

    $this->post('/sites', sites_input([$server->id], [
        'name' => 'api22-cmd', 'framework' => 'node', 'runtime' => 'node', 'php_version' => null, 'node_version' => '22',
    ]))->assertSessionHasNoErrors();
    $site22 = Site::query()->where('name', 'api22-cmd')->firstOrFail();
    $this->post("/sites/{$site22->id}/commands", ['command' => 'npm --version'])->assertSessionHasNoErrors();
    $env22 = $this->agents->last('system.exec')['payload']['env'];
    expect($env22)->not->toHaveKey('PATH')
        ->and($env22)->not->toHaveKey('COREPACK_ENABLE_DOWNLOAD_PROMPT')
        ->and($env22['FOREST_NODE_VERSION'])->toBe('22');
});
