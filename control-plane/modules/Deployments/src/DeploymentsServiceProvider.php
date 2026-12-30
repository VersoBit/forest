<?php

namespace Forest\Deployments;

use Forest\Alerting\Contracts\AlertTypes;
use Forest\Alerting\Contracts\Severity;
use Forest\Builds\Events\BuildCancelled;
use Forest\Builds\Events\BuildFailed;
use Forest\Builds\Events\BuildOutputReceived;
use Forest\Builds\Events\BuildSucceeded;
use Forest\Config\Contracts\Reconcilable;
use Forest\Deployments\Application\Jobs\EvaluateReleaseWatches;
use Forest\Deployments\Application\Jobs\ReconcileDeployments;
use Forest\Deployments\Application\Listeners\DeployOnPush;
use Forest\Deployments\Application\Listeners\DeploySplitSitesFirst;
use Forest\Deployments\Application\Listeners\ForgetDeletedResources;
use Forest\Deployments\Application\Listeners\HandleBuildEvents;
use Forest\Deployments\Application\Listeners\HandleCommandOutcome;
use Forest\Deployments\Application\Listeners\RecordBuildOutput;
use Forest\Deployments\Application\Listeners\RecordCommandOutput;
use Forest\Deployments\Application\Listeners\RedeployOnPortChange;
use Forest\Deployments\Application\Listeners\RestoreLostSecrets;
use Forest\Deployments\Application\Listeners\ResumeWaitingDeployments;
use Forest\Deployments\Application\Listeners\WatchLiveReleases;
use Forest\Deployments\Contracts\ConfigReleases;
use Forest\Deployments\Contracts\DeploymentBadges;
use Forest\Deployments\Contracts\DeploymentDirectory;
use Forest\Deployments\Contracts\DeploymentTrigger;
use Forest\Deployments\Contracts\FunctionSources;
use Forest\Deployments\Contracts\LiveReleases;
use Forest\Deployments\Contracts\RetainedBuilds;
use Forest\Deployments\Contracts\RetainedImages;
use Forest\Deployments\Domain\Policies\DeploymentPermissions;
use Forest\Deployments\Events\DeploymentFailed;
use Forest\Deployments\Events\DeploymentStarted;
use Forest\Deployments\Events\DeploymentSucceeded;
use Forest\Deployments\Events\ReleaseWatchTriggered;
use Forest\Deployments\Http\Channels\DeploymentChannel;
use Forest\Deployments\Http\Channels\SiteDeploymentsChannel;
use Forest\Deployments\Infrastructure\ActionDeploymentTrigger;
use Forest\Deployments\Infrastructure\Config\DeploymentsReconciler;
use Forest\Deployments\Infrastructure\DeploymentSiteFields;
use Forest\Deployments\Infrastructure\EloquentConfigReleases;
use Forest\Deployments\Infrastructure\EloquentDeploymentBadges;
use Forest\Deployments\Infrastructure\EloquentDeploymentDirectory;
use Forest\Deployments\Infrastructure\EloquentLiveReleases;
use Forest\Deployments\Infrastructure\EloquentRetainedBuilds;
use Forest\Deployments\Infrastructure\EloquentRetainedImages;
use Forest\Deployments\Infrastructure\NoFunctionSources;
use Forest\Fleet\Events\AgentSecretsMissing;
use Forest\Fleet\Events\CommandFailed;
use Forest\Fleet\Events\CommandFinished;
use Forest\Fleet\Events\CommandOutputReceived;
use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Role;
use Forest\Identity\Events\OrganizationDeleted;
use Forest\Insights\Events\IssueOpened;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Limits\Events\ServiceOomKilled;
use Forest\Limits\Events\ServiceRestartLoop;
use Forest\Sites\Contracts\SiteResourceExtension;
use Forest\Sites\Events\SiteDeleted;
use Forest\Sites\Events\SiteTargetFailed;
use Forest\Sites\Events\SiteTargetReady;
use Forest\Sites\Events\SiteTargetsChanged;
use Forest\Sites\Events\SiteUpdated;
use Forest\SourceControl\Events\PushReceived;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;

class DeploymentsServiceProvider extends ModuleServiceProvider
{
    /**
     * Contract => implementation bindings exposed to other modules.
     *
     * @var array<class-string, class-string>
     */
    public array $singletons = [
        DeploymentDirectory::class => EloquentDeploymentDirectory::class,
        DeploymentBadges::class => EloquentDeploymentBadges::class,
        LiveReleases::class => EloquentLiveReleases::class,
        RetainedBuilds::class => EloquentRetainedBuilds::class,
        RetainedImages::class => EloquentRetainedImages::class,
        FunctionSources::class => NoFunctionSources::class,
    ];

