<?php

namespace Forest\Builds\Http\Channels;

use Forest\Builds\Domain\Models\Build;
use Forest\Builds\Domain\Policies\BuildPolicy;
use Forest\Identity\Contracts\OrganizationAccess;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * private-builds.{buildId}: members of the build's organization with builds.view.
 */
final class BuildChannel
{
    public const NAME = 'builds.{buildId}';

    public function __construct(private readonly OrganizationAccess $access) {}

    public function join(Authenticatable $user, string $buildId): bool
    {
        $organizationId = Build::query()->whereKey($buildId)->value('organization_id');

        return is_string($organizationId) && $this->access->can($user, $organizationId, BuildPolicy::VIEW);
    }
}
