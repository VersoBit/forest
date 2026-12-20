<?php

namespace Forest\Telemetry\Infrastructure;

use Forest\Telemetry\Contracts\RequestIdLinking;
use Forest\Telemetry\Domain\Models\TelemetrySettings;

final class SettingsRequestIdLinking implements RequestIdLinking
{
    public function enabled(string $organizationId): bool
    {
        return (bool) TelemetrySettings::query()->whereKey(strtolower($organizationId))->value('request_id_linking');
    }
}
