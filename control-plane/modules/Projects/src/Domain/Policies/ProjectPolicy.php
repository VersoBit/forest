<?php

namespace Forest\Projects\Domain\Policies;

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Forest\Projects\Domain\Models\Project;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;

final class ProjectPolicy
{
    use ChecksOrganizationAccess;

    public const VIEW = 'projects.view';

    public const MANAGE = 'projects.manage';

    public function view(Authenticatable $user, Project $project): Response
    {
        return $this->checkOrganizationAccess($user, $project, self::VIEW, self::VIEW);
    }

    /** Rename, environments, canvas layout, placing new services. */
    public function manage(Authenticatable $user, Project $project): Response
    {
        return $this->checkOrganizationAccess($user, $project, self::MANAGE, self::VIEW);
    }
}
