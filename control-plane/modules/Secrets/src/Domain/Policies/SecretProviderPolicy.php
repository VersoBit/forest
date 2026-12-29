<?php

namespace Forest\Secrets\Domain\Policies;

use Forest\Identity\Contracts\ChecksOrganizationAccess;
use Forest\Secrets\Domain\Models\SecretProvider;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Providers are seen with secrets.view (names, types, status; never credentials) and changed with
 * secrets.providers.manage (admins: whoever edits an endpoint decides where stored credentials go).
 */
final class SecretProviderPolicy
{
    use ChecksOrganizationAccess;

    public function view(Authenticatable $user, SecretProvider $provider): Response
    {
        return $this->checkOrganizationAccess($user, $provider, SecretPolicy::VIEW, SecretPolicy::VIEW);
    }

    public function manage(Authenticatable $user, SecretProvider $provider): Response
    {
        return $this->checkOrganizationAccess($user, $provider, SecretPolicy::PROVIDERS_MANAGE, SecretPolicy::VIEW);
    }
}
