<?php

use Forest\Builds\Application\ArtifactPruner;
use Forest\Builds\Application\Artifacts\ArtifactStorage;
use Forest\Builds\Application\JobPayload;
use Forest\Builds\Contracts\BuildStatus;
use Forest\Builds\Domain\Models\Build;
use Forest\Deployments\Contracts\RetainedBuilds;
use Forest\Deployments\Events\DeploymentSucceeded;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/helpers.php';

beforeEach(function () {
    builds_local_artifacts($this);
    $this->protectedBuildIds = [];
    app()->instance(RetainedBuilds::class, new class($this) implements RetainedBuilds
    {
        public function __construct(private object $test) {}

        public function protectedBuildIds(?string $siteId = null): array
        {
            return $this->test->protectedBuildIds;
        }
    });
});

afterEach(function () {
    File::deleteDirectory($this->artifacts);
});

function write_artifact_build(object $test, string $orgId, string $siteId, array $attributes = [], bool $writeFile = true): Build
{
    $createdAt = $attributes['created_at'] ?? now();
    $id = strtolower((string) Str::ulid($createdAt));
    $build = Build::query()->create([
        'id' => $id,
        'organization_id' => $orgId,
        'site_id' => $siteId,
        'site_slug' => 'shop',
        'mode' => 'native',
        'status' => BuildStatus::Succeeded,
        'timeout_s' => 1800,
        'cache_key' => 'k',
        'created_at' => $createdAt,
        ...$attributes,
    ]);

    if (($attributes['mode'] ?? 'native') === 'native' && ! array_key_exists('artifact_key', $attributes)) {
        $key = JobPayload::artifactKey($build);
        $build->forceFill(['artifact_key' => $key, 'artifact_sha256' => str_repeat('a', 64), 'artifact_size' => 8])->save();
    }

    if ($writeFile && $build->artifact_key !== null) {
        $full = "{$test->artifacts}/{$build->artifact_key}";
        @mkdir(dirname($full), 0777, true);
        file_put_contents($full, "tar-{$build->id}");
    }

    return $build;
}

it('keeps the newest 5 distinct artifacts per site by default and removes empty parent dirs', function () {
    $world = builds_world();
    $builds = [];

    foreach (range(1, 8) as $i) {
        $builds[] = write_artifact_build($this, $world->organization->id, $world->site->id, [
            'created_at' => now()->subMinutes(20 - $i),
        ]);
    }

    $result = app(ArtifactPruner::class)->prune();

    expect($result['pruned_builds'])->toBe(3)
        ->and($result['deleted_files'])->toBe(3)
        ->and($result['kept_groups'])->toBe(5);

    foreach (array_slice($builds, 0, 3) as $old) {
        expect($old->refresh()->artifact_pruned_at)->not->toBeNull()
            ->and(is_file("{$this->artifacts}/{$old->artifact_key}"))->toBeFalse();
    }

    foreach (array_slice($builds, 3) as $kept) {
        expect($kept->refresh()->artifact_pruned_at)->toBeNull()
            ->and(is_file("{$this->artifacts}/{$kept->artifact_key}"))->toBeTrue();
    }

    // Separate deleted site directory is removed once its last tarball goes.
    $goneSite = strtolower((string) Str::ulid());
    $gone = write_artifact_build($this, $world->organization->id, $goneSite, ['created_at' => now()]);
    app(ArtifactPruner::class)->prune($goneSite);
    expect(is_dir(dirname("{$this->artifacts}/{$gone->artifact_key}")))->toBeFalse();
});

it('groups reused builds as one artifact and keeps shared files when any member is retained', function () {
    config(['builds.artifacts.keep_per_site' => 2]);
    $world = builds_world();
    $origin = write_artifact_build($this, $world->organization->id, $world->site->id, ['created_at' => now()->subMinutes(30)]);
    $newer1 = write_artifact_build($this, $world->organization->id, $world->site->id, ['created_at' => now()->subMinutes(20)]);
    $reused = write_artifact_build($this, $world->organization->id, $world->site->id, [
        'reused_build_id' => $origin->id,
        'artifact_key' => $origin->artifact_key,
        'artifact_sha256' => $origin->artifact_sha256,
        'created_at' => now()->subMinutes(5),
    ], writeFile: false);

    // $reused is newest, so its group (sharing $origin's key) stays alive; $newer1 stays as the 2nd group.
    app(ArtifactPruner::class)->prune();
    expect($origin->refresh()->artifact_pruned_at)->toBeNull()
        ->and($reused->refresh()->artifact_pruned_at)->toBeNull()
        ->and(is_file("{$this->artifacts}/{$origin->artifact_key}"))->toBeTrue();

    // If $origin was already pruned earlier and two newer builds push the reused group out, its shared file is deleted.
    $origin->forceFill(['artifact_pruned_at' => now()->subMinute()])->save();
    $newer2 = write_artifact_build($this, $world->organization->id, $world->site->id, ['created_at' => now()->subMinutes(2)]);
    $newer3 = write_artifact_build($this, $world->organization->id, $world->site->id, ['created_at' => now()->subMinute()]);

    $result = app(ArtifactPruner::class)->prune();
    expect($reused->refresh()->artifact_pruned_at)->not->toBeNull()
        ->and(is_file("{$this->artifacts}/{$origin->artifact_key}"))->toBeFalse()
        ->and($newer2->refresh()->artifact_pruned_at)->toBeNull()
        ->and($newer3->refresh()->artifact_pruned_at)->toBeNull()
        ->and($result['deleted_files'])->toBeGreaterThanOrEqual(1);
});

