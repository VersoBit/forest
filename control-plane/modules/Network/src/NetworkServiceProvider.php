<?php

namespace Forest\Network;

use Forest\Alerting\Contracts\AlertTypes;
use Forest\Alerting\Contracts\Severity;
use Forest\Fleet\Contracts\AgentRequests;
use Forest\Fleet\Events\AgentCameOnline;
use Forest\Fleet\Events\AgentVersionChanged;
use Forest\Fleet\Events\CommandFailed;
use Forest\Fleet\Events\CommandFinished;
use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Role;
use Forest\Identity\Events\OrganizationDeleted;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Network\Application\Actions\RecordNetworkObservation;
use Forest\Network\Application\ConfigureEbpf;
use Forest\Network\Application\Jobs\CheckEbpfAlerts;
use Forest\Network\Application\Jobs\ConvergeProtection;
use Forest\Network\Application\Listeners\ForgetDeletedOrganization;
use Forest\Network\Application\Listeners\ForgetDeletedServer;
use Forest\Network\Application\Listeners\HandleCommandOutcome;
use Forest\Network\Application\Listeners\HandleEbpfOutcome;
use Forest\Network\Application\Listeners\HandleProtectionOutcome;
use Forest\Network\Application\Listeners\HandleTailscaleOutcome;
use Forest\Network\Application\Listeners\ReconfigureConnections;
use Forest\Network\Application\Listeners\ReconvergeProtection;
use Forest\Network\Application\Listeners\SeedFirewallOnProvisioning;
use Forest\Network\Application\ProtectionGuards;
use Forest\Network\Application\Tailscale;
use Forest\Network\Contracts\BlockableAddresses;
use Forest\Network\Contracts\Firewalls;
use Forest\Network\Contracts\PrivateNetwork as PrivateNetworkContract;
use Forest\Network\Contracts\Tailnet;
use Forest\Network\Contracts\WebOriginPolicy;
use Forest\Network\Domain\Models\FirewallRule;
use Forest\Network\Domain\Models\IpBlock;
use Forest\Network\Domain\Models\PrivateNetwork;
use Forest\Network\Domain\Policies\FirewallRulePolicy;
use Forest\Network\Domain\Policies\PrivateNetworkPolicy;
use Forest\Network\Events\FirewallApplied;
use Forest\Network\Events\FirewallApplyFailed;
use Forest\Network\Events\IpBlockSuspended;
use Forest\Network\Events\PrivateNetworkChanged;
use Forest\Network\Infrastructure\AgentRequests\NetworkObserved;
use Forest\Network\Infrastructure\AgentRequests\ProtectionObserved;
use Forest\Network\Infrastructure\EloquentPrivateNetwork;
use Forest\Network\Infrastructure\NoWebOriginPolicy;
use Forest\Network\Infrastructure\QueuedFirewalls;
use Forest\Servers\Events\ServerDeleted;
use Forest\Servers\Events\ServerProvisioned;
use Forest\Servers\Events\ServerUpdated;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

class NetworkServiceProvider extends ModuleServiceProvider
{
    /**
     * Contract => implementation bindings exposed to other modules.
     *
     * @var array<class-string, class-string>
     */
    public array $singletons = [
        PrivateNetworkContract::class => EloquentPrivateNetwork::class,
        Firewalls::class => QueuedFirewalls::class,
        Tailnet::class => Tailscale::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/network.php', 'network');
        // Edge replaces this for servers behind Cloudflare (origin lock-down).
        $this->app->singletonIf(WebOriginPolicy::class, NoWebOriginPolicy::class);
        // Not a singleton: the guards memoize the organization's protected addresses for one request / job.
        $this->app->bind(BlockableAddresses::class, ProtectionGuards::class);
    }

