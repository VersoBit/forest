<?php

namespace Forest\Servers\Application\Listeners;

use Forest\Fleet\Events\AgentCameOnline;
use Forest\Fleet\Events\AgentRevoked;
use Forest\Fleet\Events\AgentWentOffline;
use Forest\Servers\Domain\Models\Server;
use Forest\Servers\Events\ServerUpdated;

final class BroadcastConnectivity
{
    public function handle(AgentWentOffline|AgentCameOnline|AgentRevoked $event): void
    {
        $server = $event->serverId ? Server::query()->find($event->serverId) : null;

        if ($server) {
            ServerUpdated::dispatch($server->id, $server->status->value, $server->status_message, $server->provision_command_id, $event instanceof AgentCameOnline);
        }
    }
}
