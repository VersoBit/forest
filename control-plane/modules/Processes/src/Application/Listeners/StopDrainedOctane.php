<?php

namespace Forest\Processes\Application\Listeners;

use Forest\Edge\Events\EdgeApplied;
use Forest\Processes\Application\OctaneRoutes;
use Forest\Processes\Application\ServerConverger;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Disable ordering: a draining Octane stops only once the server's edge runs a config that no longer
 * proxies the site to it (and no pending one does).
 */
final class StopDrainedOctane implements ShouldQueue
{
    public function __construct(
        private readonly OctaneRoutes $octane,
        private readonly ServerConverger $converger,
    ) {}

    public function handle(EdgeApplied $event): void
    {
        if ($this->octane->drained($event->serverId)) {
            $this->converger->schedule($event->serverId);
        }
    }
}
