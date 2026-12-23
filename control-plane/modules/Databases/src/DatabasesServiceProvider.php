<?php

namespace Forest\Databases;

use Forest\Alerting\Contracts\AlertTypes;
use Forest\Alerting\Contracts\Severity;
use Forest\Config\Contracts\Reconcilable;
use Forest\Databases\Application\Actions\RecordObservation;
use Forest\Databases\Application\Actions\RunKopiaMaintenance;
use Forest\Databases\Application\Jobs\CheckBackupHealth;
use Forest\Databases\Application\Jobs\MaintainInstances;
use Forest\Databases\Application\Jobs\MaintainKopiaRepositories;
use Forest\Databases\Application\Jobs\MaintainPitr;
use Forest\Databases\Application\Jobs\PruneObservations;
use Forest\Databases\Application\Jobs\RunDueBackups;
use Forest\Databases\Application\Jobs\RunDueDrills;
use Forest\Databases\Application\Listeners\ConvergeInstanceNetwork;
use Forest\Databases\Application\Listeners\DeleteOrganizationData;
use Forest\Databases\Application\Listeners\ForgetDeletedServer;
use Forest\Databases\Application\Listeners\HandleCommandOutcome;
use Forest\Databases\Application\Listeners\RecordInstanceHealth;
use Forest\Databases\Contracts\BackupPosture;
use Forest\Databases\Contracts\BackupStorage;
use Forest\Databases\Contracts\DatabaseConnections;
use Forest\Databases\Contracts\DatabaseDirectory;
use Forest\Databases\Contracts\DatabaseProvisioner;
use Forest\Databases\Contracts\DatabaseRecovery;
use Forest\Databases\Contracts\KopiaStorage;
use Forest\Databases\Domain\Models\Backup;
use Forest\Databases\Domain\Models\BackupSchedule;
use Forest\Databases\Domain\Models\Database;
use Forest\Databases\Domain\Models\DatabaseInstance;
use Forest\Databases\Domain\Models\DatabaseUser;
use Forest\Databases\Domain\Models\Drill;
use Forest\Databases\Domain\Models\KopiaRepository;
use Forest\Databases\Domain\Models\PitrSegment;
use Forest\Databases\Domain\Models\Restore;
use Forest\Databases\Domain\Models\StorageProvider;
use Forest\Databases\Domain\Policies\DatabasesPolicy;
use Forest\Databases\Events\BackupFailed;
use Forest\Databases\Events\BackupSucceeded;
use Forest\Databases\Events\DrillFinished;
use Forest\Databases\Events\PitrAlert;
use Forest\Databases\Events\RestoreFinished;
use Forest\Databases\Infrastructure\ActionDatabaseProvisioner;
use Forest\Databases\Infrastructure\AgentRequests\DatabaseObserved;
use Forest\Databases\Infrastructure\AgentRequests\PitrGapReported;
use Forest\Databases\Infrastructure\AgentRequests\PitrShipped;
use Forest\Databases\Infrastructure\AgentRequests\PitrUploadUrls;
use Forest\Databases\Infrastructure\Config\DatabasesReconciler;
use Forest\Databases\Infrastructure\EloquentBackupPosture;
use Forest\Databases\Infrastructure\EloquentDatabaseConnections;
use Forest\Databases\Infrastructure\EloquentDatabaseDirectory;
use Forest\Databases\Infrastructure\EloquentDatabaseRecovery;
use Forest\Databases\Infrastructure\EloquentKopiaStorage;
use Forest\Databases\Infrastructure\Kopia\KopiaCli;
use Forest\Databases\Infrastructure\Kopia\KopiaRunner;
use Forest\Databases\Infrastructure\ObjectStorageBackupStorage;
use Forest\Fleet\Contracts\AgentRequests;
use Forest\Fleet\Events\AgentDatabasesReported;
use Forest\Fleet\Events\CommandFailed;
use Forest\Fleet\Events\CommandFinished;
use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Role;
use Forest\Identity\Events\OrganizationDeleted;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Network\Events\PrivateNetworkChanged;
use Forest\Projects\Events\ServiceLinked;
use Forest\Projects\Events\ServiceUnlinked;
use Forest\Servers\Events\ServerDeleted;
use Forest\Sites\Events\SiteTargetsChanged;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

