<?php

namespace Forest\Databases\Application\Actions;

use Forest\Databases\Domain\Models\KopiaRepository;
use Forest\Databases\Domain\Models\StorageProvider;
use Forest\Databases\Infrastructure\Kopia\KopiaRunner;
use Forest\Identity\Contracts\AuditLog;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Creates or updates an organization's direct-to-S3 Kopia repository. Generates a 256-bit random password on creation,
 * initializes or connects via the Kopia CLI, and applies global compression, GFS retention, and maintenance ownership.
 */
final class SaveKopiaRepository
{
    public function __construct(
        private readonly KopiaRunner $runner,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function __invoke(string $organizationId, array $data, ?string $actorId = null): KopiaRepository
    {
        $repo = KopiaRepository::query()->where('organization_id', $organizationId)->first();
        $creating = $repo === null;

        $providerId = strtolower((string) ($data['storage_provider_id'] ?? $repo?->storage_provider_id ?? ''));
        $provider = StorageProvider::query()->where('organization_id', $organizationId)->find($providerId);

        if ($provider === null) {
            throw ValidationException::withMessages(['storage_provider_id' => 'Choose a storage provider of this organization.']);
        }

        if (! $creating && $repo->storage_provider_id !== $provider->id) {
            throw ValidationException::withMessages(['storage_provider_id' => 'Disconnect the existing Kopia repository before switching storage providers.']);
        }

        $prefix = trim((string) ($data['prefix'] ?? $repo?->prefix ?? 'kopia'), '/');

        if ($prefix === '') {
            $prefix = 'kopia';
        }

        if (! $creating && $prefix !== $repo->prefix) {
            throw ValidationException::withMessages(['prefix' => 'Disconnect the existing Kopia repository before changing its prefix.']);
        }

        $repo ??= new KopiaRepository([
            'organization_id' => $organizationId,
            'repository_password' => bin2hex(random_bytes(32)),
            'created_by' => $actorId,
        ]);

        $repo->fill([
            'storage_provider_id' => $provider->id,
            'prefix' => $prefix,
            'compression' => (string) ($data['compression'] ?? $repo->compression ?? 'zstd'),
            'object_lock_enabled' => $creating ? (bool) ($data['object_lock_enabled'] ?? false) : $repo->object_lock_enabled,
            'object_lock_days' => $creating ? (int) ($data['object_lock_days'] ?? 30) : $repo->object_lock_days,
            'default_for_new' => (bool) ($data['default_for_new'] ?? $repo->default_for_new ?? false),
            'retention_hourly' => array_key_exists('retention_hourly', $data) ? $data['retention_hourly'] : ($repo->retention_hourly ?? 24),
            'retention_daily' => array_key_exists('retention_daily', $data) ? $data['retention_daily'] : ($repo->retention_daily ?? 14),
            'retention_weekly' => array_key_exists('retention_weekly', $data) ? $data['retention_weekly'] : ($repo->retention_weekly ?? 4),
            'retention_monthly' => array_key_exists('retention_monthly', $data) ? $data['retention_monthly'] : ($repo->retention_monthly ?? 6),
            'retention_annual' => array_key_exists('retention_annual', $data) ? $data['retention_annual'] : ($repo->retention_annual ?? 0),
        ]);
        $repo->setRelation('storageProvider', $provider);
        $repo->save();

        try {
            if ($creating || $repo->initialized_at === null) {
                $repoId = $this->runner->initializeOrConnect($repo, $provider);
                $repo->forceFill([
                    'status' => KopiaRepository::STATUS_READY,
                    'status_message' => null,
                    'kopia_repo_id' => $repoId !== '' ? $repoId : $repo->kopia_repo_id,
                    'initialized_at' => $repo->initialized_at ?? now(),
                    'verified_at' => now(),
                ])->save();
            } else {
                $this->runner->applyPolicy($repo, $provider);
                $repo->forceFill([
                    'status' => KopiaRepository::STATUS_READY,
                    'status_message' => null,
                ])->save();
            }
        } catch (Throwable $e) {
            $message = mb_substr($e->getMessage(), 0, 1000);
            $repo->forceFill([
                'status' => KopiaRepository::STATUS_FAILED,
                'status_message' => $message,
            ])->save();

            throw ValidationException::withMessages(['kopia' => "Could not configure Kopia repository: {$message}"]);
        }

        $this->audit->record(
            $creating ? 'databases.kopia_repository_created' : 'databases.kopia_repository_updated',
            'kopia_repository',
            $repo->id,
            [
                'storage_provider' => $provider->name,
                'prefix' => $repo->fullPrefix($provider),
                'compression' => $repo->compression,
                'object_lock_enabled' => $repo->object_lock_enabled,
                'default_for_new' => $repo->default_for_new,
            ],
            $organizationId,
        );

        return $repo->fresh('storageProvider') ?? $repo;
    }
}
