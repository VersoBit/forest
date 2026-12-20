<?php

namespace Forest\Network\Application\Listeners;

use Forest\Network\Application\Actions\RemoveNetworkMember;
use Forest\Network\Domain\Models\FirewallRule;
use Forest\Network\Domain\Models\FirewallState;
use Forest\Network\Domain\Models\IpBlock;
use Forest\Network\Domain\Models\NetworkObservation;
use Forest\Network\Domain\Models\PrivateNetworkMember;
use Forest\Network\Domain\Models\ProtectionState;
use Forest\Network\Domain\Models\TailscaleNode;
use Forest\Servers\Events\ServerDeleted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Drops a deleted server's firewall, its latest network report, its Tailscale node and removes it from its private networks (re-applying the rest).
 */
final class ForgetDeletedServer implements ShouldQueue
{
    public function __construct(private readonly RemoveNetworkMember $remove) {}

    public function handle(ServerDeleted $event): void
    {
        FirewallRule::query()->where('server_id', $event->serverId)->where('organization_id', $event->organizationId)->delete();
        FirewallState::query()->where('server_id', $event->serverId)->where('organization_id', $event->organizationId)->delete();
        NetworkObservation::query()->where('server_id', $event->serverId)->where('organization_id', $event->organizationId)->delete();
        IpBlock::query()->where('server_id', $event->serverId)->where('organization_id', $event->organizationId)->delete();
        ProtectionState::query()->where('server_id', $event->serverId)->where('organization_id', $event->organizationId)->delete();
        TailscaleNode::query()->where('server_id', $event->serverId)->where('organization_id', $event->organizationId)->delete();

        PrivateNetworkMember::query()
            ->with('network')
            ->where('server_id', $event->serverId)
            ->where('organization_id', $event->organizationId)
            ->get()
            ->each(fn (PrivateNetworkMember $member) => ($this->remove)($member, serverGone: true));
    }
}
