<?php

namespace Forest\Databases\Application\Actions;

use Forest\Databases\Contracts\DrillOutcome;
use Forest\Databases\Contracts\DrillStatus;
use Forest\Databases\Domain\Models\Backup;
use Forest\Databases\Domain\Models\Drill;
use Forest\Databases\Events\DrillFinished;
use Forest\Identity\Contracts\AuditLog;

/**
 * Records a finished db.drill: its status, checks, duration and RTO estimate (download + restore), the backup's
 * "verified" mark, and an alert when it failed (a recovery notice when it passes again). A skipped drill (no room on
 * the server) only records why, with a hint to set a drill server.
 */
final class SettleDrill
{
    public function __construct(private readonly AuditLog $audit) {}

    /**
     * @param  array<string, mixed>  $result  db.drill $defs/result
     */
    public function __invoke(string $commandId, bool $succeeded, ?string $error, array $result): void
    {
        $drill = Drill::query()->where('command_id', $commandId)->first();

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
            Backup::query()->whereKey($drill->backup_id)->update(array_filter([
                'drill_status' => $outcome->status->value,
                'verified_at' => $outcome->status === DrillStatus::Passed ? now() : null,
            ], fn ($value) => $value !== null));
        }

        $this->audit->record('databases.drill_finished', 'backup_schedule', (string) $drill->schedule_id, [
            'drill_id' => $drill->id,
            'backup_id' => $drill->backup_id,
            'status' => $outcome->status->value,
        ], $drill->organization_id);

        self::alert($drill);
    }

    /** Failed and passed drills are alerting events (a pass only resolves an open failure). */
    public static function alert(Drill $drill): void
    {
        if ($drill->status === DrillStatus::Failed || $drill->status === DrillStatus::Passed) {
            DrillFinished::dispatch($drill->id, $drill->organization_id, $drill->schedule_id, $drill->backup_id, (string) ($drill->database_name ?? 'a database'),
                (string) $drill->server_name, $drill->status === DrillStatus::Passed, (string) ($drill->error ?? ''));
        }
    }
}
