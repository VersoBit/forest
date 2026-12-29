<?php

namespace Forest\Network\Contracts;

use Forest\Network\Contracts\Data\PrivateNetworkMembership;

/**
 * Private (WireGuard) network addresses of servers, for other modules — e.g. Edge pointing load
 * balancer upstreams or Databases showing a private connection host.
 */
interface PrivateNetwork
{
    /**
     * @return list<PrivateNetworkMembership> oldest network first
     */
    public function networksOf(string $serverId): array;
}
