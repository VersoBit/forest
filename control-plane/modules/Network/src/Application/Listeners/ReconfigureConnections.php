<?php

namespace Forest\Network\Application\Listeners;

use Forest\Fleet\Events\AgentVersionChanged;
use Forest\Network\Application\ConfigureConnections;
use Forest\Network\Events\PrivateNetworkChanged;
use Forest\Servers\Contracts\ServerDirectory;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Re-sends net.connections.configure when what it names changed: a private network (every server of the organization:
 * peers and their addresses), or the agent (an upgrade may have brought `net.connections`). The agent's reports also
 * re-check it hourly (NetworkObserved), which picks up new databases.
 */
final class ReconfigureConnections implements ShouldQueue
{
    public function __construct(
        private readonly ConfigureConnections $configure,
        private readonly ServerDirectory $servers,
    ) {}

    public function handleNetworkChanged(PrivateNetworkChanged $event): void
    {
        foreach ($this->servers->forOrganization($event->organizationId, activeOnly: true) as $server) {
            ($this->configure)($server->id);
        }
    }

    public function handleAgentVersion(AgentVersionChanged $event): void
    {
        if ($event->serverId !== null) {
            ($this->configure)($event->serverId, force: true);
        }
    }
}
