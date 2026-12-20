<?php

namespace Forest\Secrets;

use Forest\Alerting\Contracts\AlertTypes;
use Forest\Alerting\Contracts\Severity;
use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Role;
use Forest\Identity\Events\OrganizationDeleted;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Secrets\Application\Jobs\CheckSecretRotation;
use Forest\Secrets\Application\Jobs\PollLinkedSecrets;
use Forest\Secrets\Application\Jobs\PruneAccessLog;
use Forest\Secrets\Application\Listeners\DeleteOrganizationSecrets;
use Forest\Secrets\Contracts\SecretProviders;
use Forest\Secrets\Contracts\Secrets;
use Forest\Secrets\Domain\Models\Secret;
use Forest\Secrets\Domain\Models\SecretProvider;
use Forest\Secrets\Domain\Policies\SecretPolicy;
use Forest\Secrets\Domain\Policies\SecretProviderPolicy;
use Forest\Secrets\Events\LinkedSecretChanged;
use Forest\Secrets\Events\ProviderRecovered;
use Forest\Secrets\Events\ProviderUnreachable;
use Forest\Secrets\Infrastructure\ExternalSecretProviders;
use Forest\Secrets\Infrastructure\SecretStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

class SecretsServiceProvider extends ModuleServiceProvider
{
    /**
     * Contract => implementation bindings exposed to other modules.
     *
     * @var array<class-string, class-string>
     */
    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/secrets.php', 'secrets');

        // Request-scoped: the accessedAs() stack never outlives a request or job (Octane).
        $this->app->scoped(Secrets::class, SecretStore::class);

        // Request-scoped too: a provider that failed during one deployment is not retried for each of its secrets.
        $this->app->scoped(ExternalSecretProviders::class);
        $this->app->scoped(SecretProviders::class, fn ($app) => $app->make(ExternalSecretProviders::class));
    }

    protected function bootModule(): void
    {
        Gate::policy(Secret::class, SecretPolicy::class);
        Gate::policy(SecretProvider::class, SecretProviderPolicy::class);

        $registry = $this->app->make(PermissionRegistry::class);
        $registry->register(SecretPolicy::VIEW, [Role::Admin, Role::Developer, Role::Viewer], 'View secret names, versions, access log and usage (never values)', 'secrets');
        $registry->register(SecretPolicy::REVEAL, [Role::Admin, Role::Developer], 'Reveal values of non-sensitive secrets (API tokens need this ability explicitly)', 'secrets');
        $registry->register(SecretPolicy::MANAGE, [Role::Admin, Role::Developer], 'Create secrets, set values, roll back, disable versions and delete secrets', 'secrets');
        $registry->register(SecretPolicy::PROVIDERS_MANAGE, [Role::Admin], 'Add, edit, test and delete external secret providers (Vault, AWS, 1Password, …)', 'secrets');

        $types = $this->app->make(AlertTypes::class);
        $types->register(ProviderUnreachable::ALERT_TYPE, 'Secret provider unreachable', 'Secrets', Severity::Warning, 'Check provider');
        $types->register(ProviderRecovered::ALERT_TYPE, 'Secret provider reachable again', 'Secrets', Severity::Info);
        $types->register(LinkedSecretChanged::ALERT_TYPE, 'Linked secret changed upstream', 'Secrets', Severity::Info);
        $types->register('secrets.rotation_due', 'Secret due for rotation', 'Secrets', Severity::Warning, 'Rotate secret');
        $types->register('secrets.unusual_reveals', 'Unusual reveal activity (many secrets read by one user)', 'Secrets', Severity::Warning, 'Review the audit log');

        Event::listen(OrganizationDeleted::class, DeleteOrganizationSecrets::class);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->job(new PruneAccessLog)->dailyAt('03:50')->name('secrets:prune-access-log')->withoutOverlapping();
            $schedule->job(new PollLinkedSecrets)->everyMinute()->name('secrets:poll-linked')->withoutOverlapping(10);
            $schedule->job(new CheckSecretRotation)->hourlyAt(23)->name('secrets:rotation')->withoutOverlapping();
        });
    }
}
