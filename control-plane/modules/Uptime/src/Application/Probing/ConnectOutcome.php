<?php

namespace Forest\Uptime\Application\Probing;

use Forest\Uptime\Domain\Enums\ErrorKind;

final readonly class ConnectOutcome
{
    public function __construct(
        public bool $ok,
        public ?int $connectMs = null,
        public ?ErrorKind $errorKind = null,
        public ?string $error = null,
    ) {}
}
