<?php

namespace Forest\Identity\Contracts;

use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Shared organization-scoped policy check: resources of other organizations are hidden (404), resources the caller's
 * organization may see but not act on are forbidden (403).
 */
trait ChecksOrganizationAccess
{
    public function __construct(private readonly OrganizationAccess $access) {}

    private function checkOrganizationAccess(Authenticatable $user, string|Model $resource, string $permission, string $view): Response
    {
        $organizationId = $resource instanceof Model ? (string) $resource->getAttribute('organization_id') : $resource;

        if (! $this->access->can($user, $organizationId, $view)) {
            return Response::denyAsNotFound();
        }

        return $this->access->can($user, $organizationId, $permission) ? Response::allow() : Response::deny();
    }
}
