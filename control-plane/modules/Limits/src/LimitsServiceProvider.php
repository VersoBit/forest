<?php

namespace Forest\Limits;

use Forest\Alerting\Contracts\AlertTypes;
use Forest\Alerting\Contracts\Severity;
use Forest\Config\Contracts\Reconcilable;
use Forest\Fleet\Events\AgentServiceEventsReported;
use Forest\Identity\Events\OrganizationDeleted;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Limits\Application\Listeners\RecordServiceEvents;
use Forest\Limits\Contracts\CapacitySources;
use Forest\Limits\Contracts\LimitDefaults;
use Forest\Limits\Contracts\LimitValidator;
use Forest\Limits\Contracts\ServiceHealth;
use Forest\Limits\Domain\Models\ServiceState;
use Forest\Limits\Events\ServiceOomKilled;
use Forest\Limits\Events\ServiceRestartLoop;
use Forest\Limits\Infrastructure\Config\LimitsReconciler;
use Forest\Limits\Infrastructure\DatabaseCapacity;
use Forest\Limits\Infrastructure\EloquentServiceHealth;
use Forest\Limits\Infrastructure\EnvironmentLimitDefaults;
use Forest\Limits\Infrastructure\FactsLimitValidator;
use Forest\Limits\Infrastructure\InMemoryCapacitySources;
use Forest\Servers\Events\ServerDeleted;
use Illuminate\Support\Facades\Event;

/**
 * Resource limits for every service: the shared {@see Contracts\ResourceLimits} value (stored by Sites and Processes
 * on their own rows), validation against servers, defaults per environment, servers' capacity views, and OOM kills /
 * restart loops reported by agents (ServiceOomKilled, ServiceRestartLoop).
 */
class LimitsServiceProvider extends ModuleServiceProvider
{
    /**
     * Contract => implementation bindings exposed to other modules.
     *
     * @var array<class-string, class-string>
     */
    public array $singletons = [
        CapacitySources::class => InMemoryCapacitySources::class,
        LimitValidator::class => FactsLimitValidator::class,
        LimitDefaults::class => EnvironmentLimitDefaults::class,
        ServiceHealth::class => EloquentServiceHealth::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/limits.php', 'limits');

        // forest.yaml: units.<u>.limits.
        $this->app->tag([LimitsReconciler::class], Reconcilable::TAG);
    }

    protected function bootModule(): void
    {
        $types = $this->app->make(AlertTypes::class);
        $types->register(ServiceOomKilled::ALERT_TYPE, 'Service killed for running out of memory', 'Limits', Severity::Critical);
        $types->register(ServiceRestartLoop::ALERT_TYPE, 'Service keeps restarting', 'Limits', Severity::Critical);

        // Database instances' limits (set by Databases) in servers' capacity views.
        $this->app->make(CapacitySources::class)->register(DatabaseCapacity::class);

        Event::listen(AgentServiceEventsReported::class, RecordServiceEvents::class);
        Event::listen(ServerDeleted::class, fn (ServerDeleted $event) => ServiceState::query()->where('server_id', $event->serverId)->delete());
        Event::listen(OrganizationDeleted::class, fn (OrganizationDeleted $event) => ServiceState::query()->where('organization_id', $event->organizationId)->delete());
    }
}
