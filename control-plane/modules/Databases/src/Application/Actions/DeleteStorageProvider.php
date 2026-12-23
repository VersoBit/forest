<?php

namespace Forest\Databases\Application\Actions;

use Forest\Databases\Domain\Models\Backup;
use Forest\Databases\Domain\Models\BackupSchedule;
use Forest\Databases\Domain\Models\KopiaRepository;
use Forest\Databases\Domain\Models\StorageProvider;
use Forest\Databases\Events\StorageProviderDeleted;
use Forest\Identity\Contracts\AuditLog;
use Illuminate\Validation\ValidationException;

/**
 * Removes a provider (objects in the bucket are left untouched). Backups stored there become
 * unrestorable from Forest. Other modules' schedules that used it stop (StorageProviderDeleted).
 */
final class DeleteStorageProvider
{
    public function __construct(private readonly AuditLog $audit) {}

    public function __invoke(StorageProvider $provider): void
    {
        $schedules = BackupSchedule::query()->where('storage_provider_id', $provider->id)->pluck('name');

        if ($schedules->isNotEmpty()) {
            throw ValidationException::withMessages(['provider' => 'Used by backup schedules: '.$schedules->implode(', ').'.']);
        }

        if (KopiaRepository::query()->where('storage_provider_id', $provider->id)->exists()) {
            throw ValidationException::withMessages(['provider' => 'Used by the organization\'s Kopia repository. Disconnect Kopia first.']);
        }

        Backup::query()->where('storage_provider_id', $provider->id)->update(['storage_provider_id' => null]);
        $provider->delete();

        $this->audit->record('databases.storage_provider_deleted', 'storage_provider', $provider->id, ['name' => $provider->name], $provider->organization_id);
        StorageProviderDeleted::dispatch($provider->id, $provider->organization_id, $provider->name);
    }
}
