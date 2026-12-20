<?php

namespace Forest\Insights;

use Forest\Fleet\Events\InsightsReceived;
use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Role;
use Forest\Identity\Events\OrganizationDeleted;
use Forest\Insights\Application\Jobs\DetectMissedHeartbeats;
use Forest\Insights\Application\Jobs\EvaluateThresholdsJob;
use Forest\Insights\Application\Jobs\PruneInsightsJob;
use Forest\Insights\Application\Listeners\DeleteOrganizationInsights;
use Forest\Insights\Application\Listeners\ExpectScheduledJobs;
use Forest\Insights\Application\Listeners\IngestReceivedInsights;
use Forest\Insights\Contracts\DatabaseIssues;
use Forest\Insights\Contracts\IssueDirectory;
use Forest\Insights\Contracts\PerformanceFindings;
use Forest\Insights\Contracts\SecurityFindings;
use Forest\Insights\Contracts\SecurityIssues;
use Forest\Insights\Contracts\SiteNameResolver;
use Forest\Insights\Contracts\UptimeIssues;
use Forest\Insights\Domain\Models\HeartbeatMonitor;
use Forest\Insights\Domain\Models\Issue;
use Forest\Insights\Domain\Models\Threshold;
use Forest\Insights\Domain\Policies\OrganizationScopedPolicy;
use Forest\Insights\Infrastructure\EloquentIssueDirectory;
use Forest\Insights\Infrastructure\IdSiteNameResolver;
use Forest\Insights\Infrastructure\TrackedDatabaseIssues;
use Forest\Insights\Infrastructure\TrackedSecurityIssues;
use Forest\Insights\Infrastructure\TrackedTrafficFindings;
use Forest\Insights\Infrastructure\TrackedUptimeIssues;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Processes\Events\SchedulesApplied;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

class InsightsServiceProvider extends ModuleServiceProvider
{
    /**
     * Contract => implementation bindings exposed to other modules.
     *
     * @var array<class-string, class-string>
     */
    public array $singletons = [
        IssueDirectory::class => EloquentIssueDirectory::class,
        DatabaseIssues::class => TrackedDatabaseIssues::class,
        SecurityIssues::class => TrackedSecurityIssues::class,
        PerformanceFindings::class => TrackedTrafficFindings::class,
        SecurityFindings::class => TrackedTrafficFindings::class,
        UptimeIssues::class => TrackedUptimeIssues::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/insights.php', 'insights');

        // Default only: the Sites module (registered earlier) binds the real resolver, which must win.
        $this->app->singletonIf(SiteNameResolver::class, IdSiteNameResolver::class);
    }

    protected function bootModule(): void
    {
        Gate::policy(Issue::class, OrganizationScopedPolicy::class);
        Gate::policy(Threshold::class, OrganizationScopedPolicy::class);
        Gate::policy(HeartbeatMonitor::class, OrganizationScopedPolicy::class);

        $registry = $this->app->make(PermissionRegistry::class);
        $registry->register('insights.view', [Role::Admin, Role::Developer, Role::Viewer], 'View application insights, issues and scheduled task health', 'insights');
        $registry->register('insights.manage', [Role::Admin, Role::Developer], 'Resolve, assign and comment on issues; configure thresholds and heartbeats', 'insights');

        Event::listen(InsightsReceived::class, IngestReceivedInsights::class);
        Event::listen(OrganizationDeleted::class, DeleteOrganizationInsights::class);
        Event::listen(SchedulesApplied::class, ExpectScheduledJobs::class);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->job(new EvaluateThresholdsJob)->everyMinute()->name('insights:thresholds')->withoutOverlapping();
            $schedule->job(new DetectMissedHeartbeats)->everyMinute()->name('insights:heartbeats')->withoutOverlapping();
            $schedule->job(new PruneInsightsJob)->dailyAt('03:15')->name('insights:prune')->withoutOverlapping();
        });
    }
}
