<?php

use Forest\Builds\Application\Artifacts\ArtifactStorage;
use Forest\Builds\Contracts\BuildService;
use Forest\Builds\Contracts\BuildStatus;
use Forest\Builds\Contracts\Data\BuildRequest;
use Forest\Builds\Domain\Models\Build;
use Forest\Builds\Domain\Models\BuildLog;
use Forest\Builds\Infrastructure\EloquentBuildService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

require_once __DIR__.'/../../../Deployments/tests/Support/helpers.php';

beforeEach(function () {
    $this->artifacts = sys_get_temp_dir().'/forest-artifacts-'.Str::random(8);
    config([
        'builds.artifacts.driver' => 'local',
        'builds.artifacts.local.root' => $this->artifacts,
        'builds.artifacts.local.url' => 'http://forest.test',
        'builds.local_builder.token' => 'local-builder-token-123',
        'builds.registry.username' => 'forest',
        'builds.registry.password' => 'registry-secret',
    ]);
    app()->forgetInstance(ArtifactStorage::class);
});

afterEach(fn () => File::deleteDirectory($this->artifacts));

function node26_builds_world(array $site): DeployWorld
{
    $world = deploy_world(site: $site);
    app()->instance(BuildService::class, app(EloquentBuildService::class));

    return $world;
}

function node26_request_build(DeployWorld $world, ?string $commit = null): Build
{
    return Build::query()->findOrFail(app(BuildService::class)->request(new BuildRequest($world->site->id, $commit ?? str_repeat('a', 40), 'main'))->id);
}

function node26_next_job(bool $supportsNode26 = true)
{
    test()->flushHeaders();
    $headers = ['Authorization' => 'Bearer local-builder-token-123'];
    if ($supportsNode26) {
        $headers['X-Forest-Builder-Features'] = 'runtime.node26';
    }

    return test()->withHeaders($headers)->getJson('/api/internal/builds/next?wait=0&builder=cp-1');
}

it('passes the selected Node 26 version to a supporting poller in the native job env', function () {
    $world = node26_builds_world(['runtime' => 'node', 'framework' => 'node', 'php_version' => null, 'node_version' => '26', 'build_mode' => 'native', 'web_directory' => '']);
    $build = Build::query()->findOrFail(app(BuildService::class)->request(new BuildRequest($world->site->id, str_repeat('a', 40), 'main'))->id);

    $job = node26_next_job()->assertOk()->json();

    expect($job['id'])->toBe($build->id)
        ->and($job['runtime'])->toBe('node')
        ->and($job['node_version'])->toBe('26')
        ->and($job['env'])->toMatchArray(['FOREST_NODE_VERSION' => '26']);
});

it('passes Node 26 as a build-only hint for non-Node runtimes', function (string $runtime, string $framework, string $hint) {
    $world = node26_builds_world(['runtime' => $runtime, 'framework' => $framework, 'php_version' => $runtime === 'static' ? null : '8.4', 'node_version' => '26', 'build_mode' => 'native', 'web_directory' => '']);
    app(BuildService::class)->request(new BuildRequest($world->site->id, str_repeat('a', 40), 'main'));

    $job = node26_next_job()->assertOk()->json();

    expect($job['runtime'])->toBe($hint)
        ->and($job['node_version'])->toBe('26')
        ->and($job['env'])->toMatchArray(['FOREST_NODE_VERSION' => '26']);
})->with([
    'php' => ['frankenphp', 'php', 'php'],
    'static' => ['static', 'static', 'static'],
]);

it('keeps Node 26 jobs queued for an old poller without fetching credentials or failing them', function () {
    // An old poller sends no capability header; the server must gate the job itself (old CLI decoding is not a safeguard).
    $world = node26_builds_world(['runtime' => 'node', 'framework' => 'node', 'php_version' => null, 'node_version' => '26', 'build_mode' => 'native', 'web_directory' => '']);
    $build = node26_request_build($world);

    node26_next_job(false)->assertNoContent();

    $build->refresh();
    expect($build->status)->toBe(BuildStatus::Queued)
        ->and($build->attempts)->toBe(0)
        ->and($build->builder_id)->toBeNull()
        ->and($build->artifact_key)->toBeNull()
        ->and($build->error)->toBeNull()
        ->and($build->progress)->toBeNull()
        ->and($world->sourceControl->checkoutCredentialsCalls)->toBe([])
        ->and(BuildLog::query()->where('build_id', $build->id)->count())->toBe(0);

    $job = node26_next_job(true)->assertOk()->json();
    expect($job['id'])->toBe($build->id)
        ->and($job['node_version'])->toBe('26')
        ->and($world->sourceControl->checkoutCredentialsCalls)->toHaveCount(1);
});

