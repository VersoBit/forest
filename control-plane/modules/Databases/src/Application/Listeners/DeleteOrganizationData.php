<?php

namespace Forest\Databases\Application\Listeners;

use Forest\Databases\Domain\Models\Backup;
use Forest\Databases\Domain\Models\BackupSchedule;
use Forest\Databases\Domain\Models\DatabaseInstance;
use Forest\Databases\Domain\Models\KopiaRepository;
use Forest\Databases\Domain\Models\PitrGap;
use Forest\Databases\Domain\Models\PitrSegment;
use Forest\Databases\Domain\Models\StorageProvider;
use Forest\Identity\Events\OrganizationDeleted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

/**
 * Tenant cleanup. Objects already uploaded to the organization's buckets are left in place.
 */
final class DeleteOrganizationData implements ShouldQueue
{
    public function handle(OrganizationDeleted $event): void
    {
        BackupSchedule::query()->where('organization_id', $event->organizationId)->delete();
        DatabaseInstance::query()->where('organization_id', $event->organizationId)->get()->each->delete();
        Backup::query()->where('organization_id', $event->organizationId)->delete();
        PitrSegment::query()->where('organization_id', $event->organizationId)->delete();
        PitrGap::query()->where('organization_id', $event->organizationId)->delete();
        KopiaRepository::query()->where('organization_id', $event->organizationId)->delete();
        StorageProvider::query()->where('organization_id', $event->organizationId)->delete();
        // Query shapes (their hourly stats and size samples go with the daily prune of what deleted instances left).
        DB::table('databases_query_shapes')->where('organization_id', $event->organizationId)->delete();
    }
}