class DatabasesServiceProvider extends ModuleServiceProvider
{
    /**
     * Contract => implementation bindings exposed to other modules.
     *
     * @var array<class-string, class-string>
     */
    public array $singletons = [
        DatabaseDirectory::class => EloquentDatabaseDirectory::class,
        DatabaseConnections::class => EloquentDatabaseConnections::class,
        DatabaseProvisioner::class => ActionDatabaseProvisioner::class,
        DatabaseRecovery::class => EloquentDatabaseRecovery::class,
        BackupStorage::class => ObjectStorageBackupStorage::class,
        BackupPosture::class => EloquentBackupPosture::class,
        KopiaStorage::class => EloquentKopiaStorage::class,
        KopiaRunner::class => KopiaCli::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/databases.php', 'databases');

        // forest.yaml: database and redis units.
        $this->app->tag([DatabasesReconciler::class], Reconcilable::TAG);
    }

    protected function bootModule(): void
    {
        foreach ([DatabaseInstance::class, Database::class, DatabaseUser::class, StorageProvider::class, KopiaRepository::class, BackupSchedule::class, Backup::class, Restore::class, Drill::class, PitrSegment::class] as $model) {
            Gate::policy($model, DatabasesPolicy::class);
        }

        $registry = $this->app->make(PermissionRegistry::class);
        $registry->register(DatabasesPolicy::VIEW, [Role::Admin, Role::Developer, Role::Viewer], 'View database servers, databases, users and backups', 'databases');
        $registry->register(DatabasesPolicy::MANAGE, [Role::Admin, Role::Developer], 'Create, change, upgrade and delete database servers, databases and users, manage backup schedules and run backups', 'databases');
        $registry->register(DatabasesPolicy::REVEAL, [Role::Admin, Role::Developer], 'Reveal database user passwords', 'databases');
        $registry->register(DatabasesPolicy::RESTORE, [Role::Admin], 'Restore backups (overwrites data)', 'databases');
        $registry->register(DatabasesPolicy::STORAGE, [Role::Admin], 'Manage backup storage providers and their credentials', 'databases');

        $types = $this->app->make(AlertTypes::class);
        $types->register(BackupFailed::ALERT_TYPE, 'Database backup failed', 'Databases', Severity::Critical, 'Review backups');
        $types->register('databases.backup_missed', 'No database backup within twice the schedule interval', 'Databases', Severity::Critical, 'Review backups');
        $types->register('databases.storage_unreachable', 'Backup storage unreachable', 'Databases', Severity::Critical, 'Check storage');
        $types->register(RunKopiaMaintenance::ALERT_FAILED, 'Kopia repository maintenance failed', 'Databases', Severity::Warning, 'Check Kopia settings');
        $types->register('databases.connections_high', 'Database connections above 80% of the limit', 'Databases', Severity::Warning, 'Tune instance settings');
        $types->register(BackupSucceeded::ALERT_TYPE, 'Database backups succeed again', 'Databases', Severity::Info);
        $types->register(RestoreFinished::ALERT_FAILED, 'Database restore failed', 'Databases', Severity::Critical);
        $types->register(RestoreFinished::ALERT_SUCCEEDED, 'Database restore finished', 'Databases', Severity::Info);
        $types->register(DrillFinished::ALERT_FAILED, 'Database restore drill failed', 'Databases', Severity::Critical);
        $types->register(DrillFinished::ALERT_PASSED, 'Database restore drills pass again', 'Databases', Severity::Info);
        $types->register(PitrAlert::LAG, 'Point-in-time recovery lags (unshipped log older than 5 minutes)', 'Databases', Severity::Warning);
        $types->register(PitrAlert::GAP, 'Gap in a point-in-time recovery timeline', 'Databases', Severity::Critical);
        $types->register(PitrAlert::SPOOL_FULL, 'Point-in-time recovery spool above 20% of the volume', 'Databases', Severity::Critical);
        $types->register(PitrAlert::BASE_FAILED, 'Point-in-time recovery base backup failed', 'Databases', Severity::Critical);
        $types->register(PitrAlert::STOPPED, 'Point-in-time recovery stopped shipping', 'Databases', Severity::Critical);
        $types->register(PitrAlert::RECOVERED, 'Point-in-time recovery is fine again', 'Databases', Severity::Info);
        // Engine observability (forest-db observe, docs/plans/OBSERVABILITY.md phase 3).
        $types->register(RecordObservation::ALERT_SLOW, 'Slow queries spike on a database', 'Databases', Severity::Warning, 'Review slow queries');
        $types->register(RecordObservation::ALERT_LAG, 'Database replication lags', 'Databases', Severity::Warning, 'Check replication');
        $types->register(RecordObservation::ALERT_DEADLOCKS, 'Deadlocks on a database', 'Databases', Severity::Warning, 'Review database issues');
        $types->register(RecordObservation::ALERT_MEMORY, 'Database memory above 90% of its limit', 'Databases', Severity::Warning, 'Tune instance settings');

        // The agent's point-in-time recovery shipper (POST /agent/v1/requests/<type>).
        $requests = $this->app->make(AgentRequests::class);
        $requests->register('pitr.upload_urls', PitrUploadUrls::class);
        $requests->register('pitr.shipped', PitrShipped::class);
        $requests->register('pitr.gap', PitrGapReported::class);
        // What forest-db observe found, once a minute per server.
        $requests->register('db.observed', DatabaseObserved::class);

        Event::listen(CommandFinished::class, [HandleCommandOutcome::class, 'handleFinished']);
        Event::listen(CommandFailed::class, [HandleCommandOutcome::class, 'handleFailed']);
        Event::listen(AgentDatabasesReported::class, RecordInstanceHealth::class);
        Event::listen(ServerDeleted::class, ForgetDeletedServer::class);
        // The private addresses a container is published on follow who uses it and how servers reach each other.
        Event::listen(ServiceLinked::class, [ConvergeInstanceNetwork::class, 'serviceLinked']);
        Event::listen(ServiceUnlinked::class, [ConvergeInstanceNetwork::class, 'serviceUnlinked']);
        Event::listen(SiteTargetsChanged::class, [ConvergeInstanceNetwork::class, 'siteTargetsChanged']);
        Event::listen(PrivateNetworkChanged::class, [ConvergeInstanceNetwork::class, 'privateNetworkChanged']);
        Event::listen(OrganizationDeleted::class, DeleteOrganizationData::class);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->job(new RunDueBackups)->everyMinute()->name('databases:backups')->withoutOverlapping();
            $schedule->job(new RunDueDrills)->everyTenMinutes()->name('databases:drills')->withoutOverlapping();
            $schedule->job(new MaintainInstances)->everyTenMinutes()->name('databases:maintenance')->withoutOverlapping();
            $schedule->job(new MaintainPitr)->everyMinute()->name('databases:pitr')->withoutOverlapping();
            $schedule->job(new MaintainPitr(prune: true))->hourly()->name('databases:pitr-prune')->withoutOverlapping();
            $schedule->job(new MaintainKopiaRepositories(full: false))->hourly()->name('databases:kopia-maintenance-quick')->withoutOverlapping();
            $schedule->job(new MaintainKopiaRepositories(full: true))->dailyAt('04:15')->name('databases:kopia-maintenance-full')->withoutOverlapping();
            $schedule->job(new PruneObservations)->dailyAt('03:40')->name('databases:observations-prune')->withoutOverlapping();
            $schedule->job(new CheckBackupHealth)->everyFiveMinutes()->name('databases:backup-health')->withoutOverlapping()
                ->when(fn () => now()->minute % 30 !== 0);
            // Every 30 minutes the same check also probes the storage providers.
            $schedule->job(new CheckBackupHealth(probe: true))->everyThirtyMinutes()->name('databases:backup-health-probe')->withoutOverlapping();
        });
    }
}
