<?php

namespace Forest\Recovery\Application;

use Forest\Servers\Contracts\Data\ServerData;

/**
 * Shared summary shape for the recovery dry runs ({@see ServerRecoveryPlanner}, {@see SiteMovePlanner}).
 */
abstract class RecoveryPlanner
{
    /** @return array{id: string, name: string, ipv4: ?string, ipv6: ?string, status: string} */
    protected static function server(ServerData $server): array
    {
        return ['id' => $server->id, 'name' => $server->name, 'ipv4' => $server->ipv4, 'ipv6' => $server->ipv6, 'status' => $server->status->value];
    }
}
