<?php

namespace Forest\Sites\Domain\Policies;

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Forest\Sites\Domain\Models\Site;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;

final class SitePolicy
{
    use ChecksOrganizationAccess;

    public function view(Authenticatable $user, Site $site): Response
    {
        return $this->checkOrganizationAccess($user, $site, 'sites.view', 'sites.view');
    }

    public function update(Authenticatable $user, Site $site): Response
    {
        return $this->checkOrganizationAccess($user, $site, 'sites.manage', 'sites.view');
    }

    public function delete(Authenticatable $user, Site $site): Response
    {
        return $this->checkOrganizationAccess($user, $site, 'sites.delete', 'sites.view');
    }

    public function revealEnvironment(Authenticatable $user, Site $site): Response
    {
        return $this->checkOrganizationAccess($user, $site, 'sites.env.view', 'sites.view');
    }

    public function updateEnvironment(Authenticatable $user, Site $site): Response
    {
        return $this->checkOrganizationAccess($user, $site, 'sites.env.manage', 'sites.view');
    }

    public function runCommands(Authenticatable $user, Site $site): Response
    {
        return $this->checkOrganizationAccess($user, $site, 'sites.commands.run', 'sites.view');
    }
}
