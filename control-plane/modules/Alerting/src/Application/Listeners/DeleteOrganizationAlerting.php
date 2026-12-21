<?php

namespace Forest\Alerting\Application\Listeners;

use Forest\Alerting\Domain\Models\Alert;
use Forest\Alerting\Domain\Models\Channel;
use Forest\Alerting\Domain\Models\Condition;
use Forest\Alerting\Domain\Models\DedupState;
use Forest\Alerting\Domain\Models\Notification;
use Forest\Alerting\Domain\Models\Rule;
use Forest\Alerting\Domain\Models\RulePack;
use Forest\Identity\Events\OrganizationDeleted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

final class DeleteOrganizationAlerting implements ShouldQueue
{
    public function handle(OrganizationDeleted $event): void
    {
        DB::transaction(function () use ($event) {
            Notification::query()->where('organization_id', $event->organizationId)->delete();
            Alert::query()->where('organization_id', $event->organizationId)->delete();
            DedupState::query()->where('organization_id', $event->organizationId)->delete();
            Condition::query()->where('organization_id', $event->organizationId)->delete();
            RulePack::query()->where('organization_id', $event->organizationId)->delete();
            Rule::query()->where('organization_id', $event->organizationId)->delete();
            Channel::query()->where('organization_id', $event->organizationId)->delete();
        });
    }
}
