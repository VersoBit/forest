<?php

namespace Forest\Uptime\Domain\Policies;

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Forest\Uptime\Domain\Models\StatusPage;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Monitors: `uptime.view` to see, `uptime.manage` to change. Status pages: `uptime.publish` to change (they make names
 * public). Records of other organizations are reported as not found.
 */
final class UptimePolicy
{
    use ChecksOrganizationAccess;

    public const VIEW = 'uptime.view';

    public const MANAGE = 'uptime.manage';

    public const PUBLISH = 'uptime.publish';

    public function view(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, self::VIEW, self::VIEW);
    }

    public function update(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, $model instanceof StatusPage ? self::PUBLISH : self::MANAGE, self::VIEW);
    }

    public function delete(Authenticatable $user, Model $model): Response
    {
        return $this->update($user, $model);
    }
}
