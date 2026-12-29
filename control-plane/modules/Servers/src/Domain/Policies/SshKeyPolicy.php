<?php

namespace Forest\Servers\Domain\Policies;

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Forest\Servers\Domain\Models\SshKey;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;

final class SshKeyPolicy
{
    use ChecksOrganizationAccess;

    public function delete(Authenticatable $user, SshKey $key): Response
    {
        return $this->checkOrganizationAccess($user, $key, 'ssh_keys.manage', 'servers.view');
    }
}
