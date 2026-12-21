<?php

namespace Forest\Security;

use Forest\Alerting\Contracts\AlertTypes;
use Forest\Alerting\Contracts\Severity;
use Forest\Fleet\Events\CommandFailed;
use Forest\Fleet\Events\CommandFinished;
use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Role;
use Forest\Identity\Events\OrganizationDeleted;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Security\Application\Jobs\RunDueAudits;
use Forest\Security\Application\Listeners\HandleCommandOutcome;
use Forest\Security\Application\Listeners\LifecycleListener;
use Forest\Security\Events\CriticalFindingDetected;
use Forest\Security\Events\SecurityScoreDropped;
use Forest\Security\Events\UnexpectedPortDetected;
use Forest\Servers\Events\ServerDeleted;
use Forest\Servers\Events\ServerProvisioned;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;

/**
 * The server security baseline (v0.10.0 §9): daily audits (security.audit), a score with its history and the
 * "Production ready" badge, and one-click fixes from the agent's allowlist (security.fix / security.undo).
 */
class SecurityServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/security.php', 'security');
    }

    protected function bootModule(): void
    {
        $registry = $this->app->make(PermissionRegistry::class);
        $registry->register('security.view', [Role::Admin, Role::Developer, Role::Viewer], 'View servers\' security baseline reports', 'security');
        $registry->register('security.fix', [Role::Admin], 'Run security audits and apply or undo their fixes on servers', 'security');

        $types = $this->app->make(AlertTypes::class);
        $types->register(SecurityScoreDropped::ALERT_TYPE, 'Security score dropped by 10 points or more', 'Security', Severity::Warning, 'Fix in baseline');
        $types->register(CriticalFindingDetected::ALERT_TYPE, 'New high or critical security finding', 'Security', Severity::Critical, 'Fix in baseline');
        $types->register(UnexpectedPortDetected::ALERT_TYPE, 'Unexpected public port', 'Security', Severity::Warning, 'Review open ports');

        Event::listen(CommandFinished::class, [HandleCommandOutcome::class, 'handleFinished']);
        Event::listen(CommandFailed::class, [HandleCommandOutcome::class, 'handleFailed']);
        Event::listen(ServerProvisioned::class, [LifecycleListener::class, 'provisioned']);
        Event::listen(ServerDeleted::class, [LifecycleListener::class, 'serverDeleted']);
        Event::listen(OrganizationDeleted::class, [LifecycleListener::class, 'organizationDeleted']);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->job(new RunDueAudits)->hourly()->name('security:audits')->withoutOverlapping();
        });
    }
}
