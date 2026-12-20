<?php

namespace Forest\Deployments\Application\Jobs;

use Forest\Deployments\Application\Orchestration\DeploymentQueue;
use Forest\Deployments\Application\Orchestration\Orchestrator;
use Forest\Deployments\Domain\Enums\DeploymentStatus;
use Forest\Deployments\Domain\Enums\StepStatus;
use Forest\Deployments\Domain\Models\Deployment;
use Forest\Deployments\Domain\Models\DeploymentStep;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Every minute: resume deployments whose progress events were lost (worker crash, missed event)
 * by reconciling long-running steps against the agent / build status, and start queued
 * deployments of idle sites; start (or time out) deployments waiting for their servers.
 */
final class ReconcileDeployments implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(Orchestrator $orchestrator, DeploymentQueue $queue): void
    {
        $stale = now()->subSeconds((int) config('deployments.reconcile_after_seconds', 120));

        $deploymentIds = DeploymentStep::query()->where('status', StepStatus::Running)->where('updated_at', '<', $stale)
            ->distinct()->pluck('deployment_id');

        foreach ($deploymentIds as $id) {
            $orchestrator->reconcile((string) $id);
        }

        // Active deployments with nothing running (e.g. crashed between settle and dispatch).
        Deployment::query()->whereIn('status', DeploymentStatus::active())->where('updated_at', '<', $stale)->pluck('id')
            ->each(fn ($id) => $orchestrator->reconcile((string) $id));

        // Waiting deployments: start them if a readiness event was missed, or fail them after the timeout.
        foreach (DeploymentQueue::waitingSites() as $siteId) {
            $queue->resume($siteId);
        }

        Deployment::query()->where('status', DeploymentStatus::Queued)->distinct()->pluck('site_id')
            ->each(fn ($siteId) => $queue->startNext((string) $siteId));
    }
}
