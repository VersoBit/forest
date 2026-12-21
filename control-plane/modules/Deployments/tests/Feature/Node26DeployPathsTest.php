<?php

use Forest\Deployments\Application\Actions\TriggerDeployment;
use Forest\Deployments\Domain\Enums\Trigger;
use Forest\Sites\Contracts\NodeRuntime;
use Forest\Sites\Contracts\SiteDirectory;

require_once __DIR__.'/../Support/helpers.php';

it('gives Node 26 deploy hooks the isolated toolchain PATH and Corepack env', function () {
    $world = deploy_world(site: [
        'runtime' => 'node', 'framework' => 'node', 'php_version' => null, 'node_version' => '26',
        'web_directory' => '', 'test_domain_enabled' => false, 'laravel' => [],
        'deploy_script' => "echo before fetch\n\$FOREST_FETCH\n\$FOREST_ACTIVATE\necho after activate\n",
    ]);

    app(TriggerDeployment::class)(app(SiteDirectory::class)->find($world->site->id), Trigger::Manual);
    $world->builds->succeed();
    deploy_run_all($world->agents);

    $hook = collect($world->agents->dispatched('deploy.hook'))->first();
    expect($hook)->not->toBeNull();
    $env = $hook['payload']['env'];
    $bin = NodeRuntime::ROOT.'/'.config('servers.node_versions.26').'/bin';

    expect($env)->toMatchArray([
        'PATH' => $bin.':/usr/local/bin:/usr/bin:/bin',
        'FOREST_NODE_VERSION' => '26',
        'COREPACK_ENABLE_DOWNLOAD_PROMPT' => '0',
        'COREPACK_DEFAULT_TO_LATEST' => '0',
    ]);
});

it('does not give non-Node runtimes the host Node 26 runtime env in deploy hooks', function () {
    $world = deploy_world(site: [
        'runtime' => 'static', 'framework' => 'static', 'php_version' => null, 'node_version' => '26',
        'web_directory' => '', 'test_domain_enabled' => false, 'laravel' => [],
        'deploy_script' => "echo before fetch\n\$FOREST_FETCH\n\$FOREST_ACTIVATE\necho after activate\n",
    ]);

    app(TriggerDeployment::class)(app(SiteDirectory::class)->find($world->site->id), Trigger::Manual);
    $world->builds->succeed();
    deploy_run_all($world->agents);

    $hook = collect($world->agents->dispatched('deploy.hook'))->first();
    expect($hook)->not->toBeNull();
    $env = $hook['payload']['env'];
    expect($env['FOREST_NODE_VERSION'])->toBe('26')
        ->and($env)->not->toHaveKey('PATH')
        ->and($env)->not->toHaveKey('COREPACK_ENABLE_DOWNLOAD_PROMPT')
        ->and(json_encode($env))->not->toContain(NodeRuntime::ROOT);
});

it('keeps Node 22 deploy hooks on the existing environment', function () {
    $world = deploy_world(site: [
        'runtime' => 'node', 'framework' => 'node', 'php_version' => null, 'node_version' => '22',
        'web_directory' => '', 'test_domain_enabled' => false, 'laravel' => [],
        'deploy_script' => "echo before fetch\n\$FOREST_FETCH\n\$FOREST_ACTIVATE\necho after activate\n",
    ]);

    app(TriggerDeployment::class)(app(SiteDirectory::class)->find($world->site->id), Trigger::Manual);
    $world->builds->succeed();
    deploy_run_all($world->agents);

    $hook = collect($world->agents->dispatched('deploy.hook'))->first();
    expect($hook)->not->toBeNull();
    $env = $hook['payload']['env'];
    expect($env['FOREST_NODE_VERSION'])->toBe('22')
        ->and($env)->not->toHaveKey('PATH')
        ->and($env)->not->toHaveKey('COREPACK_ENABLE_DOWNLOAD_PROMPT');
});
