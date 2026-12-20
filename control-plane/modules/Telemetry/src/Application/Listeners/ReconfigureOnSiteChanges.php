<?php

namespace Forest\Telemetry\Application\Listeners;

use Forest\Sites\Events\SiteCreated;
use Forest\Sites\Events\SiteDeleted;
use Forest\Sites\Events\SiteTargetsChanged;
use Forest\Telemetry\Contracts\TelemetryConfigurator;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * telemetry.configure carries each server's site list (slug → site id); resend it when that list changes.
 */
final class ReconfigureOnSiteChanges implements ShouldQueue
{
    public function __construct(private readonly TelemetryConfigurator $configurator) {}

    public function handle(SiteCreated|SiteTargetsChanged|SiteDeleted $event): void
    {
        $serverIds = match (true) {
            $event instanceof SiteTargetsChanged => [...$event->added, ...$event->removed],
            default => $event->serverIds,
        };

        foreach (array_unique($serverIds) as $serverId) {
            $this->configurator->reconfigure($serverId);
        }
    }
}
