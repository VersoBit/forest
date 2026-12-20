<?php

namespace Forest\Alerting\Infrastructure;

use Forest\Alerting\Application\Jobs\RouteAlert;
use Forest\Alerting\Contracts\Alerts;
use Forest\Alerting\Contracts\Data\AlertData;

final class QueuedAlerts implements Alerts
{
    public function raise(AlertData $alert): void
    {
        RouteAlert::dispatch($alert)->onQueue((string) config('alerting.queue', 'default'));
    }
}