    /**
     * @var array<class-string, class-string>
     */
    public array $bindings = [
        DeploymentTrigger::class => ActionDeploymentTrigger::class,
        ConfigReleases::class => EloquentConfigReleases::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/deployments.php', 'deployments');

        $this->app->tag([DeploymentSiteFields::class], SiteResourceExtension::TAG);

        // forest.yaml: units.<u>.deploy (strategy, health check, watch).
        $this->app->tag([DeploymentsReconciler::class], Reconcilable::TAG);
    }

    protected function bootModule(): void
    {
        $registry = $this->app->make(PermissionRegistry::class);
        $registry->register(DeploymentPermissions::VIEW, [Role::Admin, Role::Developer, Role::Viewer], 'View deployments, their output and releases', 'deployments');
        $registry->register(DeploymentPermissions::CREATE, [Role::Admin, Role::Developer], 'Deploy sites and cancel queued or waiting deployments', 'deployments');
        $registry->register(DeploymentPermissions::ROLLBACK, [Role::Admin, Role::Developer], 'Roll sites back to an earlier release', 'deployments');
        $registry->register(DeploymentPermissions::MANAGE, [Role::Admin, Role::Developer], 'Change deployment strategy, health checks, retention, push-to-deploy and deploy hooks', 'deployments');

        $types = $this->app->make(AlertTypes::class);
        $types->register('deployments.failed', 'Deployment failed', 'Deployments', Severity::Critical);
        $types->register('deployments.rolled_back', 'Site rolled back', 'Deployments', Severity::Warning);
        $types->register(ReleaseWatchTriggered::ALERT_TYPE, 'Release unhealthy after going live (not rolled back)', 'Deployments', Severity::Critical);

        Event::listen(CommandFinished::class, [HandleCommandOutcome::class, 'handleFinished']);
        Event::listen(CommandFailed::class, [HandleCommandOutcome::class, 'handleFailed']);
        Event::listen(CommandOutputReceived::class, RecordCommandOutput::class);
        Event::listen(AgentSecretsMissing::class, RestoreLostSecrets::class);
        Event::listen(BuildSucceeded::class, [HandleBuildEvents::class, 'succeeded']);
        Event::listen(BuildFailed::class, [HandleBuildEvents::class, 'failed']);
        Event::listen(BuildCancelled::class, [HandleBuildEvents::class, 'cancelled']);
        Event::listen(BuildOutputReceived::class, RecordBuildOutput::class);
        Event::listen(PushReceived::class, DeployOnPush::class);
        Event::listen(SiteUpdated::class, RedeployOnPortChange::class);
        Event::listen(DeploymentFailed::class, [DeploySplitSitesFirst::class, 'onStackFailed']);
        Event::listen(DeploymentSucceeded::class, [DeploySplitSitesFirst::class, 'onSucceeded']);
        Event::listen(SiteDeleted::class, [ForgetDeletedResources::class, 'siteDeleted']);
        Event::listen([SiteTargetReady::class, SiteTargetFailed::class, SiteTargetsChanged::class], ResumeWaitingDeployments::class);
        Event::listen(OrganizationDeleted::class, [ForgetDeletedResources::class, 'organizationDeleted']);
        Event::listen(DeploymentSucceeded::class, [WatchLiveReleases::class, 'succeeded']);
        Event::listen(DeploymentStarted::class, [WatchLiveReleases::class, 'started']);
        Event::listen(ServiceOomKilled::class, [WatchLiveReleases::class, 'oomKilled']);
        Event::listen(ServiceRestartLoop::class, [WatchLiveReleases::class, 'restartLoop']);
        Event::listen(IssueOpened::class, [WatchLiveReleases::class, 'issueOpened']);

        Broadcast::channel(DeploymentChannel::NAME, DeploymentChannel::class);
        Broadcast::channel(SiteDeploymentsChannel::NAME, SiteDeploymentsChannel::class);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->job(new ReconcileDeployments)->everyMinute()->name('deployments:reconcile')->withoutOverlapping();
            $schedule->job(new EvaluateReleaseWatches)->everyThirtySeconds()->name('deployments:watch')->withoutOverlapping();
        });
    }
}
