<?php

use Forest\Deployments\Contracts\LiveReleases;
use Forest\Deployments\Domain\Enums\DeploymentStatus;
use Forest\Deployments\Domain\Enums\Trigger;
use Forest\Deployments\Domain\Models\Release;
use Forest\Processes\Contracts\ProcessControl;
use Forest\Processes\Infrastructure\AgentProcessControl;

require_once __DIR__.'/../Support/helpers.php';

/** A Node site deployed with the real Processes (not FakeProcessControl), so the restart step converges proc.apply. */
function live_world(int $servers = 1): DeployWorld
{
    $world = deploy_world(servers: $servers, site: ['runtime' => 'node', 'framework' => 'node', 'php_version' => null, 'app_port' => 3001, 'laravel' => [],
        'deploy_script' => "\$FOREST_FETCH\n\$FOREST_ACTIVATE\n\$FOREST_RESTART_PROCS\n"]);
    app()->instance(ProcessControl::class, app(AgentProcessControl::class));

    return $world;
}

it('starts a never-deployed site\'s app on its first activation with the release ids and site variables', function () {
    $world = live_world();
    $server = $world->servers[0]->id;

    expect(app(LiveReleases::class)->onServer($server))->toBe([]);

    $deployment = deploy_ok($world);
    expect($deployment->status)->toBe(DeploymentStatus::Succeeded);

    // Restart step: no proc.restart, one proc.apply that starts <slug>.app with the new release's env.
    $types = deploy_types($world->agents, $server);
    expect($types)->toContain('proc.apply')->not->toContain('proc.restart')
        ->and(array_search('proc.apply', $types, true))->toBeGreaterThan(array_search('deploy.activate', $types, true));

    $app = collect($world->agents->last('proc.apply', $server)['payload']['programs'])->keyBy('name')->get("{$world->site->slug}.app");
    expect($app['env'])->toMatchArray([
        'FOREST_RELEASE_ID' => strtoupper((string) $deployment->release_id),
        'FOREST_DEPLOYMENT_ID' => strtoupper($deployment->id),
        'APP_KEY' => 'base64:secret',
        'PORT' => '3001',
    ]);

    $live = app(LiveReleases::class)->onServer($server)[$world->site->id];
    expect($live->releaseId)->toBe($deployment->release_id)
        ->and($live->deploymentId)->toBe($deployment->id)
        ->and(Release::query()->find($deployment->release_id)->environment)->toMatchArray(['APP_ENV' => 'production']);
});

it('moves the program env with every deploy and back on rollback', function () {
    $world = live_world(servers: 2);
    $first = deploy_ok($world);
    $second = deploy_ok($world);

    foreach ($world->servers as $server) {
        $app = collect($world->agents->last('proc.apply', $server->id)['payload']['programs'])->keyBy('name')->get("{$world->site->slug}.app");
        expect($app['env']['FOREST_RELEASE_ID'])->toBe(strtoupper((string) $second->release_id));
    }

    $rollback = deploy_ok($world, Trigger::Rollback, $first->release_id);
    expect($rollback->status)->toBe(DeploymentStatus::Succeeded);

    foreach ($world->servers as $server) {
        $app = collect($world->agents->last('proc.apply', $server->id)['payload']['programs'])->keyBy('name')->get("{$world->site->slug}.app");
        // The rolled-back-to release's own ids, like its .env.
        expect($app['env'])->toMatchArray(['FOREST_RELEASE_ID' => strtoupper((string) $first->release_id), 'FOREST_DEPLOYMENT_ID' => strtoupper($first->id)])
            ->and(app(LiveReleases::class)->onServer($server->id)[$world->site->id]->releaseId)->toBe($first->release_id);
    }
});

it('reverts the live release when a deployment fails after activation', function () {
    $world = live_world();
    $first = deploy_ok($world);

    deploy_http(['http://203.0.113.1' => 500]);
    $failed = deploy_ok($world);

    expect($failed->status)->toBe(DeploymentStatus::Failed)
        ->and($failed->rolled_back)->toBeTrue()
        ->and(app(LiveReleases::class)->onServer($world->servers[0]->id)[$world->site->id]->releaseId)->toBe($first->release_id);
});
