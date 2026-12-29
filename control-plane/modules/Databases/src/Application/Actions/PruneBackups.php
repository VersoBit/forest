<?php

namespace Forest\Databases\Application\Actions;

use Forest\Databases\Contracts\Exceptions\KopiaUnavailable;
use Forest\Databases\Contracts\KopiaStorage;
use Forest\Databases\Domain\Enums\BackupStatus;
use Forest\Databases\Domain\Models\Backup;
use Forest\Databases\Domain\Models\BackupSchedule;
use Forest\Databases\Infrastructure\ObjectStorage\ObjectStores;
use Forest\Databases\Infrastructure\ObjectStorage\StorageRequestFailed;
use Forest\Identity\Contracts\AuditLog;
use Forest\Kernel\Support\BackupRetention;
use Illuminate\Support\Collection;

/**
 * Applies a schedule's retention (count and/or age) per database: objects are removed with a signed
 * DELETE from the control plane and the rows kept as "pruned" history. The newest successful backup
 * of each database is never pruned.
 */
final class PruneBackups
{
    public function __construct(
        private readonly ObjectStores $stores,
        private readonly AuditLog $audit,
        private readonly KopiaStorage $kopia,
    ) {}

    /**
     * @return int number of objects deleted
     */
    public function __invoke(BackupSchedule $schedule): int
    {
        if ($schedule->retention_count === null && $schedule->retention_days === null) {
            return 0;
        }

        /** @var Collection<string, Collection<int, Backup>> $byDatabase */
        $byDatabase = Backup::query()
            ->with('storageProvider')
            ->where('schedule_id', $schedule->id)
            ->where('status', BackupStatus::Succeeded)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('database_name');

        $pruned = 0;

        foreach ($byDatabase as $backups) {
            foreach (BackupRetention::select($backups->values(), $schedule->retention_count, $schedule->retention_days, now()) as $backup) {
                if ($this->prune($backup)) {
                    $pruned++;
                }
            }
        }

        if ($pruned > 0) {
            $this->audit->record('databases.backups_pruned', 'backup_schedule', $schedule->id, ['count' => $pruned], $schedule->organization_id);
        }

        return $pruned;
    }

    public function prune(Backup $backup): bool
    {
        if ($backup->isKopia()) {
            if ($backup->kopia_repository_id === null || $backup->kopia_snapshot_id === null) {
                $backup->forceFill(['prune_error' => 'Kopia snapshot reference is missing.'])->save();

                return false;
            }

            try {
                $this->kopia->deleteSnapshot($backup->organization_id, $backup->kopia_repository_id, $backup->kopia_snapshot_id);
            } catch (KopiaUnavailable $e) {
                $backup->forceFill(['prune_error' => mb_substr($e->getMessage(), 0, 1000)])->save();

                return false;
            }

            $backup->forceFill(['status' => BackupStatus::Pruned, 'pruned_at' => now(), 'prune_error' => null])->save();

            return true;
        }

        if (! $backup->storageProvider) {
            $backup->forceFill(['prune_error' => 'Storage provider was deleted.'])->save();

            return false;
        }

        try {
            $this->stores->for($backup->storageProvider)->delete($backup->object_key);
        } catch (StorageRequestFailed $e) {
            $backup->forceFill(['prune_error' => mb_substr($e->getMessage(), 0, 1000)])->save();

            return false;
        }

        $backup->forceFill(['status' => BackupStatus::Pruned, 'pruned_at' => now(), 'prune_error' => null])->save();

        return true;
    }
}
