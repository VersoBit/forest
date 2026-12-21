<?php

namespace Forest\Sites;

use Forest\Config\Contracts\Reconcilable;
use Forest\Fleet\Events\AgentVersionChanged;
use Forest\Fleet\Events\CommandFailed;
use Forest\Fleet\Events\CommandFinished;
use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Role;
use Forest\Identity\Events\OrganizationDeleted;
use Forest\Insights\Contracts\SiteNameResolver;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Limits\Contracts\CapacitySources;
use Forest\Projects\Events\ServiceLinked;
use Forest\Servers\Events\ServerDeleted;
use Forest\Sites\Application\Listeners\ApplyLimitDefaults;
use Forest\Sites\Application\Listeners\DeleteOrganizationSites;
use Forest\Sites\Application\Listeners\DetachSourceConnection;
use Forest\Sites\Application\Listeners\HandleCommandOutcome;
use Forest\Sites\Application\Listeners\ReapplyFpmPools;
use Forest\Sites\Application\Listeners\RecordComposeStatus;
use Forest\Sites\Application\Listeners\RemoveServerTargets;
use Forest\Sites\Contracts\ComposeInspector;
use Forest\Sites\Contracts\ComposeServiceExtraction;
use Forest\Sites\Contracts\ComposeSites;
use Forest\Sites\Contracts\SecretVariables;
use Forest\Sites\Contracts\SiteDeploySettings;
use Forest\Sites\Contracts\SiteDirectory;
use Forest\Sites\Contracts\SiteDomains;
use Forest\Sites\Contracts\SiteEnvironments;
use Forest\Sites\Contracts\SiteFactory;
use Forest\Sites\Contracts\SiteHeaders;
use Forest\Sites\Contracts\SiteLimits;
use Forest\Sites\Contracts\SiteRelocation;
use Forest\Sites\Domain\Models\Site;
use Forest\Sites\Domain\Policies\SitePolicy;
use Forest\Sites\Infrastructure\ActionSiteFactory;
use Forest\Sites\Infrastructure\ActionSiteLimits;
use Forest\Sites\Infrastructure\ActionSiteRelocation;
use Forest\Sites\Infrastructure\Compose\EloquentComposeServiceExtraction;
use Forest\Sites\Infrastructure\Compose\EloquentComposeSites;
use Forest\Sites\Infrastructure\Compose\YamlComposeInspector;
use Forest\Sites\Infrastructure\Config\SitesLaravelReconciler;
use Forest\Sites\Infrastructure\Config\SitesReconciler;
use Forest\Sites\Infrastructure\EloquentServerSites;
use Forest\Sites\Infrastructure\EloquentSiteDeploySettings;
use Forest\Sites\Infrastructure\EloquentSiteDirectory;
use Forest\Sites\Infrastructure\EloquentSiteEnvironments;
use Forest\Sites\Infrastructure\EloquentSiteHeaders;
use Forest\Sites\Infrastructure\EloquentSiteNameResolver;
use Forest\Sites\Infrastructure\NullSiteDomains;
use Forest\Sites\Infrastructure\PatternSecretVariables;
use Forest\Sites\Infrastructure\SitesCapacity;
use Forest\SourceControl\Events\ConnectionDeleted;
use Forest\Telemetry\Contracts\ServerSites;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

class SitesServiceProvider extends ModuleServiceProvider
{
    /**
     * Contract => implementation bindings exposed to other modules.
     *
     * @var array<class-string, class-string>
     */
    public array $singletons = [
        SiteDirectory::class => EloquentSiteDirectory::class,
        SiteHeaders::class => EloquentSiteHeaders::class,
        SiteDeploySettings::class => EloquentSiteDeploySettings::class,
        SecretVariables::class => PatternSecretVariables::class,
        SiteEnvironments::class => EloquentSiteEnvironments::class,
        SiteFactory::class => ActionSiteFactory::class,
        SiteLimits::class => ActionSiteLimits::class,
        SiteRelocation::class => ActionSiteRelocation::class,
        ComposeInspector::class => YamlComposeInspector::class,
        ComposeSites::class => EloquentComposeSites::class,
        ComposeServiceExtraction::class => EloquentComposeServiceExtraction::class,
        // Insights and Telemetry register later and only fill these when unbound.
        SiteNameResolver::class => EloquentSiteNameResolver::class,
        ServerSites::class => EloquentServerSites::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/sites.php', 'sites');

        // forest.yaml: the unit fields, env and deploy hooks of app units.
        $this->app->tag([SitesReconciler::class, SitesLaravelReconciler::class], Reconcilable::TAG);

        // Edge owns domains and rebinds this (it boots after Sites).
        if (! $this->app->bound(SiteDomains::class)) {
            $this->app->singleton(SiteDomains::class, NullSiteDomains::class);
        }
    }

    protected function bootModule(): void
    {
        Gate::policy(Site::class, SitePolicy::class);
        // New sites placed outside production start with that environment's default limits.
        Event::listen(ServiceLinked::class, ApplyLimitDefaults::class);
        // Sites' and compose services' limits in servers' capacity views.
        $this->app->make(CapacitySources::class)->register(SitesCapacity::class);

        $registry = $this->app->make(PermissionRegistry::class);
        $registry->register('sites.view', [Role::Admin, Role::Developer, Role::Viewer], 'View sites, their settings and command history', 'sites');
        $registry->register('sites.create', [Role::Admin, Role::Developer], 'Create sites', 'sites');
        $registry->register('sites.manage', [Role::Admin, Role::Developer], 'Change site settings, servers, deploy scripts and Laravel toggles', 'sites');
        $registry->register('sites.delete', [Role::Admin], 'Delete sites', 'sites');
        $registry->register('sites.env.view', [Role::Admin, Role::Developer], 'Reveal site environment variables', 'sites');
        $registry->register('sites.env.manage', [Role::Admin, Role::Developer], 'Edit site environment variables', 'sites');
        $registry->register('sites.compose.policy', [Role::Admin], 'Allow privileged Docker Compose files (host namespaces, capabilities, host mounts)', 'sites');
        $registry->register('sites.commands.run', [Role::Admin, Role::Developer], 'Run commands in a site on its servers', 'sites');

        Event::listen(CommandFinished::class, [HandleCommandOutcome::class, 'handleFinished']);
        Event::listen(CommandFailed::class, [HandleCommandOutcome::class, 'handleFailed']);
        Event::listen(CommandFinished::class, [RecordComposeStatus::class, 'handleFinished']);
        Event::listen(CommandFailed::class, [RecordComposeStatus::class, 'handleFailed']);
        Event::listen(ServerDeleted::class, RemoveServerTargets::class);
        Event::listen(AgentVersionChanged::class, ReapplyFpmPools::class);
        Event::listen(OrganizationDeleted::class, DeleteOrganizationSites::class);
        Event::listen(ConnectionDeleted::class, DetachSourceConnection::class);

        // A log source's start-of-record pattern is kept as written (a trailing space can be part of it); its path is
        // validated untrimmed.
        TrimStrings::skipWhen(fn (Request $request) => $request->isMethod('PUT') && $request->is('sites/*/log-sources', 'api/v1/sites/*/log-sources'));
    }
}
