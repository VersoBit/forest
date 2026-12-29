<?php

namespace Forest\Network\Infrastructure;

use Forest\Network\Contracts\Data\PrivateNetworkMembership;
use Forest\Network\Contracts\PrivateNetwork;
use Forest\Network\Domain\Enums\ApplyStatus;
use Forest\Network\Domain\Models\PrivateNetworkMember;

final class EloquentPrivateNetwork implements PrivateNetwork
{
    public function networksOf(string $serverId): array
    {
        return PrivateNetworkMember::query()
            ->with('network')
            ->where('server_id', $serverId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (PrivateNetworkMember $member) => new PrivateNetworkMembership(
                networkId: $member->network_id,
                name: $member->network->name,
                interface: $member->network->interface,
                address: $member->address,
                cidr: $member->network->cidr,
                applied: $member->status === ApplyStatus::Applied,
            ))
            ->values()
            ->all();
    }
}
