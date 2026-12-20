<?php

namespace Forest\Config;

use Forest\Alerting\Contracts\AlertTypes;
use Forest\Alerting\Contracts\Severity;
use Forest\Config\Application\Jobs\CheckDrift;
use Forest\Config\Application\Jobs\ExpireApprovals;
use Forest\Config\Application\Listeners\FollowReleases;
use Forest\Config\Application\Listeners\ForgetDeletedResources;
use Forest\Config\Application\Listeners\PlanPullRequest;
use Forest\Config\Application\Listeners\RunOnPush;
use Forest\Config\Application\Planning\Reconcilers;
use Forest\Config\Application\Planning\RiskRules;
use Forest\Config\Application\Previews\FilePreviews;
use Forest\Config\Application\Validation\SchemaValidator;
use Forest\Config\Contracts\ConfigSources;
use Forest\Config\Contracts\ManagedResources;
use Forest\Config\Contracts\PreviewConfig;
use Forest\Config\Domain\Models\ConfigRun;
use Forest\Config\Domain\Models\ConfigSource;
use Forest\Config\Domain\Policies\ConfigPolicy;
use Forest\Config\Events\ConfigDriftDetected;
use Forest\Config\Events\ConfigRunAwaitingApproval;
use Forest\Config\Events\ConfigRunFailed;
use Forest\Config\Infrastructure\EloquentConfigSources;
use Forest\Config\Infrastructure\EloquentManagedResources;
use Forest\Databases\Events\DatabaseDeleted;
use Forest\Deployments\Events\DeploymentFailed;
use Forest\Deployments\Events\DeploymentUpdated;
use Forest\Deployments\Events\ReleaseActivated;
use Forest\Edge\Events\DomainRemoved;
use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Role;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Sites\Events\SiteDeleted;
use Forest\SourceControl\Events\PullRequestOpened;
use Forest\SourceControl\Events\PullRequestUpdated;
use Forest\SourceControl\Events\PushReceived;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

/**
 * Config as code (`forest.yaml`, docs/plans/CONFIG_AS_CODE.md): the schema (contracts/config/v1.schema.json), the
 * reader, the planner, the run history and the ownership of managed fields. Other modules take part by implementing
 * {@see Contracts\Reconcilable} for the sections of the file they own (tagged {@see Contracts\Reconcilable::TAG}).
 */
class ConfigServiceProvider extends ModuleServiceProvider
{
    /** Path of the v1 JSON Schema, relative to the repository root. */
    public const SCHEMA = 'contracts/config/v1.schema.json';

    /** The schema's $id. */
    public const SCHEMA_ID = 'https://raw.githubusercontent.com/VersoBit/forest/main/contracts/config/v1.schema.json';

    /**
     * @var array<class-string, class-string>
     */
    public array $singletons = [
        ConfigSources::class => EloquentConfigSources::class,
        ManagedResources::class => EloquentManagedResources::class,
        PreviewConfig::class => FilePreviews::class,
        Reconcilers::class => Reconcilers::class,
        RiskRules::class => RiskRules::class,
        SchemaValidator::class => SchemaValidator::class,
    ];

    /** contracts/config (the schema and the risky-change rules). */
    public static function contractsPath(): string
    {
        $path = function_exists('config') && app()->bound('config') ? config('config_as_code.contracts_path') : null;

        return rtrim(is_string($path) && $path !== '' ? $path : dirname(__DIR__, 4).'/contracts/config', '/');
    }

    /**
     * The drift schedule for an interval in minutes (at least 5): `*\/N` below an hour, whole hours above (rounded
     * down, at most daily), so 90 never makes an invalid or surprising cron.
     */
    public static function driftCron(int $minutes): string
    {
        $minutes = max(5, $minutes);

        if ($minutes < 60) {
            return "*/{$minutes} * * * *";
        }

        $hours = min(24, intdiv($minutes, 60));

        return $hours >= 24 ? '0 0 * * *' : "0 */{$hours} * * *";
    }

    public static function schemaPath(): string
    {
        return self::contractsPath().'/v1.schema.json';
    }

    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/config_as_code.php', 'config_as_code');
    }

    protected function bootModule(): void
    {
        Gate::policy(ConfigSource::class, ConfigPolicy::class);
        Gate::policy(ConfigRun::class, ConfigPolicy::class);

        $types = $this->app->make(AlertTypes::class);
        $types->register(ConfigRunAwaitingApproval::TYPE, 'Config run waits for an approval', 'Config as code', Severity::Warning, 'Review the run');
        $types->register(ConfigRunFailed::TYPE, 'Config run failed', 'Config as code', Severity::Warning);
        $types->register(ConfigDriftDetected::TYPE, 'Environment drifted from forest.yaml', 'Config as code', Severity::Warning, 'Review the drift');

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->job(new ExpireApprovals)->hourly()->name('config:expire-approvals')->withoutOverlapping();
            $schedule->job(new CheckDrift)->cron(self::driftCron((int) config('config_as_code.drift_minutes', 30)))->name('config:check-drift')->withoutOverlapping();
        });

        $registry = $this->app->make(PermissionRegistry::class);
        $registry->register(ConfigPolicy::VIEW, [Role::Admin, Role::Developer, Role::Viewer], 'View config as code: validate and plan forest.yaml, export it, read config runs', 'config');
        $registry->register(ConfigPolicy::APPLY, [Role::Admin, Role::Developer], 'Apply forest.yaml (config runs from the CLI or the dashboard), cancel runs, connect the config source', 'config');
        $registry->register(ConfigPolicy::APPROVE, [Role::Admin], 'Approve config runs with risky changes', 'config');
        $registry->register(ConfigPolicy::DESTROY, [Role::Admin], 'Apply config runs that delete databases and volumes removed from the file (--allow-destroy)', 'config');

        Event::listen(PushReceived::class, RunOnPush::class);
        Event::listen(SiteDeleted::class, [ForgetDeletedResources::class, 'siteDeleted']);
        Event::listen(DomainRemoved::class, [ForgetDeletedResources::class, 'domainRemoved']);
        Event::listen(DatabaseDeleted::class, [ForgetDeletedResources::class, 'databaseDeleted']);
        Event::listen(PullRequestOpened::class, [PlanPullRequest::class, 'opened']);
        Event::listen(PullRequestUpdated::class, [PlanPullRequest::class, 'updated']);
        Event::listen(ReleaseActivated::class, [FollowReleases::class, 'activated']);
        Event::listen(DeploymentFailed::class, [FollowReleases::class, 'failed']);
        Event::listen(DeploymentUpdated::class, [FollowReleases::class, 'updated']);
    }
}
