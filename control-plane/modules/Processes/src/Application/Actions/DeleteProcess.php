<?php

namespace Forest\Processes\Application\Actions;

use Forest\Identity\Contracts\AuditLog;
use Forest\Processes\Application\ServerConverger;
use Forest\Processes\Domain\Models\Daemon;
use Forest\Processes\Domain\Models\Schedule;
use Forest\Processes\Domain\Models\Worker;
use Forest\Sites\Contracts\Data\SiteData;

/**
 * Remove a worker, daemon or scheduled job; the next apply stops it on every server.
 */
final class DeleteProcess
{
    public function __construct(
        private readonly ServerConverger $converger,
        private readonly AuditLog $audit,
    ) {}

    public function __invoke(SiteData $site, Worker|Daemon|Schedule $process): void
    {
        $kind = match (true) {
            $process instanceof Worker => 'worker',
            $process instanceof Daemon => 'daemon',
            default => 'schedule',
        };

        $process->delete();

        $this->audit->record("processes.{$kind}_deleted", 'site', $site->id, ["{$kind}_id" => $process->id], $site->organizationId);
        $this->converger->schedule(...$site->serverIds());
    }
}
