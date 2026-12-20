<?php

namespace Forest\Insights\Application\Listeners;

use Forest\Fleet\Events\InsightsReceived;
use Forest\Insights\Application\Actions\IngestInsights;
use Illuminate\Contracts\Queue\ShouldQueue;

final class IngestReceivedInsights implements ShouldQueue
{
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 30];

    public function __construct(private readonly IngestInsights $ingest) {}

    public function handle(InsightsReceived $event): void
    {
        ($this->ingest)($event->organizationId, $event->serverId, $event->agentId, $event->items);
    }
}