it('keeps ordinary backlog reachable for old pollers behind more than a candidate batch of Node 26 jobs', function () {
    $node = node26_builds_world(['runtime' => 'node', 'framework' => 'node', 'php_version' => null, 'node_version' => '26', 'build_mode' => 'native', 'web_directory' => '']);
    $nodeBuilds = [];
    foreach (range(1, 12) as $i) {
        $build = node26_request_build($node, str_pad((string) $i, 40, '0', STR_PAD_LEFT));
        $build->forceFill(['created_at' => now()->subMinutes(30 - $i)])->save();
        $nodeBuilds[] = $build;
    }
    $plain = node26_builds_world(['runtime' => 'node', 'framework' => 'node', 'php_version' => null, 'node_version' => '22', 'build_mode' => 'native', 'web_directory' => '']);
    $plainBuild = node26_request_build($plain);

    $job = node26_next_job(false)->assertOk()->json();
    expect($job['id'])->toBe($plainBuild->id)
        ->and($job)->not->toHaveKey('node_version')
        ->and($node->sourceControl->checkoutCredentialsCalls)->toBe([])
        ->and(Build::query()->whereIn('id', array_map(fn (Build $b) => $b->id, $nodeBuilds))->where('status', BuildStatus::Queued)->where('attempts', 0)->count())->toBe(12);

    $first = node26_next_job(false)->assertNoContent();
    $job = node26_next_job(true)->assertOk()->json();
    expect($job['id'])->toBe($nodeBuilds[0]->id)
        ->and($job['node_version'])->toBe('26')
        ->and($first->getStatusCode())->toBe(204);
});

it('gates Node 26 Docker jobs to supporting pollers while leaving ordinary Docker jobs available', function () {
    config(['builds.local_builder.modes' => ['native', 'docker']]);
    $node = node26_builds_world(['runtime' => 'docker', 'framework' => 'docker', 'php_version' => null, 'node_version' => '26', 'build_mode' => 'docker', 'dockerfile' => 'Dockerfile', 'web_directory' => '']);
    $nodeBuild = node26_request_build($node);

    node26_next_job(false)->assertNoContent();
    expect($nodeBuild->refresh()->status)->toBe(BuildStatus::Queued)
        ->and($node->sourceControl->checkoutCredentialsCalls)->toBe([]);

    $plain = node26_builds_world(['runtime' => 'docker', 'framework' => 'docker', 'php_version' => null, 'node_version' => '22', 'build_mode' => 'docker', 'dockerfile' => 'Dockerfile', 'web_directory' => '']);
    $plainBuild = node26_request_build($plain);

    $job = node26_next_job(false)->assertOk()->json();
    expect($job['id'])->toBe($plainBuild->id)
        ->and($job['mode'])->toBe('docker')
        ->and($job)->not->toHaveKey('node_version')
        ->and($node->sourceControl->checkoutCredentialsCalls)->toBe([]);

    $job = node26_next_job(true)->assertOk()->json();
    expect($job['id'])->toBe($nodeBuild->id)
        ->and($job['mode'])->toBe('docker')
        ->and($job['node_version'])->toBe('26')
        ->and($job['docker']['build_args'])->toMatchArray(['FOREST_NODE_VERSION' => '26']);
});

