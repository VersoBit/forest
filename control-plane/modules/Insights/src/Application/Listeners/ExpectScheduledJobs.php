<?php

namespace Forest\Insights\Application\Listeners;

use Forest\Insights\Application\HeartbeatTracker;
use Forest\Processes\Events\SchedulesApplied;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Keeps heartbeat monitors in step with the schedule sets Processes applies to servers.
 */
final class ExpectScheduledJobs implements ShouldQueue
{
    public function __construct(private readonly HeartbeatTracker $heartbeats) {}

    public function handle(SchedulesApplied $event): void
    {
        $this->heartbeats->expect($event->organizationId, $event->serverId, $event->jobs);
    }
}
