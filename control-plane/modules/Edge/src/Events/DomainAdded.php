<?php

namespace Forest\Edge\Events;

use Illuminate\Foundation\Events\Dispatchable;

final class DomainAdded
{
    use Dispatchable;

    public function __construct(
        public string $domainId,
        public string $siteId,
        public string $organizationId,
        public string $name,
        public bool $primary,
    ) {}
}
