<?php

namespace Forest\Databases\Application\Jobs;

use Forest\Databases\Application\Actions\RunBackupSchedule;
use Forest\Databases\Application\Actions\SaveBackupSchedule;
use Forest\Databases\Domain\Models\BackupSchedule;
use Forest\Identity\Contracts\CurrentOrganization;
use Forest\Kernel\Support\DueScheduleClaimer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Every minute: run enabled schedules whose next_run_at has passed. Each schedule is claimed with a
 * compare-and-set on next_run_at, so overlapping workers never run it twice. Missed runs (downtime)
 * collapse into one.
 */
final class RunDueBackups implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function handle(RunBackupSchedule $run, CurrentOrganization $organization): void
    {
        DueScheduleClaimer::claim(
            BackupSchedule::query()
                ->where('enabled', true)
                ->whereNotNull('next_run_at')
                ->where('next_run_at', '<=', now()),
            'next_run_at',
            fn (BackupSchedule $schedule): array => [
                'next_run_at' => SaveBackupSchedule::nextRun($schedule->cron),
                'last_run_at' => now(),
            ],
            fn (BackupSchedule $schedule) => $organization->run($schedule->organization_id, fn () => $run($schedule)),
            fn (BackupSchedule $schedule, Throwable $e) => Log::error('Scheduled database backup failed to start.', ['schedule_id' => $schedule->id, 'exception' => $e->getMessage()]),
        );
    }
}
