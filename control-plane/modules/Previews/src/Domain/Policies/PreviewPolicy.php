<?php

namespace Forest\Previews\Domain\Policies;

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Previews and preview settings. Resources of other organizations are hidden (404), never merely forbidden.
 */
final class PreviewPolicy
{
    use ChecksOrganizationAccess;

    /** Previews of the organization's projects, their URLs and access credentials. */
    public const VIEW = 'previews.view';

    /** Settings, approving a fork's pull request, redeploying and deleting previews. */
    public const MANAGE = 'previews.manage';

    public function view(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, self::VIEW, self::VIEW);
    }

    public function manage(Authenticatable $user, Model $model): Response
    {
        return $this->checkOrganizationAccess($user, $model, self::MANAGE, self::VIEW);
    }
}
