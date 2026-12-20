<?php

namespace Forest\Deployments\Application\Listeners;

use Forest\Builds\Events\BuildOutputReceived;
use Forest\Deployments\Application\Orchestration\DeploymentLog;
use Forest\Deployments\Domain\Enums\StepKind;
use Forest\Deployments\Domain\Models\DeploymentStep;

/**
 * Build log lines become deployment output (phase "build"). Synchronous: one indexed lookup.
 */
final class RecordBuildOutput
{
    public function __construct(private readonly DeploymentLog $log) {}

    public function handle(BuildOutputReceived $event): void
    {
        if ($event->deploymentId === null || $event->lines === []) {
            return;
        }

        $step = DeploymentStep::query()->where('build_id', $event->buildId)->where('kind', StepKind::Build)->first();

        if ($step === null) {
            return;
        }

        $this->log->stepOutput($step, null, $event->lines);
    }
}
