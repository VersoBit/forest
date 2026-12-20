<?php

namespace Forest\Alerting;

use Forest\Alerting\Application\Console\DefaultRulesCommand;
use Forest\Alerting\Application\Jobs\PruneAlerting;
use Forest\Alerting\Application\Listeners\ApplyDefaultRulePack;
use Forest\Alerting\Application\Listeners\DeleteOrganizationAlerting;
use Forest\Alerting\Application\Listeners\MapModuleEvents;
use Forest\Alerting\Application\Listeners\RouteAlertableEvents;
use Forest\Alerting\Contracts\Alertable;
use Forest\Alerting\Contracts\AlertConditions;
use Forest\Alerting\Contracts\Alerts;
use Forest\Alerting\Contracts\AlertTypes;
use Forest\Alerting\Domain\Models\Channel;
use Forest\Alerting\Domain\Models\Rule;
use Forest\Alerting\Domain\Policies\ChannelPolicy;
use Forest\Alerting\Domain\Policies\RulePolicy;
use Forest\Alerting\Http\Channels\UserNotificationsChannel;
use Forest\Alerting\Infrastructure\DatabaseAlertConditions;
use Forest\Alerting\Infrastructure\InMemoryAlertTypes;
use Forest\Alerting\Infrastructure\QueuedAlerts;
use Forest\Alerting\Infrastructure\Senders\DiscordSender;
use Forest\Alerting\Infrastructure\Senders\EmailSender;
use Forest\Alerting\Infrastructure\Senders\SenderRegistry;
use Forest\Alerting\Infrastructure\Senders\SlackSender;
use Forest\Alerting\Infrastructure\Senders\TelegramSender;
use Forest\Alerting\Infrastructure\Senders\WebhookSender;
use Forest\Fleet\Events\AgentCameOnline;
use Forest\Fleet\Events\AgentWentOffline;
use Forest\Identity\Contracts\PermissionRegistry;
use Forest\Identity\Contracts\Role;
use Forest\Identity\Events\OrganizationCreated;
use Forest\Identity\Events\OrganizationDeleted;
use Forest\Insights\Events\HeartbeatMissed;
use Forest\Insights\Events\IssueOpened;
use Forest\Insights\Events\IssueRegressed;
use Forest\Insights\Events\IssueResolved;
use Forest\Insights\Events\ThresholdBreached;
use Forest\Kernel\Support\ModuleServiceProvider;
use Forest\Servers\Events\ServerAttentionCleared;
use Forest\Servers\Events\ServerNeedsAttention;
use Forest\Servers\Events\ServerProvisioned;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

class AlertingServiceProvider extends ModuleServiceProvider
{
    /**
     * Contract => implementation bindings exposed to other modules.
     *
     * @var array<class-string, class-string>
     */
    public array $singletons = [
        AlertTypes::class => InMemoryAlertTypes::class,
        Alerts::class => QueuedAlerts::class,
        AlertConditions::class => DatabaseAlertConditions::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom($this->modulePath().'/config/alerting.php', 'alerting');

        $this->app->singleton(SenderRegistry::class, fn ($app) => new SenderRegistry([
            $app->make(EmailSender::class),
            $app->make(SlackSender::class),
            $app->make(DiscordSender::class),
            $app->make(TelegramSender::class),
            $app->make(WebhookSender::class),
        ]));
    }

    protected function bootModule(): void
    {
        $this->loadViewsFrom($this->modulePath().'/resources/views', 'alerting');

        Gate::policy(Channel::class, ChannelPolicy::class);
        Gate::policy(Rule::class, RulePolicy::class);

        $registry = $this->app->make(PermissionRegistry::class);
        $registry->register('alerting.view', [Role::Admin, Role::Developer, Role::Viewer], 'View alert rules, channels, history and receive in-app notifications', 'alerting');
        $registry->register('alerting.manage', [Role::Admin], 'Manage alert channels and rules', 'alerting');

        MapModuleEvents::registerTypes($this->app->make(AlertTypes::class));

        Event::listen(IssueOpened::class, [MapModuleEvents::class, 'issueOpened']);
        Event::listen(IssueRegressed::class, [MapModuleEvents::class, 'issueRegressed']);
        Event::listen(IssueResolved::class, [MapModuleEvents::class, 'issueResolved']);
        Event::listen(ThresholdBreached::class, [MapModuleEvents::class, 'thresholdBreached']);
        Event::listen(HeartbeatMissed::class, [MapModuleEvents::class, 'heartbeatMissed']);
        Event::listen(AgentWentOffline::class, [MapModuleEvents::class, 'agentWentOffline']);
        Event::listen(AgentCameOnline::class, [MapModuleEvents::class, 'agentCameOnline']);
        Event::listen(ServerProvisioned::class, [MapModuleEvents::class, 'serverProvisioned']);
        Event::listen(ServerNeedsAttention::class, [MapModuleEvents::class, 'serverNeedsAttention']);
        Event::listen(ServerAttentionCleared::class, [MapModuleEvents::class, 'serverAttentionCleared']);
        Event::listen(OrganizationCreated::class, ApplyDefaultRulePack::class);
        Event::listen(OrganizationDeleted::class, DeleteOrganizationAlerting::class);

        // Any module event implementing Alerting\Contracts\Alertable (instanceof check before resolving anything).
        Event::listen('*', function (string $eventName, array $payload) {
            if (($payload[0] ?? null) instanceof Alertable) {
                // app(), not $this->app: under the FrankenPHP worker the latter is the base app, not the request sandbox.
                app(RouteAlertableEvents::class)->handle($eventName, $payload);
            }
        });

        Broadcast::channel(UserNotificationsChannel::NAME, UserNotificationsChannel::class);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->job(new PruneAlerting)->dailyAt('03:40')->name('alerting:prune')->withoutOverlapping();
            // Alert groups registered since (a module's new area) join every organization's default rule pack.
            $schedule->command(DefaultRulesCommand::class)->dailyAt('03:45')->name('alerting:default-rules')->withoutOverlapping();
        });

        if ($this->app->runningInConsole()) {
            $this->commands([DefaultRulesCommand::class]);
        }
    }
}
