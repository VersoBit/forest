<?php

namespace Forest\Volumes\Application\Listeners;

use Forest\Databases\Events\StorageProviderDeleted;
use Forest\Identity\Events\OrganizationDeleted;
use Forest\Servers\Events\ServerDeleted;
use Forest\Sites\Events\SiteDeleted;
use Forest\Volumes\Application\Actions\ReleaseSite;
use Forest\Volumes\Domain\Models\BackupSchedule;
use Forest\Volumes\Domain\Models\Operation;
use Forest\Volumes\Domain\Models\Volume;
use Forest\Volumes\Domain\Models\VolumeBackup;

/**
 * What goes when what volumes live on goes: a deleted site lets go of its volumes (DeleteSite already released them
 * with the user's choice; this catches every other path), a deleted server takes its volumes' rows (backups stay), a
 * deleted storage provider stops the schedules using it, a deleted organization takes everything.
 */
final class ForgetDeletedResources
{
    public function __construct(private readonly ReleaseSite $release) {}

    public function siteDeleted(SiteDeleted $event): void
    {
        ($this->release)($event->siteId);
    }

    public function serverDeleted(ServerDeleted $event): void
    {
        Volume::query()->where('server_id', $event->serverId)->get()->each->delete();
    }

    public function storageProviderDeleted(StorageProviderDeleted $event): void
    {
        BackupSchedule::query()->where('organization_id', $event->organizationId)->where('storage_provider_id', $event->providerId)
            ->update(['storage_provider_id' => null, 'enabled' => false, 'next_run_at' => null]);
        VolumeBackup::query()->where('organization_id', $event->organizationId)->where('storage_provider_id', $event->providerId)
            ->update(['storage_provider_id' => null]);
    }

    public function organizationDeleted(OrganizationDeleted $event): void
    {
        Operation::query()->where('organization_id', $event->organizationId)->delete();
        Volume::query()->where('organization_id', $event->organizationId)->get()->each->delete();
        VolumeBackup::query()->where('organization_id', $event->organizationId)->delete();
    }
}
