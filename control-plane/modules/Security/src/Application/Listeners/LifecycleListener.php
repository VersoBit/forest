<?php

namespace Forest\Security\Application\Listeners;

use Forest\Identity\Events\OrganizationDeleted;
use Forest\Security\Application\Actions\StartAudit;
use Forest\Security\Domain\Models\Audit;
use Forest\Security\Domain\Models\FixRun;
use Forest\Servers\Contracts\ServerDirectory;
use Forest\Servers\Events\ServerDeleted;
use Forest\Servers\Events\ServerProvisioned;

/**
 * A freshly provisioned server is audited at once; deleted servers and organizations take their reports with them.
 */
final class LifecycleListener
{
    public function __construct(
        private readonly StartAudit $start,
        private readonly ServerDirectory $servers,
    ) {}

    public function provisioned(ServerProvisioned $event): void
    {
        if ($server = $this->servers->find($event->serverId)) {
            ($this->start)($server, 'provisioned');
        }
    }

    public function serverDeleted(ServerDeleted $event): void
    {
        Audit::query()->where('server_id', $event->serverId)->delete();
        FixRun::query()->where('server_id', $event->serverId)->delete();
    }

    public function organizationDeleted(OrganizationDeleted $event): void
    {
        Audit::query()->where('organization_id', $event->organizationId)->delete();
        FixRun::query()->where('organization_id', $event->organizationId)->delete();
    }
}
