<?php

namespace Forest\Telemetry\Application\Listeners;

use Forest\Fleet\Events\AgentVersionChanged;
use Forest\Telemetry\Contracts\TelemetryConfigurator;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * A new agent version may understand log source fields its predecessor had stripped (kind, multiline): resend.
 */
final class ReconfigureAfterAgentUpgrade implements ShouldQueue
{
    public function __construct(private readonly TelemetryConfigurator $configurator) {}

    public function handle(AgentVersionChanged $event): void
    {
        if ($event->serverId !== null) {
            $this->configurator->reconfigure($event->serverId);
        }
    }
}
