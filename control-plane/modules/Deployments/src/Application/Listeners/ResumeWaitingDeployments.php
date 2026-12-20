<?php

namespace Forest\Deployments\Application\Listeners;

use Forest\Deployments\Application\Orchestration\DeploymentQueue;
use Forest\Sites\Events\SiteTargetFailed;
use Forest\Sites\Events\SiteTargetReady;
use Forest\Sites\Events\SiteTargetsChanged;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * A site's servers changed preparation state: start, keep or fail its deployment waiting for them.
 */
final class ResumeWaitingDeployments implements ShouldQueue
{
    public function __construct(private readonly DeploymentQueue $queue) {}

    public function handle(SiteTargetReady|SiteTargetFailed|SiteTargetsChanged $event): void
    {
        $this->queue->resume($event->siteId);
    }
}
