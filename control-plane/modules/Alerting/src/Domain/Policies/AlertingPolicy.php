<?php

namespace Forest\Alerting\Domain\Policies;

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Organization-scoped policy for channels and rules: viewing needs alerting.view, changes need
 * alerting.manage; records of other organizations are reported as not found.
 */
abstract class AlertingPolicy
{
    use ChecksOrganizationAccess;

    public function view(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, 'alerting.view', 'alerting.view');
    }

    public function update(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, 'alerting.manage', 'alerting.view');
    }

    public function delete(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, 'alerting.manage', 'alerting.view');
    }
}
