<?php

namespace Forest\Deployments\Http\Controllers;

use Forest\Deployments\Domain\Models\Deployment;
use Forest\Deployments\Domain\Models\DeploymentStep;
use Forest\Deployments\Domain\Models\DeploymentTarget;

trait PresentsDeployments
{
    /**
     * Shape of `api.Deployment` in the Go CLI (plus a few extras).
     *
     * @return array<string, mixed>
     */
    protected function deploymentResource(Deployment $deployment): array
    {
        return [
            'id' => $deployment->id,
            'site_id' => $deployment->site_id,
            'number' => $deployment->number,
            'status' => $deployment->status->value,
            'phase' => $deployment->phase,
            'trigger' => $deployment->trigger->value,
            'strategy' => $deployment->strategy?->value,
            'branch' => $deployment->branch,
            'commit' => $deployment->commit,
            'message' => $deployment->commit_message,
            'author' => $deployment->commit_author,
            'release_id' => $deployment->release_id,
            'build_id' => $deployment->build_id,
            'rolled_back' => $deployment->rolled_back,
            // Set when the watch after the release went live tripped: why it rolled back (or only alerted).
            'rolled_back_reason' => $deployment->rolled_back_reason,
            'rolled_back_at' => $deployment->rolled_back_at?->toIso8601String(),
            // A rollback deployment started by the watch of that deployment.
            'auto_rollback_of' => $deployment->auto_rollback_of,
            'watch' => $deployment->watch?->toApi(),
            // A compose stack's bootstrap pass: only these services run until its split-out sites are live and the
            // full stack deploys (docs/COMPOSE_TEMPLATES.md §1.7).
            'partial' => ($bootstrap = (array) $deployment->setting('bootstrap', [])) !== [] ? ['services' => $bootstrap, 'awaits_sites' => (array) $deployment->setting('awaits_sites', [])] : null,
            'url' => $deployment->url(),
            'error' => $deployment->error,
            // Set while status is `waiting`: "Waiting for 2 servers to finish preparing: web-1, web-2".
            'waiting_reason' => $deployment->waiting_reason,
            'waiting_since' => $deployment->waiting_since?->toIso8601String(),
            'created_at' => $deployment->created_at->toIso8601String(),
            'started_at' => $deployment->started_at?->toIso8601String(),
            'finished_at' => $deployment->finished_at?->toIso8601String(),
        ];
    }

    /**
     * Targets with their per-phase timeline.
     *
     * @return list<array<string, mixed>>
     */
    protected function targetsResource(Deployment $deployment): array
    {
        $deployment->loadMissing(['targets', 'steps']);
        $steps = $deployment->steps->groupBy('target_id');

        return $deployment->targets->map(fn (DeploymentTarget $target) => [
            'id' => $target->id,
            'server_id' => $target->server_id,
            'server_name' => $target->server_name,
            'role' => $target->role,
            'batch' => $target->batch,
            'status' => $target->status->value,
            'activated' => $target->activated,
            'error' => $target->error,
            'steps' => ($steps->get($target->id) ?? collect())->map(fn (DeploymentStep $step) => $this->stepResource($step))->values(),
        ])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function stepResource(DeploymentStep $step): array
    {
        return [
            'id' => $step->id,
            'key' => $step->key,
            'kind' => $step->kind->value,
            'label' => $step->label(),
            'phase' => $step->phase,
            'rollback' => $step->rollback,
            'batch' => $step->batch,
            'status' => $step->status->value,
            'command_id' => $step->command_id,
            'build_id' => $step->build_id,
            'exit_code' => $step->exit_code,
            'error' => $step->error,
            'started_at' => $step->started_at?->toIso8601String(),
            'finished_at' => $step->finished_at?->toIso8601String(),
            'duration_ms' => $step->started_at && $step->finished_at ? (int) $step->started_at->diffInMilliseconds($step->finished_at, true) : null,
        ];
    }

    /**
     * Deployment-level steps (the build).
     *
     * @return list<array<string, mixed>>
     */
    protected function globalSteps(Deployment $deployment): array
    {
        $deployment->loadMissing('steps');

        return $deployment->steps->whereNull('target_id')->map(fn (DeploymentStep $s) => $this->stepResource($s))->values()->all();
    }
}
