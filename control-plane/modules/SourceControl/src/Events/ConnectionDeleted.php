<?php

namespace Forest\SourceControl\Events;

use Illuminate\Foundation\Events\Dispatchable;

final class ConnectionDeleted
{
    use Dispatchable;

    public function __construct(
        public string $connectionId,
        public string $organizationId,
        public string $provider,
    ) {}
}
