<?php

namespace Forest\Deployments\Infrastructure;

use Forest\Deployments\Domain\Enums\ReleaseStatus;
use Forest\Deployments\Domain\Enums\Strategy;
use Forest\Deployments\Domain\Models\Release;
use Forest\Deployments\Domain\Models\SiteSettings;
use Forest\Sites\Contracts\SiteDirectory;
use Forest\Sites\Contracts\SiteResourceExtension;

/**
 * Adds `strategy`, `current_release` and `release_watch` (rollback after a release goes live) to the public site API
 * resource.
 */
final class DeploymentSiteFields implements SiteResourceExtension
{
    public function __construct(private readonly SiteDirectory $sites) {}

    public function fields(array $siteIds): array
    {
        if ($siteIds === []) {
            return [];
        }

        $settings = SiteSettings::query()->whereIn('site_id', $siteIds)->get()->keyBy('site_id');
        $current = Release::query()->whereIn('site_id', $siteIds)->where('status', ReleaseStatus::Active)->get()->keyBy('site_id');
        $fields = [];

        foreach ($siteIds as $siteId) {
            $strategy = $settings->get($siteId)?->strategy;

            if ($strategy === null) {
                $site = $this->sites->find($siteId);
                $strategy = $site ? Strategy::default($site->runtime) : null;
            }

            $fields[$siteId] = [
                'strategy' => $strategy?->value,
                'current_release' => $current->get($siteId)?->toApi(),
                'release_watch' => $settings->get($siteId)?->watch() ?? ['enabled' => false],
            ];
        }

        return $fields;
    }
}
