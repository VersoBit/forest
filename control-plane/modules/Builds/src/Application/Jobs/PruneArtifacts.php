<?php

namespace Forest\Builds\Application\Jobs;

use Forest\Builds\Application\ArtifactPruner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Hourly (and after deployments / deletions): keep the newest N distinct artifacts per site (and none older than
 * max_age_days), delete the rest from storage, remove stale/orphan local files on full sweeps, and drop old build logs.
 */
final class PruneArtifacts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public readonly ?string $siteId = null) {}

    public function handle(ArtifactPruner $pruner): void
    {
        $pruner->prune($this->siteId);
    }
}
