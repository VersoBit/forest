<?php

namespace Forest\Config\Domain\Policies;

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Config sources and runs. Resources of other organizations are hidden (404), never merely forbidden.
 */
final class ConfigPolicy
{
    use ChecksOrganizationAccess;

    /** Validate, plan, export, read runs. */
    public const VIEW = 'config.view';

    /** Create runs (apply), cancel them, connect / enable / disable the source. */
    public const APPLY = 'config.apply';

    /** Approve runs with risky changes. */
    public const APPROVE = 'config.approve';

    /** `allow_destroy`: delete databases and volumes the file removed. */
    public const DESTROY = 'config.destroy';

    public function view(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, self::VIEW, self::VIEW);
    }

    public function apply(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, self::APPLY, self::VIEW);
    }

    public function approve(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, self::APPROVE, self::VIEW);
    }
}
