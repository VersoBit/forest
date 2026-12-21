<?php

namespace Forest\Network\Application\Listeners;

use Forest\Network\Application\Actions\EnsureDefaultFirewallRules;
use Forest\Network\Application\ApplyFirewall;
use Forest\Servers\Contracts\ServerDirectory;
use Forest\Servers\Events\ServerProvisioned;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * A freshly provisioned server gets its default rules (22, plus 80/443 when it serves HTTP) applied.
 */
final class SeedFirewallOnProvisioning implements ShouldQueue
{
    public function __construct(
        private readonly ServerDirectory $servers,
        private readonly EnsureDefaultFirewallRules $defaults,
        private readonly ApplyFirewall $apply,
    ) {}

    public function handle(ServerProvisioned $event): void
    {
        $server = $this->servers->find($event->serverId);

        if (! $server) {
            return;
        }

        ($this->defaults)($server);
        ($this->apply)($server->id);
    }
}
