<?php

namespace Forest\Processes\Events;

use Forest\Alerting\Contracts\Alertable;
use Forest\Alerting\Contracts\Data\AlertData;
use Forest\Alerting\Contracts\Severity;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A program reported by {@see ProgramCrashLooping} is running again.
 */
final class ProgramRecovered implements Alertable
{
    use Dispatchable;

    public const ALERT_TYPE = 'processes.recovered';

    public function __construct(
        public string $organizationId,
        public string $serverId,
        public string $serverName,
        public string $siteId,
        public string $program,
        public string $label,
        public string $url,
    ) {}

    public function toAlert(): AlertData
    {
        return new AlertData(
            $this->organizationId,
            self::ALERT_TYPE,
            Severity::Info,
            "{$this->label} is running again on {$this->serverName}",
            'The process stopped crashing.',
            $this->url,
            ProgramCrashLooping::dedupKey($this->serverId, $this->program),
            resolves: true,
            context: ['site_id' => $this->siteId, 'server_id' => $this->serverId, 'program' => $this->program],
        );
    }
}
