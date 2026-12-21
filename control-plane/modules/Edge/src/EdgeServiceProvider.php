<?php

namespace Forest\Edge;

use Forest\Alerting\Contracts\AlertTypes;
use Forest\Alerting\Contracts\Severity;
use Forest\Config\Contracts\Reconcilable;
use Forest\Deployments\Events\DeploymentRolledBack;
use Forest\Deployments\Events\DeploymentSucceeded;
use Forest\Edge\Application\CertificateInstaller;
use Forest\Edge\Application\CloudflareRateLimits;
use Forest\Edge\Application\EdgeChanges;
use Forest\Edge\Application\Jobs\CheckCertificateExpiry;
use Forest\Edge\Application\Jobs\PurgeCloudflareCache;
use Forest\Edge\Application\Jobs\RecheckDomainVerification;
use Forest\Edge\Application\Jobs\ReconcileCloudflareTunnels;
use Forest\Edge\Application\Jobs\ReconcilePreviewRecords;
use Forest\Edge\Application\Jobs\SyncCloudflareDns;
use Forest\Edge\Application\Listeners\ForgetDeletedOrganization;
use Forest\Edge\Application\Listeners\ForgetDeletedServer;
use Forest\Edge\Application\Listeners\HandleEdgeCommandOutcome;
use Forest\Edge\Application\Listeners\ReactToSiteChanges;
use Forest\Edge\Application\Listeners\ReapplyAfterAgentUpgrade;
use Forest\Edge\Application\Listeners\ReapplyOnRequestIdLinking;
use Forest\Edge\Application\PathMounts;
use Forest\Edge\Contracts\DnsCheck;
use Forest\Edge\Contracts\DomainRecords;
use Forest\Edge\Contracts\EdgeRoutes;
use Forest\Edge\Contracts\PreviewDomains;
use Forest\Edge\Contracts\TailnetSites;
use Forest\Edge\Events\CertificateInstallFailed;
use Forest\Edge\Events\CertificateIssued;
use Forest\Edge\Events\DomainAdded;
use Forest\Edge\Events\DomainRemoved;
use Forest\Edge\Infrastructure\CloudflareOriginPolicy;
use Forest\Edge\Infrastructure\Config\EdgeReconciler;
use Forest\Edge\Infrastructure\Dns\DnsResolver;
use Forest\Edge\Infrastructure\Dns\DohResolver;
use Forest\Edge\Infrastructure\Dns\StreamTlsProbe;
use Forest\Edge\Infrastructure\Dns\SystemResolver;
use Forest\Edge\Infrastructure\Dns\TlsProbe;
use Forest\Edge\Infrastructure\EloquentDomainRecords;
use Forest\Edge\Infrastructure\EloquentEdgeRoutes;
use Forest\Edge\Infrastructure\EloquentPreviewDomains;
use Forest\Edge\Infrastructure\EloquentSiteDomains;
use Forest\Edge\Infrastructure\EloquentTailnetSites;
use Forest\Edge\Infrastructure\ResolverDnsCheck;
use Forest\Edge\Infrastructure\RouteCompiler;
use Forest\Fleet\Contracts\AgentGateway;
use Forest\Fleet\Events\AgentVersionChanged;
use Forest\Fleet\Events\CommandFailed;
use Forest\Fleet\Events\CommandFinished;
use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Role;
use Forest\Identity\Events\OrganizationDeleted;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Network\Contracts\WebOriginPolicy;
use Forest\Processes\Contracts\OctaneRouting;
use Forest\Processes\Events\OctaneRoutingChanged;
use Forest\Servers\Contracts\ServerDirectory;
use Forest\Servers\Events\ServerDeleted;
use Forest\Sites\Contracts\SiteDirectory;
use Forest\Sites\Contracts\SiteDomains;
use Forest\Sites\Events\ComposeServiceExtracted;
use Forest\Sites\Events\ComposeServicesUnpublished;
use Forest\Sites\Events\SiteCreated;
use Forest\Sites\Events\SiteDeleted;
use Forest\Sites\Events\SiteTargetsChanged;
use Forest\Sites\Events\SiteUpdated;
use Forest\Telemetry\Events\RequestIdLinkingChanged;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Event;

class EdgeServiceProvider extends ModuleServiceProvider
{
    /**
     * Contract => implementation bindings exposed to other modules.
     * Edge registers after Sites, so its SiteDomains binding replaces Sites' null implementation.
     *
     * @var array<class-string, class-string>
     */
    public array $singletons = [
        // Origin lock-down of servers behind Cloudflare (Network compiles it into the firewall).
        WebOriginPolicy::class => CloudflareOriginPolicy::class,
        SiteDomains::class => EloquentSiteDomains::class,
        DnsCheck::class => ResolverDnsCheck::class,
        DomainRecords::class => EloquentDomainRecords::class,
        TlsProbe::class => StreamTlsProbe::class,
        TailnetSites::class => EloquentTailnetSites::class,
    ];

