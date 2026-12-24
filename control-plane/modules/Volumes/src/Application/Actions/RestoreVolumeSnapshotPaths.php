<?php

namespace Forest\Volumes\Application\Actions;

use Forest\Databases\Contracts\Exceptions\KopiaUnavailable;
use Forest\Databases\Contracts\KopiaStorage;
use Forest\Identity\Contracts\AuditLog;
use Forest\Servers\Contracts\ServerDirectory;
use Forest\Sites\Contracts\SiteDirectory;
use Forest\Volumes\Application\AgentCommands;
use Forest\Volumes\Contracts\VolumeKind;
use Forest\Volumes\Domain\Enums\OperationKind;
use Forest\Volumes\Domain\Enums\OperationStatus;
use Forest\Volumes\Domain\Enums\VolumeStatus;
use Forest\Volumes\Domain\Models\Operation;
use Forest\Volumes\Domain\Models\VolumeBackup;
use Illuminate\Validation\ValidationException;

/**
 * Restores selected files or folders from a Kopia volume snapshot back into the source volume via os.Root.
 */
final class RestoreVolumeSnapshotPaths
{
    public function __construct(
        private readonly AgentCommands $commands,
        private readonly KopiaStorage $kopia,
        private readonly ServerDirectory $servers,
        private readonly SiteDirectory $sites,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @param  list<string>  $paths
     */
    public function __invoke(
        VolumeBackup $backup,
        array $paths,
        ?string $targetSubpath = null,
        bool $overwrite = false,
        ?string $actorId = null,
    ): Operation {
        if (! $backup->isKopia() || ! $backup->restorable() || $backup->kopia_repository_id === null || $backup->kopia_root_id === null) {
            throw ValidationException::withMessages(['backup' => 'Only restorable Kopia snapshots support granular path restore.']);
        }

        $volume = $backup->volume()->with('attachments')->first();

        if ($volume === null || ! $volume->supportsKopia()) {
            throw ValidationException::withMessages(['backup' => 'The source volume no longer exists or cannot receive restored files.']);
        }

        if ($volume->status !== VolumeStatus::Active && $volume->kind !== VolumeKind::SharedPath) {
            throw ValidationException::withMessages(['volume' => "The volume is {$volume->status->value}."]);
        }

        $cleanPaths = [];

        foreach ($paths as $raw) {
            $rel = BrowseVolume::relative((string) $raw);

            if ($rel === '') {
                throw ValidationException::withMessages(['paths' => 'Choose one or more files or folders inside the snapshot.']);
            }

            $cleanPaths[] = $rel;
        }

        $cleanPaths = array_values(array_unique($cleanPaths));

        if ($cleanPaths === [] || count($cleanPaths) > 200) {
            throw ValidationException::withMessages(['paths' => 'Select between 1 and 200 files or folders.']);
        }

        $subpath = $targetSubpath !== null && trim($targetSubpath) !== '' ? BrowseVolume::relative($targetSubpath) : null;

        $serverId = $volume->server_id;

        if ($serverId === null && $volume->kind === VolumeKind::SharedPath) {
            $siteId = $volume->attachments->first()?->attachable_id;
            $serverId = $siteId !== null ? $this->sites->leader($siteId)?->serverId : null;
        }

        if ($serverId === null) {
            throw ValidationException::withMessages(['volume' => 'The volume has no active server to restore onto.']);
        }

        $server = $this->servers->find($serverId);

        try {
            $connection = $this->kopia->connection($backup->organization_id, $backup->kopia_repository_id, $server?->arch);
        } catch (KopiaUnavailable $e) {
            throw ValidationException::withMessages(['backup' => $e->getMessage()]);
        }

        $operation = Operation::query()->create([
            'organization_id' => $backup->organization_id,
            'volume_id' => $volume->id,
            'kind' => OperationKind::Restore,
            'status' => OperationStatus::Running,
            'step' => 'restore_paths',
            'meta' => array_filter([
                'backup_id' => $backup->id,
                'mode' => 'paths',
                'paths' => $cleanPaths,
                'target_subpath' => $subpath,
                'overwrite' => $overwrite,
            ], fn ($v) => $v !== null),
            'requested_by' => $actorId,
        ]);

        $payload = array_filter([
            'mode' => 'paths',
            'volume' => $volume->ref(),
            'kopia' => $connection->payload,
            'root_id' => $backup->kopia_root_id,
            'paths' => $cleanPaths,
            'target_subpath' => $subpath,
            'overwrite' => $overwrite,
        ], fn ($v) => $v !== null);

        try {
            $handle = $this->commands->dispatch($serverId, 'kopia.volume.restore', $payload, "kopia.volume.restore:{$operation->id}", 'server_id');
        } catch (ValidationException $e) {
            $operation->delete();
            throw $e;
        }

        $operation->forceFill(['command_id' => $handle->id])->save();

        $this->audit->record('volumes.snapshot_paths_restored', 'volume', $volume->id, [
            'backup_id' => $backup->id,
            'operation_id' => $operation->id,
            'paths' => count($cleanPaths),
            'overwrite' => $overwrite,
        ], $backup->organization_id);

        return $operation;
    }
}
