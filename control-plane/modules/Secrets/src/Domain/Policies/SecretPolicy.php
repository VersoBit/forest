<?php

namespace Forest\Secrets\Domain\Policies;

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Forest\Secrets\Domain\Models\Secret;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;

final class SecretPolicy
{
    use ChecksOrganizationAccess;

    /** Names, metadata, versions (no values), access log, usage. */
    public const VIEW = 'secrets.view';

    /** Read values of non-sensitive secrets (with a recent re-authentication in the browser). */
    public const REVEAL = 'secrets.reveal';

    /** Create, change values, roll back, disable versions, delete. */
    public const MANAGE = 'secrets.manage';

    /** Add, edit, test and delete external secret providers (their credentials and endpoints): admins only. */
    public const PROVIDERS_MANAGE = 'secrets.providers.manage';

    public function view(Authenticatable $user, Secret $secret): Response
    {
        return $this->checkOrganizationAccess($user, $secret, self::VIEW, self::VIEW);
    }

    public function reveal(Authenticatable $user, Secret $secret): Response
    {
        return $this->checkOrganizationAccess($user, $secret, self::REVEAL, self::VIEW);
    }

    public function manage(Authenticatable $user, Secret $secret): Response
    {
        return $this->checkOrganizationAccess($user, $secret, self::MANAGE, self::VIEW);
    }
}
