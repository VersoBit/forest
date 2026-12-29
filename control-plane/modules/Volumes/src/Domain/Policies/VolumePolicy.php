<?php

namespace Forest\Volumes\Domain\Policies;

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * One policy for every organization-scoped Volumes model (volumes, backups, schedules, operations).
 * Resources of other organizations are hidden (404), never merely forbidden.
 */
final class VolumePolicy
{
    use ChecksOrganizationAccess;

    /** Volumes, their usage, attachments and backups. */
    public const VIEW = 'volumes.view';

    /** Create, attach, detach, resize, back up, restore, clone, move and delete. */
    public const MANAGE = 'volumes.manage';

    /** The file browser and downloads: they read the data itself (audited). */
    public const BROWSE = 'volumes.browse';

    public function view(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, self::VIEW, self::VIEW);
    }

    public function manage(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, self::MANAGE, self::VIEW);
    }

    public function browse(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, self::BROWSE, self::VIEW);
    }
}
