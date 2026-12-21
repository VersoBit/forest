<?php

use Forest\Alerting\Contracts\Alerts;
use Forest\Uptime\Application\Probing\Prober;
use Forest\Uptime\Domain\Enums\MonitorSource;
use Forest\Uptime\Domain\Enums\MonitorStatus;
use Forest\Uptime\Domain\Enums\MonitorType;
use Forest\Uptime\Domain\Models\Monitor;
use Forest\Uptime\Tests\Support\FakeProber;
use Forest\Uptime\Tests\Support\RecordingAlerts;

require_once __DIR__.'/Fakes.php';
require_once __DIR__.'/Pki.php';

/**
 * @return array{prober: FakeProber, alerts: RecordingAlerts}
 */
function uptime_fakes(): array
{
    // No real network in tests: no connectivity canaries, no APP_URL lookup.
    config(['uptime.retry_delay_ms' => 0, 'uptime.canaries' => []]);
    $prober = new FakeProber;
    $alerts = new RecordingAlerts;
    app()->instance(Prober::class, $prober);
    app()->instance(Alerts::class, $alerts);

    return ['prober' => $prober, 'alerts' => $alerts];
}

function uptime_monitor(string $organizationId, array $attributes = []): Monitor
{
    return Monitor::query()->create([
        'organization_id' => $organizationId,
        'source' => MonitorSource::User,
        'type' => MonitorType::Http,
        'name' => 'Shop',
        'url' => 'https://shop.example.com/',
        'status' => MonitorStatus::Pending,
        'next_check_at' => now(),
        ...$attributes,
    ]);
}
