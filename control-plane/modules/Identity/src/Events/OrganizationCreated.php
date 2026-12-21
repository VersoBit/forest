<?php

namespace Forest\Identity\Events;

use Illuminate\Foundation\Events\Dispatchable;

final class OrganizationCreated
{
    use Dispatchable;

    public function __construct(public string $organizationId, public string $ownerId) {}
}
