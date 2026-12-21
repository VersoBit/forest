<?php

namespace Forest\Processes;

use Forest\Alerting\Contracts\AlertTypes;
use Forest\Alerting\Contracts\Severity;
use Forest\Config\Contracts\Reconcilable;
use Forest\Edge\Events\EdgeApplied;
use Forest\Fleet\Events\AgentSecretsMissing;
use Forest\Fleet\Events\CommandFailed;
use Forest\Fleet\Events\CommandFinished;
use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Role;
use Forest\Identity\Events\OrganizationDeleted;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Limits\Contracts\CapacitySources;
use Forest\Processes\Application\Jobs\PollProcessStatus;
use Forest\Processes\Application\Listeners\ConvergeOnSiteChanges;
use Forest\Processes\Application\Listeners\DeleteOrganizationProcesses;
use Forest\Processes\Application\Listeners\ForgetDeletedServer;
use Forest\Processes\Application\Listeners\HandleCommandOutcome;
use Forest\Processes\Application\Listeners\ResendLostProcessSecrets;
use Forest\Processes\Application\Listeners\StopDrainedOctane;
use Forest\Processes\Contracts\OctaneRouting;
use Forest\Processes\Contracts\ProcessControl;
use Forest\Processes\Contracts\ProcessOwners;
use Forest\Processes\Contracts\ScheduleDirectory;
use Forest\Processes\Contracts\ScheduleSources;
use Forest\Processes\Events\ProgramCrashLooping;
use Forest\Processes\Events\ProgramRecovered;
use Forest\Processes\Infrastructure\AgentProcessControl;
use Forest\Processes\Infrastructure\Config\ProcessesReconciler;
use Forest\Processes\Infrastructure\EloquentOctaneRouting;
use Forest\Processes\Infrastructure\EloquentProcessOwners;
use Forest\Processes\Infrastructure\NoScheduleSources;
use Forest\Processes\Infrastructure\ProcessesCapacity;
use Forest\Processes\Infrastructure\StateScheduleDirectory;
use Forest\Servers\Events\ServerDeleted;
use Forest\Sites\Events\SiteCreated;
use Forest\Sites\Events\SiteDeleted;
use Forest\Sites\Events\SiteTargetReady;
use Forest\Sites\Events\SiteTargetsChanged;
use Forest\Sites\Events\SiteUpdated;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;

class ProcessesServiceProvider extends ModuleServiceProvider
{
    /**
     * Contract => implementation bindings exposed to other modules.
     *
     * @var array<class-string, class-string>
     */
    public array $singletons = [
        ScheduleDirectory::class => StateScheduleDirectory::class,
        ScheduleSources::class => NoScheduleSources::class,
        OctaneRouting::class => EloquentOctaneRouting::class,
        ProcessOwners::class => EloquentProcessOwners::class,
        // One instance per process: diff() keeps the env values apply() needs (plans only carry env keys).
        ProcessesReconciler::class => ProcessesReconciler::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/processes.php', 'processes');

        // Not a singleton: tests swap the AgentGateway after boot.
        $this->app->bind(ProcessControl::class, AgentProcessControl::class);

        $this->app->tag([ProcessesReconciler::class], Reconcilable::TAG);
    }

    protected function bootModule(): void
    {
        $registry = $this->app->make(PermissionRegistry::class);
        $registry->register('processes.view', [Role::Admin, Role::Developer, Role::Viewer], 'View queue workers, daemons, scheduled jobs and their status', 'processes');
        $registry->register('processes.manage', [Role::Admin, Role::Developer], 'Manage queue workers, daemons and scheduled jobs; restart processes', 'processes');

        $types = $this->app->make(AlertTypes::class);
        $types->register(ProgramCrashLooping::ALERT_TYPE, 'Process keeps crashing', 'Processes', Severity::Critical);
        $types->register(ProgramRecovered::ALERT_TYPE, 'Process running again', 'Processes', Severity::Info);

        // Workers' and daemons' limits in servers' capacity views.
        $this->app->make(CapacitySources::class)->register(ProcessesCapacity::class);

        Event::listen(SiteCreated::class, [ConvergeOnSiteChanges::class, 'created']);
        Event::listen(SiteUpdated::class, [ConvergeOnSiteChanges::class, 'updated']);
        Event::listen(SiteTargetsChanged::class, [ConvergeOnSiteChanges::class, 'targetsChanged']);
        Event::listen(SiteTargetReady::class, [ConvergeOnSiteChanges::class, 'targetReady']);
        Event::listen(SiteDeleted::class, [ConvergeOnSiteChanges::class, 'deleted']);
        Event::listen(CommandFinished::class, [HandleCommandOutcome::class, 'handleFinished']);
        Event::listen(CommandFailed::class, [HandleCommandOutcome::class, 'handleFailed']);
        Event::listen(ServerDeleted::class, ForgetDeletedServer::class);
        Event::listen(AgentSecretsMissing::class, ResendLostProcessSecrets::class);
        Event::listen(EdgeApplied::class, StopDrainedOctane::class);
        Event::listen(OrganizationDeleted::class, DeleteOrganizationProcesses::class);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $minutes = (int) config('processes.status_poll_minutes', 5);

            if ($minutes > 0) {
                $schedule->job(new PollProcessStatus)->cron($minutes === 1 ? '* * * * *' : "*/{$minutes} * * * *")->name('processes:status')->withoutOverlapping();
            }
        });
    }
}
