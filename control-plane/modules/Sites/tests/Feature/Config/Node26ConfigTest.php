<?php

use Forest\Fleet\Contracts\AgentDirectory;
use Forest\Fleet\Contracts\AgentStatus;
use Forest\Fleet\Contracts\Data\AgentInfo;
use Forest\Identity\Contracts\Role;
use Forest\Sites\Contracts\TargetStatus;
use Forest\Sites\Domain\Models\Site;
use Forest\Sites\Infrastructure\Config\SitesReconciler;

require_once __DIR__.'/../../Support/config.php';

function node26_config_agent_directory(array $features = ['runtime.node26']): void
{
    app()->instance(AgentDirectory::class, new class($features) implements AgentDirectory
    {
        public function __construct(private array $features) {}

        public function forServer(string $serverId): ?AgentInfo
        {
            return new AgentInfo('agent', $serverId, AgentStatus::Online, '1.0.0', 'web-1', 'amd64', [
                'features' => $this->features, 'arch' => 'amd64', 'memory_bytes' => 8 * 1024 ** 3,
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
    [$this->user, $this->organization] = actingAsMember(Role::Owner);
    $this->agents = sites_fake_agents();
    $this->git = sites_fake_source_control();
    $this->server = sites_server($this->organization->id, ['name' => 'web-1', 'arch' => 'amd64']);
    $this->env = projects_default_env($this->organization);
    $this->site = projects_site($this->organization, 'web', [], $this->env, [$this->server], [
        'runtime' => 'node', 'framework' => 'node', 'php_version' => null, 'node_version' => '22', 'web_directory' => '',
        'deploy_script' => "\$FOREST_FETCH\n\$FOREST_ACTIVATE\n",
    ]);
    $this->source = config_source($this->organization, $this->env, connectionId: $this->git->addConnection($this->organization->id)->id);
    $this->reconciler = app(SitesReconciler::class);
    $this->resolved = config_doc('production', [], ['branch' => 'main', 'servers' => ['web-1']]);
});

it('validates Node 26 against the agent feature before applying', function () {
    node26_config_agent_directory([]);
    $scope = config_scope($this->env, $this->source, $this->resolved);

    $issues = $this->reconciler->validate($scope, ['units' => ['api26' => ['type' => 'app', 'runtime' => 'node', 'node' => '26']]]);
    $found = collect($issues)->first(fn ($i) => $i->pointer === '/units/api26/node');

    expect($found)->not->toBeNull()
        ->and($found->code)->toBe('value.unsupported')
        ->and($found->message)->toContain('needs a newer Forest agent');

    $unknown = $this->reconciler->validate($scope, ['units' => ['api25' => ['type' => 'app', 'runtime' => 'node', 'node' => '25']]]);
    expect(collect($unknown)->first(fn ($i) => $i->pointer === '/units/api25/node')?->message)->toContain('Node.js 25 is not available');
});

it('creates a Node 26 unit and provisions its isolated toolchain', function () {
    node26_config_agent_directory();
    $desired = ['units' => ['api26' => ['type' => 'app', 'runtime' => 'node', 'node' => '26', 'root' => 'apps/api']]];
    $scope = config_scope($this->env, $this->source, $this->resolved);
    $plan = $this->reconciler->diff($scope, $desired, $this->reconciler->current($scope));

    $this->reconciler->apply($scope, $plan, config_ctx($this->env));

    $site = Site::query()->with('targets')->where('name', 'api26')->firstOrFail();
    $target = $site->targets->first();
    expect($site->node_version)->toBe('26')
        ->and($target->status)->toBe(TargetStatus::Provisioning)
        ->and($target->step)->toBe('runtime')
        ->and($this->agents->last('runtime.node.install')['payload']['version'])->toBe(config('servers.node_versions.26'))
        ->and($this->agents->last('runtime.node.install')['payload']['default'])->toBeFalse()
        ->and($this->agents->last('runtime.node.install')['payload']['npm_version'])->toBe(config('servers.node_toolchains.26.npm_version'));
});
