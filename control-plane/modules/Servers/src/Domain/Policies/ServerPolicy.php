<?php

namespace Forest\Servers\Domain\Policies;

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Forest\Servers\Domain\Models\Server;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;

final class ServerPolicy
{
    use ChecksOrganizationAccess;

    public function view(Authenticatable $user, Server $server): Response
    {
        return $this->checkOrganizationAccess($user, $server, 'servers.view', 'servers.view');
    }

    public function update(Authenticatable $user, Server $server): Response
    {
        return $this->checkOrganizationAccess($user, $server, 'servers.manage', 'servers.view');
    }

    public function delete(Authenticatable $user, Server $server): Response
    {
        return $this->checkOrganizationAccess($user, $server, 'servers.delete', 'servers.view');
    }
}
