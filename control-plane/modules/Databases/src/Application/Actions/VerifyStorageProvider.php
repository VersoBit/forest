<?php

namespace Forest\Databases\Application\Actions;

use Forest\Databases\Domain\Models\StorageProvider;
use Forest\Databases\Infrastructure\ObjectStorage\ObjectStores;
use Forest\Databases\Infrastructure\ObjectStorage\StorageRequestFailed;
use Forest\Identity\Contracts\AuditLog;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Writes and deletes a probe object with the provider's credentials (the same permissions backups and
 * pruning need).
 */
final class VerifyStorageProvider
{
    public function __construct(
        private readonly ObjectStores $stores,
        private readonly AuditLog $audit,
    ) {}

    public function __invoke(StorageProvider $provider): void
    {
        $store = $this->stores->for($provider);
        $key = $store->key('.forest-verify-'.Str::lower((string) Str::ulid()));

        try {
            $store->put($key, 'forest storage verification '.now()->toIso8601String()."\n", 'text/plain');
            $store->delete($key);
        } catch (StorageRequestFailed $e) {
            $provider->forceFill(['verified_at' => null])->save();

            throw ValidationException::withMessages(['provider' => $e->getMessage()]);
        }

        $provider->forceFill(['verified_at' => now()])->save();
        $this->audit->record('databases.storage_provider_verified', 'storage_provider', $provider->id, ['name' => $provider->name], $provider->organization_id);
    }
}
