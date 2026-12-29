<?php

namespace Forest\Network\Domain\Policies;

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Forest\Network\Domain\Models\PrivateNetwork;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;

final class PrivateNetworkPolicy
{
    use ChecksOrganizationAccess;

    public function view(Authenticatable $user, PrivateNetwork $network): Response
    {
        return $this->checkOrganizationAccess($user, $network->organization_id, 'network.view', 'network.view');
    }

    public function manage(Authenticatable $user, PrivateNetwork $network): Response
    {
        return $this->checkOrganizationAccess($user, $network->organization_id, 'network.manage', 'network.view');
    }
}