    /**
     * @var array<class-string, class-string>
     */
    public array $bindings = [
        // Uses the request-scoped audit log.
        PreviewDomains::class => EloquentPreviewDomains::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/edge.php', 'edge');

        $this->app->tag([EdgeReconciler::class], Reconcilable::TAG);

        $this->app->bind(RouteCompiler::class, fn ($app) => new RouteCompiler(
            $app->make(SiteDirectory::class),
            $app->make(ServerDirectory::class),
            $app->make(OctaneRouting::class),
            config('edge.acme_email') ?: null,
            config('edge.acme_ca') ?: null,
            (string) config('edge.test_domain_tls', 'acme'),
        ));

        $this->app->bind(EdgeRoutes::class, fn ($app) => new EloquentEdgeRoutes(
            $app->make(RouteCompiler::class),
            $app->make(AgentGateway::class),
            $app->make(ServerDirectory::class),
            (int) config('edge.apply_delay_seconds', 2),
            (int) config('edge.apply_timeout_seconds', 120),
            (string) config('edge.test_domain_tls', 'acme'),
        ));

        $this->app->singleton(DnsResolver::class, fn ($app) => config('edge.dns.resolver') === 'system'
            ? new SystemResolver
            : new DohResolver($app->make(HttpFactory::class), (string) config('edge.dns.doh_url'), (int) config('edge.dns.timeout_seconds', 3)));

        $this->app->bind(CertificateInstaller::class, fn ($app) => new CertificateInstaller(
            $app->make(AgentGateway::class),
            $app->make(EdgeChanges::class),
            (int) config('edge.cert_install_timeout_seconds', 60),
        ));
    }

    protected function bootModule(): void
    {
        $registry = $this->app->make(PermissionRegistry::class);
        $registry->register('edge.view', [Role::Admin, Role::Developer, Role::Viewer], 'View domains, certificates and routing rules', 'edge');
        $registry->register('edge.manage', [Role::Admin, Role::Developer], 'Manage domains, certificates, redirects, security rules and load balancers', 'edge');
        $registry->register('edge.dns.manage', [Role::Admin], 'Manage DNS provider credentials for DNS-01 certificates and generated domains', 'edge');

        $types = $this->app->make(AlertTypes::class);
        $types->register(CertificateInstallFailed::ALERT_TYPE, 'Certificate install failed', 'Edge', Severity::Critical, 'Inspect certificate');
        $types->register('edge.certificate_expiring', 'Certificate expires in 14, 7 or 1 days', 'Edge', Severity::Warning, 'Inspect certificate');
        $types->register(CertificateIssued::ALERT_TYPE, 'Certificate installed', 'Edge', Severity::Info);

        Event::listen(SiteCreated::class, [ReactToSiteChanges::class, 'created']);
        Event::listen(SiteUpdated::class, [ReactToSiteChanges::class, 'updated']);
        Event::listen(SiteTargetsChanged::class, [ReactToSiteChanges::class, 'targetsChanged']);
        Event::listen(SiteDeleted::class, [ReactToSiteChanges::class, 'deleted']);
        Event::listen(ComposeServiceExtracted::class, [ReactToSiteChanges::class, 'extracted']);
        Event::listen(ComposeServicesUnpublished::class, [ReactToSiteChanges::class, 'unpublished']);
        Event::listen(OctaneRoutingChanged::class, [ReactToSiteChanges::class, 'octaneRoutingChanged']);
        Event::listen(ServerDeleted::class, ForgetDeletedServer::class);
        Event::listen(RequestIdLinkingChanged::class, ReapplyOnRequestIdLinking::class);
        // Cloudflare DNS follows the domains (records Forest created only).
        Event::listen(DomainAdded::class, fn (DomainAdded $event) => SyncCloudflareDns::domain($event->domainId));
        Event::listen(DomainRemoved::class, fn (DomainRemoved $event) => SyncCloudflareDns::forget($event->domainId));
        // Its Cloudflare rate limit rule goes with it.
        Event::listen(DomainRemoved::class, fn (DomainRemoved $event) => app(CloudflareRateLimits::class)->resyncFor($event->organizationId, $event->name));
        // A function's domain is how other servers reach its paths (edge mounts).
        Event::listen(DomainAdded::class, fn (DomainAdded $event) => app(PathMounts::class)->functionChanged($event->siteId));
        Event::listen(DomainRemoved::class, fn (DomainRemoved $event) => app(PathMounts::class)->functionChanged($event->siteId));

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->job(new ReconcileCloudflareTunnels)->everyFiveMinutes()->name('edge:cloudflare-tunnels')->withoutOverlapping();
            $schedule->job(new CheckCertificateExpiry)->hourlyAt(17)->name('edge:certificate-expiry')->withoutOverlapping();
            $schedule->job(new ReconcilePreviewRecords)->everyTenMinutes()->name('edge:preview-records')->withoutOverlapping();
            $schedule->job(new RecheckDomainVerification)->everyFiveMinutes()->name('edge:domain-verification')->withoutOverlapping();
        });
        // Visitors get the new release: purge the site's names at Cloudflare after deploys and rollbacks.
        Event::listen(DeploymentSucceeded::class, fn (DeploymentSucceeded $event) => PurgeCloudflareCache::dispatch($event->siteId));
        Event::listen(DeploymentRolledBack::class, fn (DeploymentRolledBack $event) => PurgeCloudflareCache::dispatch($event->siteId));
        Event::listen(AgentVersionChanged::class, ReapplyAfterAgentUpgrade::class);
        Event::listen(OrganizationDeleted::class, ForgetDeletedOrganization::class);
        Event::listen(CommandFinished::class, [HandleEdgeCommandOutcome::class, 'handleFinished']);
        Event::listen(CommandFailed::class, [HandleEdgeCommandOutcome::class, 'handleFailed']);
    }
}
