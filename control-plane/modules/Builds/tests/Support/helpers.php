<?php

use Closure;
use Forest\Builds\Application\Artifacts\ArtifactStorage;
use Forest\Builds\Contracts\BuildService;
use Forest\Builds\Contracts\Data\BuildRequest;
use Forest\Builds\Domain\Models\Build;
use Forest\Builds\Infrastructure\EloquentBuildService;
use Illuminate\Support\Str;

require_once __DIR__.'/../../../Deployments/tests/Support/helpers.php';

/** Point Builds at local artifact storage for a feature test. */
function builds_local_artifacts(object $test): void
{
    $test->artifacts = sys_get_temp_dir().'/forest-artifacts-'.Str::random(8);
    config([
        'builds.artifacts.driver' => 'local',
        'builds.artifacts.local.root' => $test->artifacts,
        'builds.artifacts.local.url' => 'http://forest.test',
        'builds.local_builder.token' => 'local-builder-token-123',
        'builds.registry.username' => 'forest',
        'builds.registry.password' => 'registry-secret',
    ]);
    app()->forgetInstance(ArtifactStorage::class);
}

/**
 * A deploy world whose BuildService is the real Builds module.
 */
function builds_world(array $site = [], int $servers = 1, ?Closure $agents = null): DeployWorld
{
    $world = deploy_world(servers: $servers, site: $site);

    if ($agents !== null) {
        $agents($world);
    }

    app()->instance(BuildService::class, app(EloquentBuildService::class));

    return $world;
}

function request_build(DeployWorld $world, ?string $commit = null): Build
{
    return Build::query()->findOrFail(app(BuildService::class)->request(new BuildRequest($world->site->id, $commit ?? str_repeat('a', 40), 'main'))->id);
}

function next_job(string $token = 'local-builder-token-123', string $builder = 'cp-1')
{
    return test()->withToken($token)->getJson("/api/internal/builds/next?wait=0&builder={$builder}");
}
