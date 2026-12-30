<?php

use Forest\Alerting\Contracts\Alerts;
use Forest\Alerting\Contracts\Data\AlertData;
use Forest\Deployments\Contracts\DeploymentTrigger;
use Forest\Sites\Domain\Models\Site;

require_once __DIR__.'/../../../Databases/tests/Support/helpers.php';
require_once __DIR__.'/../../../Processes/tests/Support/helpers.php';
require_once __DIR__.'/../../../Projects/tests/Support/helpers.php';
require_once __DIR__.'/../../../../tests/Support/FakeAgentGateway.php';

/**
 * Write state/dr.json as forest-ctl does and point the panel at it. Null removes it (forest-ctl never ran).
 *
 * @param  array<string, mixed>|null  $overrides
 */
function recovery_status_file(?array $overrides = []): string
{
    $path = sys_get_temp_dir().'/forest-recovery-test-'.getmypid().'.json';
    config(['recovery.status_path' => $path]);

    if ($overrides === null) {
        @unlink($path);

        return $path;
    }

    $status = array_replace_recursive([
        'version' => 1,
        'updated_at' => now()->toIso8601String(),
        'forest_version' => 'v0.10.0',
        'configured' => true,
        'encrypted' => true,
        'target' => 's3://dr-bucket/forest',
        'endpoint' => 'https://s3.example.com',
        'schedule_hours' => 6,
        'drill_schedule' => 'monthly',
        'include_registry' => false,
        'include_artifacts' => false,
        'last_backup' => ['name' => 'forest-backup-x.tar.gz.enc', 'at' => now()->subHour()->toIso8601String(), 'size_bytes' => 1234, 'uploaded' => true, 'encrypted' => true, 'kek_id' => 'abcd'],
        'last_failure' => ['at' => null, 'error' => null],
        'last_drill' => ['at' => now()->subDays(3)->toIso8601String(), 'ok' => true, 'backup' => 'forest-backup-x.tar.gz.enc', 'duration_s' => 95, 'message' => 'all checks passed'],
    ], $overrides);

    file_put_contents($path, json_encode($status));

    return $path;
}

final class RecoveryRecordingAlerts implements Alerts
{
    /** @var list<AlertData> */
    public array $raised = [];

    public function raise(AlertData $alert): void
    {
        $this->raised[] = $alert;
    }

    /** @return list<AlertData> */
    public function of(string $type, ?bool $resolves = null): array
    {
        return array_values(array_filter($this->raised, fn (AlertData $alert) => $alert->type === $type && ($resolves === null || $alert->resolves === $resolves)));
    }
}

function recovery_alerts(): RecoveryRecordingAlerts
{
    $alerts = new RecoveryRecordingAlerts;
    app()->instance(Alerts::class, $alerts);

    return $alerts;
}

/** Deploys the recovery triggers: a queued deployment row, settled by the test. */
final class RecoveryFakeDeploys implements DeploymentTrigger
{
    /** @var list<string> */
    public array $sites = [];

    public function deploy(string $siteId, ?string $requestedBy = null, ?string $commit = null, ?string $message = null, ?string $author = null): string
    {
        $this->sites[] = $siteId;

        return projects_deployment(Site::query()->findOrFail($siteId), 'queued', ['commit_message' => $message])->id;
    }
}