it('requeues without fetching credentials when the site turns Node 26 after candidate selection', function () {
    $world = node26_builds_world(['runtime' => 'node', 'framework' => 'node', 'php_version' => null, 'node_version' => '22', 'build_mode' => 'native', 'web_directory' => '']);
    $build = node26_request_build($world);
    $switched = false;

    Build::retrieved(function (Build $retrieved) use ($world, $build, &$switched) {
        if (! $switched && $retrieved->id === $build->id) {
            $switched = true;
            $world->site->forceFill(['node_version' => '26'])->save();
        }
    });

    node26_next_job(false)->assertNoContent();

    $build->refresh();
    expect($switched)->toBeTrue()
        ->and($build->status)->toBe(BuildStatus::Queued)
        ->and($build->attempts)->toBe(0)
        ->and($build->builder_id)->toBeNull()
        ->and($build->artifact_key)->toBeNull()
        ->and($build->error)->toBeNull()
        ->and($world->sourceControl->checkoutCredentialsCalls)->toBe([])
        ->and(BuildLog::query()->where('build_id', $build->id)->count())->toBe(0);

    $job = node26_next_job(true)->assertOk()->json();
    expect($job['id'])->toBe($build->id)
        ->and($job['node_version'])->toBe('26')
        ->and($world->sourceControl->checkoutCredentialsCalls)->toHaveCount(1);
});

it('requeues without logging or failing when the site turns Node 26 while the payload is prepared', function () {
    $world = node26_builds_world(['runtime' => 'node', 'framework' => 'node', 'php_version' => null, 'node_version' => '22', 'build_mode' => 'native', 'web_directory' => '']);
    $build = node26_request_build($world);
    $world->sourceControl->checkoutCredentialsHook = function () use ($world) {
        $world->site->forceFill(['node_version' => '26'])->save();
    };

    node26_next_job(false)->assertNoContent();

    $build->refresh();
    expect($build->status)->toBe(BuildStatus::Queued)
        ->and($build->attempts)->toBe(0)
        ->and($build->builder_id)->toBeNull()
        ->and($build->artifact_key)->toBeNull()
        ->and($build->error)->toBeNull()
        ->and($world->sourceControl->checkoutCredentialsCalls)->toHaveCount(1)
        ->and(BuildLog::query()->where('build_id', $build->id)->count())->toBe(0);

    $job = node26_next_job(true)->assertOk()->json();
    expect($job['id'])->toBe($build->id)
        ->and($job['node_version'])->toBe('26');
});

it('finalizes a stale queued build with a deleted site and assigns the next valid job for old pollers', function () {
    $world = node26_builds_world(['runtime' => 'node', 'framework' => 'node', 'php_version' => null, 'node_version' => '22', 'build_mode' => 'native', 'web_directory' => '']);
    $valid = node26_request_build($world);
    $stale = Build::query()->forceCreate([
        'id' => strtolower((string) Str::ulid()),
        'organization_id' => $world->organization->id,
        'site_id' => strtolower((string) Str::ulid()),
        'site_slug' => 'deleted-site',
        'mode' => 'native',
        'status' => BuildStatus::Queued,
        'repository' => 'acme/deleted',
        'branch' => 'main',
        'commit' => str_repeat('f', 40),
        'cache_key' => str_repeat('f', 64),
        'timeout_s' => 1800,
    ]);
    $stale->forceFill(['created_at' => now()->subMinute()])->save();

    $job = node26_next_job(false)->assertOk()->json();

    $stale->refresh();
    expect($job['id'])->toBe($valid->id)
        ->and($stale->status)->toBe(BuildStatus::Failed)
        ->and($stale->error)->toBe('Could not prepare the build: The site no longer exists.')
        ->and($valid->refresh()->status)->toBe(BuildStatus::Assigned)
        ->and($world->sourceControl->checkoutCredentialsCalls)->toHaveCount(1)
        ->and($world->sourceControl->checkoutCredentialsCalls[0]['repo'])->toBe('acme/shop');
});

it('keeps Node 22 native jobs unchanged', function () {
    $world = node26_builds_world(['runtime' => 'node', 'framework' => 'node', 'php_version' => null, 'node_version' => '22', 'build_mode' => 'native', 'web_directory' => '']);
    app(BuildService::class)->request(new BuildRequest($world->site->id, str_repeat('a', 40), 'main'));

    $job = node26_next_job()->assertOk()->json();

    expect($job['runtime'])->toBe('node')
        ->and($job['env'] ?? [])->not->toHaveKey('FOREST_NODE_VERSION')
        ->and($job)->not->toHaveKey('node_version');
});
