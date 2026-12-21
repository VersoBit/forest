<?php

namespace Forest\Providers\Contracts\Data;

use Forest\Providers\Contracts\ProviderType;

final readonly class CredentialSummary
{
    public function __construct(
        public string $id,
        public string $organizationId,
        public string $name,
        public ProviderType $provider,
    ) {}
}
