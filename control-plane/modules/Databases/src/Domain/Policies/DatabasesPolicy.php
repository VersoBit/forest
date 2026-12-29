<?php

namespace Forest\Databases\Domain\Policies;

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * One policy for every organization-scoped Databases model (they all carry organization_id).
 * Resources of other organizations are hidden (404), never merely forbidden.
 */
final class DatabasesPolicy
{
    use ChecksOrganizationAccess;

    public const VIEW = 'databases.view';

    public const MANAGE = 'databases.manage';

    public const REVEAL = 'databases.credentials.reveal';

    public const RESTORE = 'databases.restore';

    public const STORAGE = 'databases.storage.manage';

    public function view(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, self::VIEW, self::VIEW);
    }

    public function manage(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, self::MANAGE, self::VIEW);
    }

    public function reveal(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, self::REVEAL, self::VIEW);
    }

    public function restore(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, self::RESTORE, self::VIEW);
    }

    public function manageStorage(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, self::STORAGE, self::VIEW);
    }
}
