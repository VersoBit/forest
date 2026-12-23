<?php

namespace Forest\Databases\Contracts\Data;

/**
 * Safe, non-secret summary of an organization's Kopia repository.
 */
final readonly class KopiaRepositoryData
{
    /**
     * @param  array{hourly: ?int, daily: ?int, weekly: ?int, monthly: ?int, annual: ?int}  $retention
     */
    public function __construct(
        public string $id,
        public string $organizationId,
        public string $storageProviderId,
        public string $storageProviderName,
        public string $bucket,
        public string $prefix,
        public string $fullPrefix,
        public string $compression,
        public bool $objectLockEnabled,
        public int $objectLockDays,
        public bool $defaultForNew,
        public string $status,
        public ?string $statusMessage,
        public ?string $initializedAt,
        public ?string $verifiedAt,
        public ?string $lastMaintenanceAt,
        public ?string $lastMaintenanceStatus,
        public ?string $lastMaintenanceError,
        public array $retention,
    ) {}

    public function isReady(): bool
    {
        return $this->status === 'ready';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'storage_provider_id' => $this->storageProviderId,
            'storage_provider_name' => $this->storageProviderName,
            'bucket' => $this->bucket,
            'prefix' => $this->prefix,
            'full_prefix' => $this->fullPrefix,
            'compression' => $this->compression,
            'object_lock_enabled' => $this->objectLockEnabled,
            'object_lock_days' => $this->objectLockDays,
            'default_for_new' => $this->defaultForNew,
            'status' => $this->status,
            'status_message' => $this->statusMessage,
            'ready' => $this->isReady(),
            'initialized_at' => $this->initializedAt,
            'verified_at' => $this->verifiedAt,
            'last_maintenance_at' => $this->lastMaintenanceAt,
            'last_maintenance_status' => $this->lastMaintenanceStatus,
            'last_maintenance_error' => $this->lastMaintenanceError,
            'retention' => $this->retention,
        ];
    }
}
