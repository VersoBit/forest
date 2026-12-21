<?php

namespace Forest\Recipes\Domain\Policies;

use Forest\Identity\Contracts\OrganizationAccess;
use Forest\Recipes\Domain\Models\Run;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;

final class RunPolicy
{
    public function __construct(private readonly OrganizationAccess $access) {}

    public function view(Authenticatable $user, Run $run): Response
    {
        return $this->access->can($user, $run->organization_id, 'recipes.view') ? Response::allow() : Response::denyAsNotFound();
    }
}
