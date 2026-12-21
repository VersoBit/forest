<?php

namespace Forest\Telemetry\Contracts;

use DateTimeInterface;
use Forest\Telemetry\Contracts\Data\Trace;
use Forest\Telemetry\Contracts\Data\TraceSummary;
use Forest\Telemetry\Contracts\Exceptions\TelemetryQueryFailed;
use Forest\Telemetry\Contracts\Exceptions\TelemetryUnavailable;

/**
 * Tempo client: trace by id and TraceQL search.
 */
interface TracesQuery
{
    /**
     * @return Trace|null null when Tempo does not know the trace
     *
     * @throws TelemetryUnavailable
     * @throws TelemetryQueryFailed
     */
    public function trace(string $traceId, ?DateTimeInterface $start = null, ?DateTimeInterface $end = null): ?Trace;

    /**
     * @return list<TraceSummary>
     *
     * @throws TelemetryUnavailable
     * @throws TelemetryQueryFailed
     */
    public function search(string $traceql, DateTimeInterface $start, DateTimeInterface $end, int $limit = 20): array;
}
