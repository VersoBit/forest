<?php

namespace Forest\Databases\Application\Jobs;

use Forest\Databases\Application\Actions\StartDrill;
use Forest\Databases\Contracts\DrillFrequency;
use Forest\Databases\Domain\Models\BackupSchedule;
use Forest\Identity\Contracts\CurrentOrganization;
use Forest\Kernel\Support\DueScheduleClaimer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Every ten minutes: start the restore drills of enabled schedules whose next_drill_at has passed. Each schedule is
 * claimed with a compare-and-set on next_drill_at (overlapping workers never drill it twice); missed drills collapse
 * into one.
 */
final class RunDueDrills implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function handle(StartDrill $start, CurrentOrganization $organization): void
    {
        DueScheduleClaimer::claim(
            BackupSchedule::query()
                ->where('enabled', true)
                ->where('drill', '!=', DrillFrequency::Off->value)
                ->whereNotNull('next_drill_at')
                ->where('next_drill_at', '<=', now()),
            'next_drill_at',
            fn (BackupSchedule $schedule): array => [
                'next_drill_at' => $schedule->drill->next(),
                'last_drill_at' => now(),
            ],
            fn (BackupSchedule $schedule) => $organization->run($schedule->organization_id, fn () => $start($schedule)),
            fn (BackupSchedule $schedule, Throwable $e) => Log::error('Scheduled restore drill failed to start.', ['schedule_id' => $schedule->id, 'exception' => $e->getMessage()]),
        );
    }
}
