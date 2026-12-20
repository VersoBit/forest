<?php

namespace Forest\Projects\Application\Listeners;

use Forest\Identity\Events\OrganizationDeleted;
use Forest\Projects\Domain\Models\Environment;
use Forest\Projects\Domain\Models\Project;
use Forest\Projects\Domain\Models\Service;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

final class DeleteOrganizationProjects implements ShouldQueue
{
    public function handle(OrganizationDeleted $event): void
    {
        DB::transaction(function () use ($event) {
            Service::query()->where('organization_id', $event->organizationId)->delete();
            Environment::query()->where('organization_id', $event->organizationId)->delete();
            Project::query()->where('organization_id', $event->organizationId)->delete();
        });
    }
}
