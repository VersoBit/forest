<?php

namespace Forest\Builds\Application\Listeners;

use Forest\Builds\Application\ArtifactPruner;
use Forest\Deployments\Events\DeploymentSucceeded;
use Illuminate\Contracts\Queue\ShouldQueue;

final class PruneSiteArtifacts implements ShouldQueue
{
    public function __construct(private readonly ArtifactPruner $pruner) {}

    public function handle(DeploymentSucceeded $event): void
    {
        $this->pruner->prune($event->siteId);
    }
}
