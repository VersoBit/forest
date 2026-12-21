<?php

namespace Forest\Builds\Domain\Policies;

use Forest\Builds\Domain\Models\Build;
use Forest\Identity\Contracts\OrganizationAccess;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;

final class BuildPolicy
{
    public const VIEW = 'builds.view';

    public const MANAGE = 'builds.manage';

    public function __construct(private readonly OrganizationAccess $access) {}

    public function view(Authenticatable $user, Build $build): Response
    {
        return $this->access->can($user, $build->organization_id, self::VIEW) ? Response::allow() : Response::denyAsNotFound();
    }

    public function cancel(Authenticatable $user, Build $build): Response
    {
        if (! $this->access->can($user, $build->organization_id, self::VIEW)) {
            return Response::denyAsNotFound();
        }

        return $this->access->can($user, $build->organization_id, self::MANAGE) ? Response::allow() : Response::deny();
    }
}
