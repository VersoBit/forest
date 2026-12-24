<?php

namespace Forest\Databases\Infrastructure;

use Forest\Databases\Contracts\Data\KopiaConnectionPayload;
use Forest\Databases\Contracts\Data\KopiaRepositoryData;
use Forest\Databases\Contracts\Exceptions\KopiaUnavailable;
use Forest\Databases\Contracts\KopiaStorage;
use Forest\Databases\Domain\Models\KopiaRepository;
use Forest\Databases\Infrastructure\Kopia\KopiaBuilds;
use Forest\Databases\Infrastructure\Kopia\KopiaEndpoint;
use Forest\Databases\Infrastructure\Kopia\KopiaRunner;
use RuntimeException;

final class EloquentKopiaStorage implements KopiaStorage
{
    public function __construct(
        private readonly KopiaRunner $runner,
        private readonly KopiaBuilds $builds,
    ) {}

    public function repository(string $organizationId): ?KopiaRepositoryData
    {
        $repo = KopiaRepository::query()->with('storageProvider')->where('organization_id', $organizationId)->first();

        return $repo !== null ? self::data($repo) : null;
    }

    public function connection(string $organizationId, ?string $repositoryId = null, ?string $serverArch = null): KopiaConnectionPayload
    {
        $repo = $this->resolveReady($organizationId, $repositoryId);
        $provider = $repo->storageProvider;

        try {
            $ep = KopiaEndpoint::fromProvider($provider, guard: false);
        } catch (RuntimeException $e) {
            throw new KopiaUnavailable($e->getMessage(), 0, $e);
        }

        return new KopiaConnectionPayload(
            repositoryId: $repo->id,
            storageProviderId: $provider->id,
            compression: $repo->compression,
            payload: array_filter([
                'endpoint' => $ep['endpoint'],
                'region' => $ep['region'],
                'bucket' => $ep['bucket'],
                'prefix' => $repo->fullPrefix($provider),
                'disable_tls' => $ep['disable_tls'],
                'access_key_id' => $provider->access_key_id,
                'secret_access_key' => $provider->secret_access_key,
                'password' => $repo->repository_password,
                'source_host' => $repo->sourceHost(),
                'source_user' => 'forest',
                'binary' => $this->builds->forArch($serverArch),
            ], fn ($v) => $v !== null),
        );
    }

    public function browse(string $organizationId, string $repositoryId, string $rootId, string $path = ''): array
    {
        $repo = $this->resolveReady($organizationId, $repositoryId);

        try {
            return $this->runner->browse($repo, $repo->storageProvider, $rootId, $path);
        } catch (RuntimeException $e) {
            throw new KopiaUnavailable($e->getMessage(), 0, $e);
        }
    }

    public function deleteSnapshot(string $organizationId, string $repositoryId, string $snapshotId): void
    {
        $repo = $this->resolveReady($organizationId, $repositoryId);

        try {
            $this->runner->deleteSnapshot($repo, $repo->storageProvider, $snapshotId);
        } catch (RuntimeException $e) {
            throw new KopiaUnavailable($e->getMessage(), 0, $e);
        }
    }

    private function resolveReady(string $organizationId, ?string $repositoryId): KopiaRepository
    {
        $repo = KopiaRepository::query()->with('storageProvider')
            ->where('organization_id', $organizationId)
            ->when($repositoryId !== null, fn ($q) => $q->whereKey(strtolower($repositoryId)))
            ->first();

        if ($repo === null) {
            throw KopiaUnavailable::notConfigured();
        }

        if (! $repo->isReady() || $repo->storageProvider === null) {
            throw KopiaUnavailable::notReady((string) ($repo->status_message ?? ''));
        }

        return $repo;
    }

    public static function data(KopiaRepository $repo): KopiaRepositoryData
    {
        $provider = $repo->storageProvider;

        return new KopiaRepositoryData(
            id: $repo->id,
            organizationId: $repo->organization_id,
            storageProviderId: $repo->storage_provider_id,
            storageProviderName: $provider?->name ?? 'Deleted storage',
            bucket: $provider?->bucket ?? '',
            prefix: $repo->prefix,
            fullPrefix: $repo->fullPrefix($provider),
            compression: $repo->compression,
            objectLockEnabled: $repo->object_lock_enabled,
            objectLockDays: $repo->object_lock_days,
            defaultForNew: $repo->default_for_new,
            status: $repo->status,
            statusMessage: $repo->status_message,
            initializedAt: $repo->initialized_at?->toIso8601String(),
            verifiedAt: $repo->verified_at?->toIso8601String(),
            lastMaintenanceAt: $repo->last_maintenance_at?->toIso8601String(),
            lastMaintenanceStatus: $repo->last_maintenance_status,
            lastMaintenanceError: $repo->last_maintenance_error,
            retention: $repo->retention(),
        );
    }
}
