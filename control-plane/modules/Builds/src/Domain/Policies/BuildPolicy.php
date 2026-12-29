<?php

namespace Forest\Builds\Domain\Policies;

use Forest\Builds\Domain\Models\Build;
use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;

final class BuildPolicy
{
    use ChecksOrganizationAccess;

    public const VIEW = 'builds.view';

    public const MANAGE = 'builds.manage';

    public function view(Authenticatable $user, Build $build): Response
    {
        return $this->checkOrganizationAccess($user, $build, self::VIEW, self::VIEW);
    }

    public function cancel(Authenticatable $user, Build $build): Response
    {
        return $this->checkOrganizationAccess($user, $build, self::MANAGE, self::VIEW);
    }
}
