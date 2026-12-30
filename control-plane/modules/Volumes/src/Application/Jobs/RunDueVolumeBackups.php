<?php

namespace Forest\Volumes\Application\Jobs;

use Forest\Identity\Contracts\CurrentOrganization;
use Forest\Kernel\Support\DueScheduleClaimer;
use Forest\Volumes\Application\Actions\RunVolumeBackup;
use Forest\Volumes\Application\Actions\SaveBackupSchedule;
use Forest\Volumes\Domain\Models\BackupSchedule;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Every minute: back up the volumes whose schedule is due. Each schedule is claimed with a compare-and-set on
 * next_run_at (overlapping workers never run it twice); missed runs collapse into one.
 */
final class RunDueVolumeBackups implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function handle(RunVolumeBackup $run, CurrentOrganization $organization): void
    {
        DueScheduleClaimer::claim(
            BackupSchedule::query()
                ->with('volume')
                ->where('enabled', true)
                ->whereNotNull('next_run_at')
                ->where('next_run_at', '<=', now()),
            'next_run_at',
            fn (BackupSchedule $schedule): array => [
                'next_run_at' => SaveBackupSchedule::nextRun($schedule->cron),
                'last_run_at' => now(),
            ],
            fn (BackupSchedule $schedule) => $organization->run($schedule->organization_id, fn () => $run(
                $schedule->volume,
                (string) $schedule->storage_provider_id,
                $schedule->consistency,
                'scheduled',
                $schedule->id,
            )),
            fn (BackupSchedule $schedule, Throwable $e) => Log::error('Scheduled volume backup failed to start.', ['schedule_id' => $schedule->id, 'exception' => $e->getMessage()]),
        );
    }
}
