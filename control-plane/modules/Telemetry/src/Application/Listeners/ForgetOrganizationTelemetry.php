<?php

namespace Forest\Telemetry\Application\Listeners;

use Forest\Identity\Events\OrganizationDeleted;
use Forest\Telemetry\Domain\Models\DeploymentAnnotation;
use Forest\Telemetry\Domain\Models\GrafanaState;
use Forest\Telemetry\Domain\Models\HttpSettings;
use Forest\Telemetry\Domain\Models\TelemetrySettings;
use Illuminate\Support\Facades\DB;

final class ForgetOrganizationTelemetry
{
    public function handle(OrganizationDeleted $event): void
    {
        TelemetrySettings::query()->whereKey($event->organizationId)->delete();
        GrafanaState::query()->whereKey($event->organizationId)->delete();
        DeploymentAnnotation::query()->where('organization_id', $event->organizationId)->delete();
        HttpSettings::query()->where('organization_id', strtolower($event->organizationId))->delete();
        DB::table('telemetry_http_bandwidth')->where('organization_id', strtolower($event->organizationId))->delete();
    }
}
