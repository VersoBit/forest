<?php

namespace Forest\Identity\Application\Actions;

use Forest\Identity\Contracts\OrganizationAccess;
use Forest\Identity\Contracts\Role;
use Forest\Identity\Domain\Models\User;
use Forest\Identity\Infrastructure\SpatieOrganizationAccess;
use Spatie\Permission\PermissionRegistrar;

/**
 * Sets the member's single role within an organization.
 */
final class AssignRole
{
    public function __construct(
        private readonly PermissionRegistrar $registrar,
        private readonly OrganizationAccess $access,
    ) {}

    public function __invoke(User $user, string $organizationId, ?Role $role): void
    {
        $previous = $this->registrar->getPermissionsTeamId();
        $this->registrar->setPermissionsTeamId($organizationId);

        try {
            $user->unsetRelation('roles')->unsetRelation('permissions');
            $user->syncRoles($role ? [$role->value] : []);
        } finally {
            $this->registrar->setPermissionsTeamId($previous);
            $user->unsetRelation('roles')->unsetRelation('permissions');
        }

        if ($this->access instanceof SpatieOrganizationAccess) {
            $this->access->flush();
        }
    }
}
