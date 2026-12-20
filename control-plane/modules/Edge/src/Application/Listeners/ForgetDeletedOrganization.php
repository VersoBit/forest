<?php

namespace Forest\Edge\Application\Listeners;

use Forest\Edge\Domain\Models\DnsCredential;
use Forest\Identity\Events\OrganizationDeleted;
use Illuminate\Contracts\Queue\ShouldQueue;

final class ForgetDeletedOrganization implements ShouldQueue
{
    public function handle(OrganizationDeleted $event): void
    {
        DnsCredential::query()->where('organization_id', $event->organizationId)->delete();
    }
}
