<?php

namespace Forest\Volumes\Application\Actions;

use Forest\Databases\Contracts\Exceptions\KopiaUnavailable;
use Forest\Databases\Contracts\KopiaStorage;
use Forest\Identity\Contracts\AuditLog;
use Forest\Volumes\Domain\Models\VolumeBackup;
use Illuminate\Validation\ValidationException;

/**
 * Browses a Kopia volume snapshot directory tree straight from object storage via the control plane (audited).
 */
final class BrowseVolumeSnapshot
{
    public function __construct(
        private readonly KopiaStorage $kopia,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @return array{path: string, entries: list<array{name: string, path: string, type: string, size: int, mtime: string}>, total: int, truncated: bool}
     */
    public function __invoke(VolumeBackup $backup, string $path = ''): array
    {
        if (! $backup->isKopia() || ! $backup->restorable() || $backup->kopia_repository_id === null || $backup->kopia_root_id === null) {
            throw ValidationException::withMessages(['backup' => 'Only restorable Kopia volume snapshots can be browsed.']);
        }

        $clean = BrowseVolume::relative($path);

        try {
            $result = $this->kopia->browse($backup->organization_id, $backup->kopia_repository_id, $backup->kopia_root_id, $clean);
        } catch (KopiaUnavailable $e) {
            throw ValidationException::withMessages(['backup' => $e->getMessage()]);
        }

        $this->audit->record('volumes.snapshot_browsed', 'volume', (string) $backup->volume_id, [
            'backup_id' => $backup->id,
            'snapshot_id' => $backup->kopia_snapshot_id,
            'path' => $clean,
        ], $backup->organization_id);

        return $result;
    }
}
