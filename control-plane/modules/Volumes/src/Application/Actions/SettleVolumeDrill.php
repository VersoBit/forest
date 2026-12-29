<?php

namespace Forest\Volumes\Application\Actions;

use Forest\Databases\Contracts\DrillOutcome;
use Forest\Databases\Contracts\DrillStatus;
use Forest\Identity\Contracts\AuditLog;
use Forest\Volumes\Domain\Models\VolumeBackup;
use Forest\Volumes\Domain\Models\VolumeDrill;
use Forest\Volumes\Events\VolumeDrillFinished;

/**
 * Records a finished volume.drill: status, checks, duration, RTO estimate, the archive's "verified" mark, and an alert
 * when it failed.
 */
final class SettleVolumeDrill
{
    public function __construct(private readonly AuditLog $audit) {}

    /**
     * @param  array<string, mixed>  $result  volume.drill $defs/result
     */
    public function __invoke(string $commandId, bool $succeeded, ?string $error, array $result): void
    {
        $drill = VolumeDrill::query()->where('command_id', $commandId)->first();

        if ($drill === null || $drill->status->isFinished()) {
            return;
        }

        $outcome = DrillOutcome::fromAgent($succeeded, $error, $result, $drill->schedule?->drill_server_id !== null);

        $drill->forceFill([
            'status' => $outcome->status,
            'reason' => $outcome->reason,
            'checks' => $outcome->checks !== [] ? $outcome->checks : null,
            'duration_ms' => $outcome->durationMs,
            'rto_estimate_seconds' => $outcome->rtoEstimateSeconds,
            'error' => $outcome->error,
            'finished_at' => now(),
        ])->save();

        if ($outcome->status !== DrillStatus::Skipped && $drill->backup_id !== null) {
            VolumeBackup::query()->whereKey($drill->backup_id)->update(array_filter([
                'drill_status' => $outcome->status->value,
                'verified_at' => $outcome->status === DrillStatus::Passed ? now() : null,
            ], fn ($value) => $value !== null));
        }

        $this->audit->record('volumes.drill_finished', 'volume', (string) $drill->volume_id, [
            'drill_id' => $drill->id,
            'backup_id' => $drill->backup_id,
            'status' => $outcome->status->value,
        ], $drill->organization_id);

        self::alert($drill);
    }

    public static function alert(VolumeDrill $drill): void
    {
        if ($drill->status === DrillStatus::Failed || $drill->status === DrillStatus::Passed) {
            VolumeDrillFinished::dispatch($drill->id, $drill->organization_id, $drill->schedule_id, $drill->volume_id, (string) ($drill->volume_name ?? 'a volume'),
                $drill->status === DrillStatus::Passed, (string) ($drill->error ?? ''));
        }
    }
}
