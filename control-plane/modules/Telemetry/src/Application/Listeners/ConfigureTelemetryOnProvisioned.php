<?php

namespace Forest\Telemetry\Application\Listeners;

use Forest\Servers\Events\ServerProvisioned;
use Forest\Telemetry\Contracts\TelemetryConfigurator;
use Forest\Telemetry\Domain\Models\PendingConfiguration;
use Illuminate\Contracts\Queue\ShouldQueue;

final class ConfigureTelemetryOnProvisioned implements ShouldQueue
{
    public function __construct(private readonly TelemetryConfigurator $configurator) {}

    public function handle(ServerProvisioned $event): void
    {
        PendingConfiguration::query()->whereKey($event->serverId)->delete();
        $this->configurator->reconfigure($event->serverId);
    }
}
