<?php

namespace Forest\Volumes\Application\Actions;

use Forest\Identity\Contracts\AuditLog;
use Forest\Kernel\Security\BackupKeys;
use Forest\Volumes\Application\Transfers;
use Forest\Volumes\Contracts\VolumeKind;
use Forest\Volumes\Domain\Enums\OperationKind;
use Forest\Volumes\Domain\Enums\OperationStatus;
use Forest\Volumes\Domain\Models\Operation;
use Forest\Volumes\Domain\Models\Volume;
use Forest\Volumes\Domain\Models\VolumeBackup;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Restore a backup into a NEW volume (never over live data). With $swap, the services of the backed-up volume are
 * switched to the restored one and redeployed once it is ready; the old volume stays until someone deletes it.
 * With $relocate (its server is gone: the Recovery wizard) the swap goes to another server, and a compose stack's
 * volume keeps its Docker name and compose key there, so the stack's next deploy mounts the restored data.
 */
final class RestoreVolumeBackup
{
    public function __construct(
        private readonly CreateVolume $create,
        private readonly Transfers $transfers,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @throws ValidationException
     */
    public function __invoke(VolumeBackup $backup, string $serverId, string $name, ?int $sizeBytes = null, bool $swap = false, ?string $actorId = null, #[\SensitiveParameter] ?string $identity = null, bool $relocate = false): Operation
    {
        if (! $backup->restorable()) {
            throw ValidationException::withMessages(['backup' => 'Only successful, encrypted backups whose storage provider still exists can be restored.']);
        }

        if ($backup->isCustomerHeld() && ! BackupKeys::validIdentity(trim((string) $identity))) {
            throw ValidationException::withMessages(['identity' => 'This backup\'s key is customer-held: paste the age identity (AGE-SECRET-KEY-1…) that matches its recipient.']);
        }

        $source = $backup->volume_id !== null ? Volume::query()->find($backup->volume_id) : null;

        if ($source !== null && $source->holdsDatabase()) {
            throw ValidationException::withMessages(['backup' => 'A database’s data volume is restored with the database.']);
        }

        if ($swap && ($source === null || ($source->server_id !== $serverId && ! $relocate))) {
            throw ValidationException::withMessages(['swap' => 'Swapping needs the backed-up volume, and a restore on its server.']);
        }

        $size = $backup->volume_kind === VolumeKind::Sized ? self::size($backup, $sizeBytes) : null;
        $target = $this->create->prepare($backup->organization_id, $serverId, $name, $backup->volume_kind, $size, labels: (array) ($source?->labels ?? []), actorId: $actorId);

        if ($relocate && $source !== null && $source->composeKey() !== null) {
            $target->forceFill(['docker_name' => $source->docker_name, 'options' => $source->options]);
        }

        $operation = DB::transaction(function () use ($target, $backup, $source, $swap, $actorId) {
            CreateVolume::save($target);

            return Operation::query()->create([
                'organization_id' => $backup->organization_id,
                'volume_id' => $target->id,
                'kind' => OperationKind::Restore,
                'status' => OperationStatus::Running,
                'meta' => array_filter(['backup_id' => $backup->id, 'swap_from' => $swap ? $source?->id : null]),
                'requested_by' => $actorId,
            ]);
        });

        try {
            $this->transfers->restore($operation, $backup, $target, identity: $identity);
        } catch (ValidationException $e) {
            $operation->delete();
            $target->delete();

            throw $e;
        }

        $this->audit->record('volumes.restore_started', 'volume', $target->id, ['name' => $target->name, 'backup_id' => $backup->id, 'from' => $backup->volume_name, 'swap' => $swap], $backup->organization_id);

        return $operation;
    }

    /** A sized volume large enough for the snapshot: the backed-up limit, the asked size, or a fifth over its data. */
    private static function size(VolumeBackup $backup, ?int $asked): int
    {
        $needed = (int) ceil(((int) $backup->uncompressed_bytes) * 1.2);

        return max((int) config('volumes.min_size_bytes'), (int) $backup->volume_size_bytes, (int) $asked, $needed);
    }
}
