<?php

use Forest\Identity\Contracts\Role;
use Forest\Processes\Application\ServerConverger;
use Forest\Processes\Domain\Models\Schedule;
use Forest\Processes\Domain\Models\Worker;
use Forest\Sites\Contracts\Framework;
use Forest\Sites\Contracts\NodeRuntime;
use Forest\Sites\Contracts\SiteRuntime;
use Tests\Support\FakeAgentGateway;

require_once __DIR__.'/../Support/helpers.php';

beforeEach(function () {
    [$this->user, $this->organization] = actingAsMember(Role::Developer);
    $this->agents = FakeAgentGateway::install();
    $this->server = processes_server($this->organization->id, 'web');
    $this->converger = app(ServerConverger::class);
});

it('supervises a Node 26 site through the isolated toolchain and gives workers/cron its PATH', function () {
    $site = processes_site($this->organization->id, [$this->server], [
        'slug' => 'api26', 'runtime' => SiteRuntime::Node, 'framework' => Framework::Node, 'php_version' => null,
        'node_version' => '26', 'app_port' => 3100,
    ], deployed: true);
    $worker = Worker::query()->create(['organization_id' => $this->organization->id, 'site_id' => $site->id, 'command' => 'node worker.js']);
    Schedule::query()->create(['organization_id' => $this->organization->id, 'site_id' => $site->id, 'name' => 'Report', 'command' => 'node report.js', 'expression' => '0 * * * *']);

    $this->converger->converge($this->server->id);
    $proc = $this->agents->last('proc.apply', $this->server->id);
    expect(processes_schema_errors($proc))->toBe([]);
    $programs = processes_programs($proc);

    $bin = NodeRuntime::ROOT.'/'.config('servers.node_versions.26').'/bin';
    $path = $bin.':/usr/local/bin:/usr/bin:/bin';
    expect($programs['api26.app']['command'])->toBe([$bin.'/npm', 'run', 'start'])
        ->and($programs['api26.app']['env'])->toMatchArray([
            'PATH' => $path,
            'FOREST_NODE_VERSION' => '26',
            'COREPACK_ENABLE_DOWNLOAD_PROMPT' => '0',
            'COREPACK_DEFAULT_TO_LATEST' => '0',
        ])
        ->and($programs['api26.worker-'.strtolower(substr($worker->id, -8))]['env'])->toMatchArray(['PATH' => $path, 'FOREST_NODE_VERSION' => '26']);

    $cron = $this->agents->last('cron.apply', $this->server->id);
    expect(processes_schema_errors($cron))->toBe([])
        ->and(array_values(processes_programs($cron))[0]['env'])->toMatchArray(['PATH' => $path, 'FOREST_NODE_VERSION' => '26']);
});

it('does not inject host Node 26 runtime env for non-Node runtimes with a build-only hint', function (SiteRuntime $runtime, Framework $framework, array $attributes) {
    $site = processes_site($this->organization->id, [$this->server], [
        'slug' => 'nonnode', 'runtime' => $runtime, 'framework' => $framework, 'node_version' => '26', ...$attributes,
    ], deployed: true);
    Worker::query()->create(['organization_id' => $this->organization->id, 'site_id' => $site->id, 'command' => 'node worker.js']);
    Schedule::query()->create(['organization_id' => $this->organization->id, 'site_id' => $site->id, 'name' => 'Report', 'command' => 'npm --version', 'expression' => '0 * * * *']);

    $this->converger->converge($this->server->id);
    $proc = $this->agents->last('proc.apply', $this->server->id);
    $cron = $this->agents->last('cron.apply', $this->server->id);
    expect(processes_schema_errors($proc))->toBe([])
        ->and(processes_schema_errors($cron))->toBe([]);

    foreach ([...array_values(processes_programs($proc)), ...array_values(processes_programs($cron))] as $program) {
        $env = $program['env'] ?? [];
        expect(json_encode($env))->not->toContain(NodeRuntime::ROOT)
            ->and($env)->not->toHaveKey('COREPACK_ENABLE_DOWNLOAD_PROMPT')
            ->and($env)->not->toHaveKey('COREPACK_DEFAULT_TO_LATEST');
    }
})->with([
    'php' => [SiteRuntime::FrankenPhp, Framework::Laravel, ['php_version' => '8.4', 'laravel' => ['scheduler' => true, 'horizon' => true]]],
    'static' => [SiteRuntime::Static, Framework::Static, ['php_version' => null, 'app_port' => 8080]],
    'bun' => [SiteRuntime::Bun, Framework::Node, ['php_version' => null, 'app_port' => 3100]],
    'deno' => [SiteRuntime::Deno, Framework::Node, ['php_version' => null, 'app_port' => 3200]],
]);

it('keeps a Node 22 site on the existing default command and PATH', function () {
    processes_site($this->organization->id, [$this->server], [
        'slug' => 'api22', 'runtime' => SiteRuntime::Node, 'framework' => Framework::Node, 'php_version' => null,
        'node_version' => '22', 'app_port' => 3100,
    ], deployed: true);

    $this->converger->converge($this->server->id);
    $proc = $this->agents->last('proc.apply', $this->server->id);
    expect(processes_schema_errors($proc))->toBe([]);
    $app = processes_programs($proc)['api22.app'];

    expect($app['command'])->toBe(['npm', 'run', 'start'])
        ->and($app['env']['PATH'])->toBe('/usr/local/bin:/usr/bin:/bin')
        ->and($app['env'])->not->toHaveKey('COREPACK_ENABLE_DOWNLOAD_PROMPT')
        ->and($app['env'])->not->toHaveKey('FOREST_NODE_VERSION');
});
