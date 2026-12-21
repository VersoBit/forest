<?php

namespace Forest\Identity\Events;

use Illuminate\Foundation\Events\Dispatchable;

final class MemberJoined
{
    use Dispatchable;

    public function __construct(public string $organizationId, public string $userId, public string $role) {}
}
