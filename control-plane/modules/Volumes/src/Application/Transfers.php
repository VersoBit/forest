<?php

namespace Forest\Volumes\Application;

use Forest\Databases\Contracts\BackupStorage;
use Forest\Databases\Contracts\Exceptions\KopiaUnavailable;
use Forest\Databases\Contracts\Exceptions\StorageUnavailable;
use Forest\Databases\Contracts\KopiaStorage;
use Forest\Kernel\Security\BackupKeys;
use Forest\Kernel\Security\DecryptionFailed;
use Forest\Servers\Contracts\ServerDirectory;
use Forest\Volumes\Application\Actions\PruneVolumeBackups;
use Forest\Volumes\Domain\Enums\BackupStatus;
use Forest\Volumes\Domain\Enums\OperationKind;
use Forest\Volumes\Domain\Enums\VolumeStatus;
use Forest\Volumes\Domain\Models\Attachment;
use Forest\Volumes\Domain\Models\Operation;
use Forest\Volumes\Domain\Models\Volume;
use Forest\Volumes\Domain\Models\VolumeBackup;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Data moving between volumes through object storage: a backup restored into a new volume (restores, and the second
 * half of clones and moves to another server), attachments handed from one volume to another.
 */
final class Transfers
{
    public function __construct(
        private readonly AgentCommands $commands,
        private readonly BackupStorage $storage,
        private readonly Redeployer $redeployer,
        private readonly PruneVolumeBackups $prune,
        private readonly BackupKeys $keys,
        private readonly KopiaStorage $kopia,
        private readonly ServerDirectory $servers,
    ) {}

    /**
     * volume.restore of $backup into $target (saved, pending): the agent creates it, checks it is empty, downloads the
     * snapshot from a presigned GET URL and verifies its sha256 before decrypting and unpacking it. A customer-held
     * archive needs the customer's age identity (used for this command only).
     *
     * @throws ValidationException when $background is false and the agent is not connected
     */
    public function restore(Operation $operation, VolumeBackup $backup, Volume $target, bool $background = false, #[\SensitiveParameter] ?string $identity = null): bool
    {
        if ($backup->isKopia()) {
            $server = $this->servers->find((string) $target->server_id);

            try {
                $connection = $this->kopia->connection($backup->organization_id, $backup->kopia_repository_id, $server?->arch);
            } catch (KopiaUnavailable $e) {
                $this->failed($operation, $target, $e->getMessage());

                return false;
            }

            $payload = array_filter([
                'mode' => 'volume',
                ...AgentCommands::createPayload($target),
                'kopia' => $connection->payload,
                'root_id' => $backup->kopia_root_id,
            ], fn ($v) => $v !== null);
            $key = "kopia.volume.restore:{$operation->id}";

            $handle = $background
                ? $this->commands->tryDispatch((string) $target->server_id, 'kopia.volume.restore', $payload, $key)
                : $this->commands->dispatch((string) $target->server_id, 'kopia.volume.restore', $payload, $key, 'server_id');

            if ($handle === null) {
                $this->failed($operation, $target, AgentCommands::NOT_CONNECTED);

                return false;
            }

            $target->forceFill(['command_id' => $handle->id])->save();
            $operation->forceFill(['step' => 'restore', 'command_id' => $handle->id, 'meta' => [...(array) $operation->meta, 'backup_id' => $backup->id]])->save();

            return true;
        }

        try {
            $url = $this->storage->presignGet($backup->organization_id, (string) $backup->storage_provider_id, $backup->object_key);
            $encryption = $this->keys->opening((string) $backup->encryption_mode, $backup->wrapped_key, $backup->organization_id, $backup->id, $identity);
        } catch (StorageUnavailable|DecryptionFailed|InvalidArgumentException $e) {
            $this->failed($operation, $target, $e->getMessage());

            return false;
        }

        $payload = array_filter([
            ...AgentCommands::createPayload($target),
            'encryption' => $encryption,
            'source' => ['kind' => 'url', 'url' => $url],
            'sha256' => $backup->sha256,
            'plaintext_sha256' => $backup->plaintext_sha256,
            // The agent stops downloading past the recorded size, and unpacking past the unpacked one.
            'archive_bytes' => $backup->size_bytes ?: null,
            'uncompressed_bytes' => $backup->uncompressed_bytes ?: null,
        ], fn ($v) => $v !== null);
        $key = "volume.restore:{$operation->id}";

        $handle = $background
            ? $this->commands->tryDispatch((string) $target->server_id, 'volume.restore', $payload, $key)
            : $this->commands->dispatch((string) $target->server_id, 'volume.restore', $payload, $key, 'server_id');

        if ($handle === null) {
            $this->failed($operation, $target, AgentCommands::NOT_CONNECTED);

            return false;
        }

        $target->forceFill(['command_id' => $handle->id])->save();
        $operation->forceFill(['step' => 'restore', 'command_id' => $handle->id, 'meta' => [...(array) $operation->meta, 'backup_id' => $backup->id]])->save();

        return true;
    }

    /**
     * Point every attachment of $from at $to (a restore swapped in, a move) and redeploy the sites concerned.
     *
     * @return list<string> the sites redeployed
     */
    public function handOver(Volume $from, Volume $to, ?string $actorId, string $reason): array
    {
        $siteIds = DB::transaction(function () use ($from, $to) {
            $attachments = Attachment::query()->where('volume_id', $from->id)->lockForUpdate()->get();
            Attachment::query()->whereIn('id', $attachments->modelKeys())->update(['volume_id' => $to->id]);

            return $attachments->map(fn (Attachment $attachment) => $attachment->siteId())->filter()->values()->all();
        });

        return $this->redeployer->redeploy($siteIds, $actorId, $reason);
    }

    /**
     * Remove a backup that only carried data between servers (moves, clones) once it was restored.
     */
    public function discard(?VolumeBackup $backup): void
    {
        if ($backup === null || $backup->status !== BackupStatus::Succeeded || in_array($backup->trigger, ['manual', 'scheduled'], true)) {
            return;
        }

        $this->prune->prune($backup);
    }

    public function failed(Operation $operation, ?Volume $target, string $error): void
    {
        $operation->fail($error);

        // A move stopped the services for its archive: they come back on the source volume.
        $source = $operation->kind === OperationKind::Move ? Volume::query()->with('attachments')->find($operation->meta('source_id')) : null;

        if ($source !== null) {
            $this->redeployer->redeploy($source->attachments->map(fn (Attachment $attachment) => $attachment->siteId())->filter()->values()->all(),
                $operation->requested_by, "Volume {$source->name} could not be moved: back on its server");
        }

        if ($target !== null && $target->exists && $target->status === VolumeStatus::Pending) {
            $target->forceFill(['status' => VolumeStatus::Failed, 'status_message' => mb_substr($error, 0, 1000)])->save();
        }
    }
}
