<?php

namespace Forest\Telemetry;

use Forest\Alerting\Contracts\AlertTypes;
use Forest\Alerting\Contracts\Severity;
use Forest\Deployments\Events\ReleaseActivated;
use Forest\Fleet\Events\AgentEnrolled;
use Forest\Fleet\Events\AgentVersionChanged;
use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Role;
use Forest\Identity\Events\OrganizationCreated;
use Forest\Identity\Events\OrganizationDeleted;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Servers\Events\ServerProvisioned;
use Forest\Sites\Events\SiteCreated;
use Forest\Sites\Events\SiteDeleted;
use Forest\Sites\Events\SiteTargetsChanged;
use Forest\Sites\Events\SiteUpdated;
use Forest\Telemetry\Application\Console\ProvisionGrafanaCommand;
use Forest\Telemetry\Application\Http\EvaluateHttpTraffic;
use Forest\Telemetry\Application\Jobs\AnalyzeHttpTraffic;
use Forest\Telemetry\Application\Jobs\DispatchPendingTelemetry;
use Forest\Telemetry\Application\Jobs\RefreshGeoDatabases;
use Forest\Telemetry\Application\Listeners\ConfigureTelemetryOnEnrollment;
use Forest\Telemetry\Application\Listeners\ConfigureTelemetryOnProvisioned;
use Forest\Telemetry\Application\Listeners\ForgetDeletedSiteTraffic;
use Forest\Telemetry\Application\Listeners\ForgetOrganizationTelemetry;
use Forest\Telemetry\Application\Listeners\ProvisionGrafanaForOrganization;
use Forest\Telemetry\Application\Listeners\ReconfigureAfterAgentUpgrade;
use Forest\Telemetry\Application\Listeners\ReconfigureOnLogSourceChanges;
use Forest\Telemetry\Application\Listeners\ReconfigureOnReleaseActivated;
use Forest\Telemetry\Application\Listeners\ReconfigureOnSiteChanges;
use Forest\Telemetry\Contracts\AccessLogCounts;
use Forest\Telemetry\Contracts\AccessLogs;
use Forest\Telemetry\Contracts\Annotations;
use Forest\Telemetry\Contracts\LogMetrics;
use Forest\Telemetry\Contracts\LogsQuery;
use Forest\Telemetry\Contracts\MetricsBackend;
use Forest\Telemetry\Contracts\RequestIdLinking;
use Forest\Telemetry\Contracts\ServerSites;
use Forest\Telemetry\Contracts\TelemetryConfigurator;
use Forest\Telemetry\Contracts\TelemetryLinks;
use Forest\Telemetry\Contracts\TracesQuery;
use Forest\Telemetry\Infrastructure\AgentTelemetryConfigurator;
use Forest\Telemetry\Infrastructure\DefaultTelemetryLinks;
use Forest\Telemetry\Infrastructure\Geo\GeoDatabases;
use Forest\Telemetry\Infrastructure\Grafana\GrafanaAnnotations;
use Forest\Telemetry\Infrastructure\Grafana\GrafanaClient;
use Forest\Telemetry\Infrastructure\LokiAccessLogCounts;
use Forest\Telemetry\Infrastructure\LokiAccessLogs;
use Forest\Telemetry\Infrastructure\LokiLogMetrics;
use Forest\Telemetry\Infrastructure\LokiLogsQuery;
use Forest\Telemetry\Infrastructure\Metrics\MimirBackend;
use Forest\Telemetry\Infrastructure\Metrics\VictoriaMetricsBackend;
use Forest\Telemetry\Infrastructure\NullServerSites;
use Forest\Telemetry\Infrastructure\SettingsRequestIdLinking;
use Forest\Telemetry\Infrastructure\TempoTracesQuery;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;

