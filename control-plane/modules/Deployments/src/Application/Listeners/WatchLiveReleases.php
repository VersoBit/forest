<?php

namespace Forest\Deployments\Application\Listeners;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Forest\Deployments\Application\Watch\ReleaseWatcher;
use Forest\Deployments\Domain\Enums\WatchTrigger;
use Forest\Deployments\Events\DeploymentStarted;
use Forest\Deployments\Events\DeploymentSucceeded;
use Forest\Insights\Contracts\IssueKind;
use Forest\Insights\Events\IssueOpened;
use Forest\Limits\Events\ServiceOomKilled;
use Forest\Limits\Events\ServiceRestartLoop;
use Illuminate\Contracts\Queue\ShouldQueue;
use Throwable;

/**
 * Feeds the watch windows after releases go live ({@see ReleaseWatcher}): a successful deployment opens one, a newer
 * deployment ends the earlier ones, and OOM kills, restart loops and new Insights errors of a site are triggers.
 * Queued: opening a window reads the previous release's baseline from Loki, and a trigger may queue a rollback.
 */
final class WatchLiveReleases implements ShouldQueue
{
    public function __construct(private readonly ReleaseWatcher $watcher) {}

    public function succeeded(DeploymentSucceeded $event): void
    {
        $this->watcher->start($event->deploymentId);
    }

    public function started(DeploymentStarted $event): void
    {
        $this->watcher->stopForSite($event->siteId, 'Another deployment of the site started.', $event->deploymentId);
    }

    public function oomKilled(ServiceOomKilled $event): void
    {
        if ($event->siteId !== null) {
            $limit = $event->memoryLimitMb !== null ? " (memory limit {$event->memoryLimitMb} MB)" : ' (the server ran out of memory)';
            $this->watcher->signal($event->organizationId, strtolower($event->siteId), WatchTrigger::Crash, "{$event->label} was killed for running out of memory on {$event->serverName}{$limit}.",
                self::at($event->at));
        }
    }

    public function restartLoop(ServiceRestartLoop $event): void
    {
        if ($event->siteId !== null) {
            $this->watcher->signal($event->organizationId, strtolower($event->siteId), WatchTrigger::Crash, "{$event->label} restarted {$event->restarts} times in {$event->windowMinutes} minutes on {$event->serverName}.",
                // Restarts are counted over a window: only a window that began after the release went live is its own.
                self::at($event->since));
        }
    }

    public function issueOpened(IssueOpened $event): void
    {
        // Exceptions are the error-level issues (performance thresholds and missed heartbeats are not). Insights doesn't
        // record which release raised an issue, so a new one opened during the window is taken as the release's: this
        // trigger is off by default.
        if ($event->siteId !== null && $event->kind === IssueKind::Exception->value) {
            $this->watcher->signal($event->organizationId, strtolower($event->siteId), WatchTrigger::Issue, "New error in Insights: {$event->title}".($event->culprit ? " ({$event->culprit})" : '').'.', now());
        }
    }

    /** When an agent says it happened; unparseable: now. */
    private static function at(string $value): CarbonInterface
    {
        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return now();
        }
    }
}