it('never prunes protected builds even when older than retention count or max age', function () {
    config(['builds.artifacts.keep_per_site' => 1, 'builds.artifacts.max_age_days' => 30]);
    $world = builds_world();
    $active = write_artifact_build($this, $world->organization->id, $world->site->id, ['created_at' => now()->subDays(120)]);
    $pending = write_artifact_build($this, $world->organization->id, $world->site->id, ['created_at' => now()->subDays(10)]);
    $old = write_artifact_build($this, $world->organization->id, $world->site->id, ['created_at' => now()->subDays(2)]);
    $newest = write_artifact_build($this, $world->organization->id, $world->site->id, ['created_at' => now()->subMinutes(5)]);

    $this->protectedBuildIds = [$active->id, $pending->id];

    app(ArtifactPruner::class)->prune();

    expect($active->refresh()->artifact_pruned_at)->toBeNull()
        ->and(is_file("{$this->artifacts}/{$active->artifact_key}"))->toBeTrue()
        ->and($pending->refresh()->artifact_pruned_at)->toBeNull()
        ->and(is_file("{$this->artifacts}/{$pending->artifact_key}"))->toBeTrue()
        ->and($old->refresh()->artifact_pruned_at)->not->toBeNull()
        ->and(is_file("{$this->artifacts}/{$old->artifact_key}"))->toBeFalse()
        ->and($newest->refresh()->artifact_pruned_at)->not->toBeNull();
});

it('prunes deleted site native artifacts immediately while keeping docker builds for the grace period', function () {
    config(['builds.registry.deleted_site_grace_days' => 7]);
    $world = builds_world();
    $deletedSiteId = strtolower((string) Str::ulid());

    $native = write_artifact_build($this, $world->organization->id, $deletedSiteId, ['mode' => 'native', 'created_at' => now()]);
    $dockerYoung = write_artifact_build($this, $world->organization->id, $deletedSiteId, [
        'mode' => 'docker',
        'artifact_key' => null,
        'created_at' => now()->subDays(3),
    ], writeFile: false);
    $dockerOld = write_artifact_build($this, $world->organization->id, $deletedSiteId, [
        'mode' => 'docker',
        'artifact_key' => null,
        'created_at' => now()->subDays(10),
    ], writeFile: false);

    app(ArtifactPruner::class)->prune();

    expect($native->refresh()->artifact_pruned_at)->not->toBeNull()
        ->and(is_file("{$this->artifacts}/{$native->artifact_key}"))->toBeFalse()
        ->and($dockerYoung->refresh()->artifact_pruned_at)->toBeNull()
        ->and($dockerOld->refresh()->artifact_pruned_at)->not->toBeNull();
});

it('prunes uploaded artifacts from failed, cancelled and timed-out builds', function () {
    $world = builds_world();
    $failed = write_artifact_build($this, $world->organization->id, $world->site->id, ['status' => BuildStatus::Failed]);
    $cancelled = write_artifact_build($this, $world->organization->id, $world->site->id, ['status' => BuildStatus::Cancelled]);
    $timedOut = write_artifact_build($this, $world->organization->id, $world->site->id, ['status' => BuildStatus::TimedOut]);
    $running = write_artifact_build($this, $world->organization->id, $world->site->id, ['status' => BuildStatus::Running]);

    $result = app(ArtifactPruner::class)->prune();

    expect($result['pruned_builds'])->toBe(3)
        ->and($result['deleted_files'])->toBe(3)
        ->and($failed->refresh()->artifact_pruned_at)->not->toBeNull()
        ->and($cancelled->refresh()->artifact_pruned_at)->not->toBeNull()
        ->and($timedOut->refresh()->artifact_pruned_at)->not->toBeNull()
        ->and($running->refresh()->artifact_pruned_at)->toBeNull()
        ->and(is_file("{$this->artifacts}/{$running->artifact_key}"))->toBeTrue();
});

