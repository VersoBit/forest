<?php

namespace Forest\Deployments\Http\Channels;

use Forest\Deployments\Domain\Policies\DeploymentPermissions;
use Forest\Identity\Contracts\OrganizationAccess;
use Forest\Sites\Contracts\SiteDirectory;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * private-deployments.site.{siteId}: deployment list updates for a site.
 */
final class SiteDeploymentsChannel
{
    public const NAME = 'deployments.site.{siteId}';

    public function __construct(
        private readonly OrganizationAccess $access,
        private readonly SiteDirectory $sites,
    ) {}

    public function join(Authenticatable $user, string $siteId): bool
    {
        $site = $this->sites->find($siteId);

        return $site !== null && $this->access->can($user, $site->organizationId, DeploymentPermissions::VIEW);
    }
}