class TelemetryServiceProvider extends ModuleServiceProvider
{
    /**
     * Contract => implementation bindings exposed to other modules.
     *
     * @var array<class-string, class-string>
     */
    public array $singletons = [
        TelemetryLinks::class => DefaultTelemetryLinks::class,
        RequestIdLinking::class => SettingsRequestIdLinking::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/telemetry.php', 'telemetry');

        // Clients read config on resolution (cheap), so config changes (tests, settings) apply immediately.
        $this->app->bind(MetricsBackend::class, fn () => config('telemetry.metrics.backend') === 'mimir'
            ? MimirBackend::fromConfig()
            : VictoriaMetricsBackend::fromConfig());
        $this->app->bind(LogsQuery::class, fn () => LokiLogsQuery::fromConfig());
        $this->app->bind(LogMetrics::class, fn () => LokiLogMetrics::fromConfig());
        $this->app->bind(TracesQuery::class, fn () => TempoTracesQuery::fromConfig());
        $this->app->bind(GrafanaClient::class, fn () => GrafanaClient::fromConfig());
        $this->app->bind(Annotations::class, GrafanaAnnotations::class);
        $this->app->bind(TelemetryConfigurator::class, AgentTelemetryConfigurator::class);
        $this->app->bind(AccessLogs::class, LokiAccessLogs::class);
        $this->app->bind(AccessLogCounts::class, LokiAccessLogCounts::class);

        // Sites registers before Telemetry and binds its own ServerSites; only fill the gap.
        $this->app->singletonIf(ServerSites::class, NullServerSites::class);
        $this->app->singleton(GeoDatabases::class);
    }

    protected function bootModule(): void
    {
        $registry = $this->app->make(PermissionRegistry::class);
        $registry->register('telemetry.view', [Role::Admin, Role::Developer, Role::Viewer], 'View server metrics, logs and traces', 'telemetry');
        $registry->register('telemetry.manage', [Role::Admin], 'Configure telemetry endpoints and provision Grafana', 'telemetry');

        // HTTP analytics (docs/plans/network/http.md), the default rule pack's "HTTP" area.
        $types = $this->app->make(AlertTypes::class);
        $types->register(EvaluateHttpTraffic::ALERT_ERRORS, 'Spike of 5xx responses on a site', 'HTTP', Severity::Warning, 'Review logs');
        $types->register(EvaluateHttpTraffic::ALERT_SLOW, 'Slow endpoint (p95 above the site\'s threshold)', 'HTTP', Severity::Warning, 'Review the issue');
        $types->register(EvaluateHttpTraffic::ALERT_BANDWIDTH, 'Monthly bandwidth threshold reached', 'HTTP', Severity::Warning, 'Review traffic');
        $types->register(EvaluateHttpTraffic::ALERT_SCANNER, 'Surge of scanner and attack requests', 'HTTP', Severity::Warning, 'Review threats');

        Event::listen(AgentEnrolled::class, ConfigureTelemetryOnEnrollment::class);
        Event::listen(AgentVersionChanged::class, ReconfigureAfterAgentUpgrade::class);
        Event::listen(ReleaseActivated::class, ReconfigureOnReleaseActivated::class);
        Event::listen(ServerProvisioned::class, ConfigureTelemetryOnProvisioned::class);
        Event::listen(OrganizationCreated::class, ProvisionGrafanaForOrganization::class);
        Event::listen(OrganizationDeleted::class, ForgetOrganizationTelemetry::class);
        Event::listen([SiteCreated::class, SiteTargetsChanged::class, SiteDeleted::class], ReconfigureOnSiteChanges::class);
        Event::listen(SiteUpdated::class, ReconfigureOnLogSourceChanges::class);
        Event::listen(SiteDeleted::class, ForgetDeletedSiteTraffic::class);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->job(new DispatchPendingTelemetry)->everyMinute()->name('telemetry:pending-configure')->withoutOverlapping();
            $schedule->job(new AnalyzeHttpTraffic('evaluate'))->everyFiveMinutes()->name('telemetry:http-evaluate')->withoutOverlapping();
            $schedule->job(new AnalyzeHttpTraffic('bandwidth'))->everyTenMinutes()->name('telemetry:http-bandwidth')->withoutOverlapping();
            $schedule->job(new RefreshGeoDatabases)->dailyAt('04:17')->name('telemetry:geoip')->withoutOverlapping();
        });

        if ($this->app->runningInConsole()) {
            $this->commands([ProvisionGrafanaCommand::class]);
        }
    }
}
