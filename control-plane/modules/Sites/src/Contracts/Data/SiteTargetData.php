<?php

namespace Forest\Sites\Contracts\Data;

use Forest\Sites\Contracts\TargetRole;
use Forest\Sites\Contracts\TargetStatus;

final readonly class SiteTargetData
{
    public function __construct(
        public string $id,
        public string $siteId,
        public string $serverId,
        public TargetRole $role,
        public TargetStatus $status,
        /** Why preparation failed (when $status is Failed). */
        public ?string $statusMessage = null,
    ) {}

    public function isLeader(): bool
    {
        return $this->role === TargetRole::Leader;
    }
}