    protected function bootModule(): void
    {
        Gate::policy(PrivateNetwork::class, PrivateNetworkPolicy::class);
        Gate::policy(FirewallRule::class, FirewallRulePolicy::class);

        $registry = $this->app->make(PermissionRegistry::class);
        $registry->register('network.view', [Role::Admin, Role::Developer, Role::Viewer], 'View firewalls, private networks and load balancers', 'network');
        $registry->register('network.manage', [Role::Admin, Role::Developer], 'Manage firewall rules and private networks', 'network');
        $registry->register('network.protect', [Role::Admin], 'Block IP addresses and configure SSH auto-ban', 'network');
        $registry->register('network.ebpf', [Role::Admin], 'Turn the eBPF probe (TCP and DNS insights) on or off on servers', 'network');
        $registry->register('network.tailscale', [Role::Admin], 'Manage the Tailscale auth key and put servers on the tailnet', 'network');

        $types = $this->app->make(AlertTypes::class);
        $types->register(FirewallApplyFailed::ALERT_TYPE, 'Firewall apply failed', 'Network', Severity::Critical);
        $types->register(FirewallApplied::ALERT_TYPE, 'Firewall applied again', 'Network', Severity::Info);
        // Connections (docs/plans/network/connections.md).
        $types->register(RecordNetworkObservation::ALERT_CONNTRACK, 'Connection tracking table near full', 'Network', Severity::Warning, 'Review connections');
        $types->register(RecordNetworkObservation::ALERT_EXPOSED, 'Port reachable from the internet', 'Network', Severity::Warning, 'Review open ports');
        $types->register(RecordNetworkObservation::ALERT_WIREGUARD, 'WireGuard peer not connected', 'Network', Severity::Warning, 'Check the private network');
        $types->register(RecordNetworkObservation::ALERT_LATENCY, 'Latency spike or unreachable peer', 'Network', Severity::Warning, 'Review latency');

        // The agent's network collector, once a minute per server.
        $this->app->make(AgentRequests::class)->register('net.observed', NetworkObserved::class);
        $types->register(IpBlockSuspended::ALERT_TYPE, 'Block lifted: it covers a protected address', 'Network', Severity::Warning);

        Event::listen(CommandFinished::class, [HandleCommandOutcome::class, 'handleFinished']);
        Event::listen(CommandFailed::class, [HandleCommandOutcome::class, 'handleFailed']);
        Event::listen(ServerProvisioned::class, SeedFirewallOnProvisioning::class);
        Event::listen(ServerDeleted::class, ForgetDeletedServer::class);
        Event::listen(PrivateNetworkChanged::class, [ReconfigureConnections::class, 'handleNetworkChanged']);
        Event::listen(AgentVersionChanged::class, [ReconfigureConnections::class, 'handleAgentVersion']);

        // Protection (docs/plans/network/protection.md).
        $this->app->make(AgentRequests::class)->register('net.protection.observed', ProtectionObserved::class);
        Event::listen(CommandFinished::class, [HandleProtectionOutcome::class, 'handleFinished']);
        Event::listen(CommandFailed::class, [HandleProtectionOutcome::class, 'handleFailed']);
        Event::listen(AgentVersionChanged::class, [HandleProtectionOutcome::class, 'handleUpgrade']);
        Event::listen(ServerProvisioned::class, [ReconvergeProtection::class, 'provisioned']);
        Event::listen(ServerUpdated::class, [ReconvergeProtection::class, 'updated']);
        Event::listen(PrivateNetworkChanged::class, [ReconvergeProtection::class, 'network']);
        Event::listen(AgentCameOnline::class, [ReconvergeProtection::class, 'online']);
        // eBPF (docs/plans/network/ebpf.md).
        $types->register(CheckEbpfAlerts::ALERT_DNS, 'DNS failures spike', 'Network', Severity::Warning, 'Review DNS');
        $types->register(CheckEbpfAlerts::ALERT_RETRANSMITS, 'TCP retransmit spike', 'Network', Severity::Warning, 'Review TCP health');
        Event::listen(CommandFinished::class, [HandleEbpfOutcome::class, 'handleFinished']);
        Event::listen(CommandFailed::class, [HandleEbpfOutcome::class, 'handleFailed']);
        Event::listen(AgentVersionChanged::class, [HandleEbpfOutcome::class, 'handleUpgrade']);
        Event::listen(AgentCameOnline::class, [HandleEbpfOutcome::class, 'handleOnline']);

        // Tailscale (docs/plans/TAILSCALE.md).
        Event::listen(CommandFinished::class, [HandleTailscaleOutcome::class, 'handleFinished']);
        Event::listen(CommandFailed::class, [HandleTailscaleOutcome::class, 'handleFailed']);
        Event::listen(OrganizationDeleted::class, ForgetDeletedOrganization::class);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->call(fn () => IpBlock::query()->where('expires_at', '<', now()->subDays((int) config('network.protection.retention_days', 7)))->delete())
                ->dailyAt('03:40')->name('network:prune-blocks')->withoutOverlapping();
            $schedule->job(new ConvergeProtection)->everyTenMinutes()->name('network:converge-protection')->withoutOverlapping();
            $schedule->job(new CheckEbpfAlerts)->everyMinute()->name('network:ebpf-alerts')->withoutOverlapping();
            $schedule->call(fn () => app(ConfigureEbpf::class)->converge())->everyTenMinutes()->name('network:converge-ebpf')->withoutOverlapping();
        });
    }
}
