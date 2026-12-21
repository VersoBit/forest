<?php

namespace Forest\Deployments\Http\Channels;

use Forest\Deployments\Domain\Models\Deployment;
use Forest\Deployments\Domain\Policies\DeploymentPermissions;
use Forest\Identity\Contracts\OrganizationAccess;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * private-deployments.{deploymentId}: members of the deployment's organization with deployments.view.
 */
final class DeploymentChannel
{
    public const NAME = 'deployments.{deploymentId}';

    public function __construct(private readonly OrganizationAccess $access) {}

    public function join(Authenticatable $user, string $deploymentId): bool
    {
        $organizationId = Deployment::query()->whereKey($deploymentId)->value('organization_id');

        return is_string($organizationId) && $this->access->can($user, $organizationId, DeploymentPermissions::VIEW);
    }
}
