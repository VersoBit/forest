<?php

namespace Forest\Deployments\Infrastructure;

use Forest\Deployments\Contracts\RetainedBuilds;
use Forest\Deployments\Domain\Enums\DeploymentStatus;
use Forest\Deployments\Domain\Enums\ReleaseStatus;
use Forest\Deployments\Domain\Models\Deployment;
use Forest\Deployments\Domain\Models\Release;

final class EloquentRetainedBuilds implements RetainedBuilds
{
    public function protectedBuildIds(?string $siteId = null): array
    {
        $fromReleases = Release::query()
            ->whereIn('status', [ReleaseStatus::Pending, ReleaseStatus::Active])
            ->whereNotNull('build_id')
            ->when($siteId !== null, fn ($q) => $q->where('site_id', $siteId))
            ->distinct()
            ->pluck('build_id')
            ->all();

        $fromDeployments = Deployment::query()
            ->whereIn('status', [DeploymentStatus::Queued, ...DeploymentStatus::occupying()])
            ->whereNotNull('build_id')
            ->when($siteId !== null, fn ($q) => $q->where('site_id', $siteId))
            ->distinct()
            ->pluck('build_id')
            ->all();

        return array_values(array_unique(array_map('strval', [...$fromReleases, ...$fromDeployments])));
    }
}
