<?php

use Forest\Deployments\Contracts\RetainedBuilds;
use Forest\Deployments\Domain\Enums\DeploymentStatus;
use Forest\Deployments\Domain\Enums\ReleaseStatus;
use Forest\Deployments\Domain\Enums\Trigger;
use Forest\Deployments\Domain\Models\Deployment;
use Forest\Deployments\Domain\Models\Release;
use Illuminate\Support\Str;

function retained_build_release(string $siteId, ReleaseStatus $status, ?string $buildId): Release
{
    return Release::query()->create([
        'id' => strtolower((string) Str::ulid()),
        'organization_id' => strtolower((string) Str::ulid()),
        'site_id' => $siteId,
        'deployment_id' => strtolower((string) Str::ulid()),
        'build_id' => $buildId,
        'status' => $status,
    ]);
}

function retained_build_deployment(string $siteId, DeploymentStatus $status, ?string $buildId, int $number): Deployment
{
    return Deployment::query()->create([
        'id' => strtolower((string) Str::ulid()),
        'organization_id' => strtolower((string) Str::ulid()),
        'site_id' => $siteId,
        'site_slug' => 'shop',
        'number' => $number,
        'trigger' => Trigger::Manual,
        'status' => $status,
        'build_id' => $buildId,
    ]);
}

it('lists builds protected by pending/active releases and in-flight deployments, scoped by site', function () {
    $siteA = strtolower((string) Str::ulid());
    $siteB = strtolower((string) Str::ulid());

    $pendingRel = strtolower((string) Str::ulid());
    $activeRel = strtolower((string) Str::ulid());
    $inactiveRel = strtolower((string) Str::ulid());
    $failedRel = strtolower((string) Str::ulid());
    $prunedRel = strtolower((string) Str::ulid());
    $otherSiteRel = strtolower((string) Str::ulid());

    retained_build_release($siteA, ReleaseStatus::Pending, $pendingRel);
    retained_build_release($siteA, ReleaseStatus::Active, $activeRel);
    retained_build_release($siteA, ReleaseStatus::Inactive, $inactiveRel);
    retained_build_release($siteA, ReleaseStatus::Failed, $failedRel);
    retained_build_release($siteA, ReleaseStatus::Pruned, $prunedRel);
    retained_build_release($siteB, ReleaseStatus::Active, $otherSiteRel);

    $queued = strtolower((string) Str::ulid());
    $waiting = strtolower((string) Str::ulid());
    $building = strtolower((string) Str::ulid());
    $deploying = strtolower((string) Str::ulid());
    $succeeded = strtolower((string) Str::ulid());
    $failed = strtolower((string) Str::ulid());
    $cancelled = strtolower((string) Str::ulid());

    retained_build_deployment($siteA, DeploymentStatus::Queued, $queued, 1);
    retained_build_deployment($siteA, DeploymentStatus::Waiting, $waiting, 2);
    retained_build_deployment($siteA, DeploymentStatus::Building, $building, 3);
    retained_build_deployment($siteA, DeploymentStatus::Deploying, $deploying, 4);
    retained_build_deployment($siteA, DeploymentStatus::Succeeded, $succeeded, 5);
    retained_build_deployment($siteA, DeploymentStatus::Failed, $failed, 6);
    retained_build_deployment($siteA, DeploymentStatus::Cancelled, $cancelled, 7);

    $all = app(RetainedBuilds::class)->protectedBuildIds();
    $scopedA = app(RetainedBuilds::class)->protectedBuildIds($siteA);
    $scopedB = app(RetainedBuilds::class)->protectedBuildIds($siteB);

    expect($all)->toEqualCanonicalizing([$pendingRel, $activeRel, $otherSiteRel, $queued, $waiting, $building, $deploying])
        ->and($scopedA)->toEqualCanonicalizing([$pendingRel, $activeRel, $queued, $waiting, $building, $deploying])
        ->and($scopedB)->toBe([$otherSiteRel]);
});
