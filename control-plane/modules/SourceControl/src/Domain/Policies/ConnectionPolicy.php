<?php

namespace Forest\SourceControl\Domain\Policies;

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Forest\SourceControl\Domain\Models\Connection;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;

final class ConnectionPolicy
{
    use ChecksOrganizationAccess;

    public function view(Authenticatable $user, Connection $connection): Response
    {
        return $this->checkOrganizationAccess($user, $connection, 'source_control.view', 'source_control.view');
    }

    public function delete(Authenticatable $user, Connection $connection): Response
    {
        return $this->checkOrganizationAccess($user, $connection, 'source_control.manage', 'source_control.view');
    }
}
