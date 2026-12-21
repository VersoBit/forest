<?php

namespace Forest\Deployments\Application\Listeners;

use Forest\Builds\Events\BuildCancelled;
use Forest\Builds\Events\BuildFailed;
use Forest\Builds\Events\BuildSucceeded;
use Forest\Deployments\Application\Orchestration\Orchestrator;
use Illuminate\Contracts\Queue\ShouldQueue;

final class HandleBuildEvents implements ShouldQueue
{
    public function __construct(private readonly Orchestrator $orchestrator) {}

    public function succeeded(BuildSucceeded $event): void
    {
        $this->orchestrator->buildSettled($event->buildId, true, null);
    }

    public function failed(BuildFailed $event): void
    {
        $this->orchestrator->buildSettled($event->buildId, false, $event->status === 'timed_out' ? "Build timed out: {$event->error}" : $event->error);
    }

    public function cancelled(BuildCancelled $event): void
    {
        $this->orchestrator->buildSettled($event->buildId, false, null, cancelled: true);
    }
}
