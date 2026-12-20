<?php

namespace Forest\Network\Infrastructure;

use Forest\Network\Contracts\WebOriginPolicy;

/** Default: web ports follow the server's own rules. */
final class NoWebOriginPolicy implements WebOriginPolicy
{
    public function for(string $serverId): ?array
    {
        return null;
    }
}
