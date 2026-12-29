<?php

namespace Forest\Network\Domain\Policies;

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Forest\Network\Domain\Models\FirewallRule;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;

final class FirewallRulePolicy
{
    use ChecksOrganizationAccess;

    public function manage(Authenticatable $user, FirewallRule $rule): Response
    {
        return $this->checkOrganizationAccess($user, $rule, 'network.manage', 'network.view');
    }
}