it('sweeps stale upload temps and orphaned artifact files while keeping fresh uploads and live artifacts', function () {
    $world = builds_world();
    $live = write_artifact_build($this, $world->organization->id, $world->site->id, ['status' => BuildStatus::Succeeded]);

    $orphanKey = strtolower("{$world->organization->id}/{$world->site->id}/".Str::ulid().'.tar.gz');
    $orphanPath = "{$this->artifacts}/{$orphanKey}";
    $staleTmp = "{$orphanPath}.upload-deadbeef0000";
    $freshTmp = "{$this->artifacts}/{$live->artifact_key}.upload-cafebabe1111";
    @mkdir(dirname($orphanPath), 0777, true);
    file_put_contents($orphanPath, 'orphan');
    file_put_contents($staleTmp, 'stale');
    file_put_contents($freshTmp, 'fresh');
    touch($orphanPath, now()->subHours(6)->getTimestamp());
    touch($staleTmp, now()->subHours(6)->getTimestamp());
    touch($freshTmp, now()->subMinutes(5)->getTimestamp());

    $result = app(ArtifactPruner::class)->prune();

    expect($result['deleted_orphans'])->toBe(2)
        ->and(is_file($orphanPath))->toBeFalse()
        ->and(is_file($staleTmp))->toBeFalse()
        ->and(is_file($freshTmp))->toBeTrue()
        ->and(is_file("{$this->artifacts}/{$live->artifact_key}"))->toBeTrue();
});

it('does not mark a build pruned when artifact storage delete fails', function () {
    config(['builds.artifacts.keep_per_site' => 1]);
    $world = builds_world();
    $old = write_artifact_build($this, $world->organization->id, $world->site->id, ['created_at' => now()->subMinutes(10)]);
    $newest = write_artifact_build($this, $world->organization->id, $world->site->id, ['created_at' => now()->subMinute()]);

    app()->instance(ArtifactStorage::class, new class implements ArtifactStorage
    {
        public function driver(): string
        {
            return 's3';
        }

        public function uploadTarget(string $key, int $ttlSeconds): array
        {
            return ['url' => 'https://example.test/put', 'headers' => []];
        }

        public function downloadUrl(string $key, int $ttlSeconds): string
        {
            return 'https://example.test/get';
        }

        public function checksum(string $key): ?string
        {
            return null;
        }

        public function size(string $key): ?int
        {
            return 1;
        }

        public function exists(string $key): bool
        {
            return true;
        }

        public function delete(string $key): bool
        {
            return false;
        }
    });

    app(ArtifactPruner::class)->prune();

    expect($old->refresh()->artifact_pruned_at)->toBeNull()
        ->and($newest->refresh()->artifact_pruned_at)->toBeNull();
});

it('prunes site artifacts on DeploymentSucceeded and supports forest:artifacts-prune --dry-run', function () {
    config(['builds.artifacts.keep_per_site' => 2]);
    $world = builds_world();
    $builds = [];

    foreach (range(1, 4) as $i) {
        $builds[] = write_artifact_build($this, $world->organization->id, $world->site->id, [
            'created_at' => now()->subMinutes(10 - $i),
        ]);
    }

    $this->artisan('forest:artifacts-prune', ['--dry-run' => true])
        ->expectsOutputToContain('2 build(s) would be pruned')
        ->assertSuccessful();
    expect($builds[0]->refresh()->artifact_pruned_at)->toBeNull()
        ->and(is_file("{$this->artifacts}/{$builds[0]->artifact_key}"))->toBeTrue();

    DeploymentSucceeded::dispatch('dep-1', $world->organization->id, $world->site->id, 'push', str_repeat('a', 40), 'rel-1', ['srv-1'], 100);

    expect($builds[0]->refresh()->artifact_pruned_at)->not->toBeNull()
        ->and($builds[1]->refresh()->artifact_pruned_at)->not->toBeNull()
        ->and($builds[2]->refresh()->artifact_pruned_at)->toBeNull()
        ->and($builds[3]->refresh()->artifact_pruned_at)->toBeNull();

    $this->artisan('forest:artifacts-prune')
        ->expectsOutputToContain('0 build(s) pruned')
        ->assertSuccessful();
});

it('leaves no temp upload file behind when an upload exceeds max_upload_bytes', function () {
    config(['builds.artifacts.max_upload_bytes' => 10]);
    request_build(builds_world());
    $job = next_job()->json();

    $this->call('PUT', $job['native']['upload']['url'], [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], str_repeat('x', 64))
        ->assertStatus(413);

    $leftovers = is_dir($this->artifacts)
        ? array_filter(File::allFiles($this->artifacts), fn ($file) => str_contains($file->getFilename(), '.upload-'))
        : [];
    expect($leftovers)->toBe([]);
});
