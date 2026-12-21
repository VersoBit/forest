<?php

namespace Forest\Processes\Infrastructure;

use Forest\Processes\Contracts\OctaneRouting;
use Forest\Processes\Domain\Enums\OctaneRouteStatus;
use Forest\Processes\Domain\Models\OctaneRoute;

final class EloquentOctaneRouting implements OctaneRouting
{
    public function listeningPort(string $siteId, string $serverId): ?int
    {
        $port = OctaneRoute::query()
            ->where('site_id', $siteId)
            ->where('server_id', $serverId)
            ->where('status', OctaneRouteStatus::Listening)
            ->value('port');

        return $port !== null ? (int) $port : null;
    }
}
