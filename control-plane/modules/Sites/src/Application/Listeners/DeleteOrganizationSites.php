<?php

namespace Forest\Sites\Application\Listeners;

use Forest\Identity\Events\OrganizationDeleted;
use Forest\Sites\Application\Actions\DeleteSite;
use Forest\Sites\Domain\Models\Site;
use Illuminate\Contracts\Queue\ShouldQueue;

final class DeleteOrganizationSites implements ShouldQueue
{
    public function __construct(private readonly DeleteSite $delete) {}

    public function handle(OrganizationDeleted $event): void
    {
        Site::query()->where('organization_id', $event->organizationId)->get()
            ->each(fn (Site $site) => ($this->delete)($site, cleanupRemote: false));
    }
}
