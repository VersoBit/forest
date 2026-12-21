<?php

namespace Forest\Alerting\Application\Jobs;

use Forest\Alerting\Application\AlertRouter;
use Forest\Alerting\Contracts\Data\AlertData;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RouteAlert implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly AlertData $alert) {}

    public function handle(AlertRouter $router): void
    {
        $router->route($this->alert);
    }
}
