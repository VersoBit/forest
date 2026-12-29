<?php

namespace Forest\Insights\Domain\Policies;

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Issues, thresholds and heartbeat monitors: `insights.view` to see, `insights.manage` to change.
 * Records of other organizations are reported as not found.
 */
final class OrganizationScopedPolicy
{
    use ChecksOrganizationAccess;

    public function view(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, 'insights.view', 'insights.view');
    }

    public function update(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, 'insights.manage', 'insights.view');
    }

    public function delete(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, 'insights.manage', 'insights.view');
    }
}
