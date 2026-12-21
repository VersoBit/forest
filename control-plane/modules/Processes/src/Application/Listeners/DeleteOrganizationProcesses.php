<?php

namespace Forest\Processes\Application\Listeners;

use Forest\Identity\Events\OrganizationDeleted;
use Forest\Processes\Domain\Models\Daemon;
use Forest\Processes\Domain\Models\OctaneRoute;
use Forest\Processes\Domain\Models\Schedule;
use Forest\Processes\Domain\Models\ServerState;
use Forest\Processes\Domain\Models\Worker;

final class DeleteOrganizationProcesses
{
    public function handle(OrganizationDeleted $event): void
    {
        foreach ([Worker::class, Daemon::class, Schedule::class, ServerState::class, OctaneRoute::class] as $model) {
            $model::query()->where('organization_id', $event->organizationId)->delete();
        }
    }
}
