<?php

namespace Forest\Databases\Contracts;

/**
 * Normalizes an agent drill result (db.drill / volume.drill) into the status, checks, error, reason and timings a drill
 * record keeps.
 */
final class DrillOutcome
{
    /**
     * @param  list<array{name: string, passed: bool, detail?: string}>  $checks
     */
    public function __construct(
        public readonly DrillStatus $status,
        public readonly ?string $error,
        public readonly array $checks,
        public readonly ?string $reason,
        public readonly ?int $durationMs,
        public readonly ?int $rtoEstimateSeconds,
    ) {}

    /**
     * @param  array<string, mixed>  $result  db.drill / volume.drill result
     */
    public static function fromAgent(bool $succeeded, ?string $error, array $result, bool $hasDrillServer): self
    {
        $status = $succeeded ? DrillStatus::tryFrom((string) ($result['status'] ?? '')) : DrillStatus::Failed;
        $missingOutcome = $status === null || $status === DrillStatus::Pending;

        if ($missingOutcome) {
            [$status, $error] = [DrillStatus::Failed, 'The agent reported no drill outcome.'];
        }

        $checks = array_values(array_map(fn (array $check) => array_filter([
            'name' => mb_substr((string) ($check['name'] ?? ''), 0, 64),
            'passed' => (bool) ($check['passed'] ?? false),
            'detail' => isset($check['detail']) ? mb_substr((string) $check['detail'], 0, 1000) : null,
        ], fn ($value) => $value !== null), array_slice(array_filter((array) ($result['checks'] ?? []), 'is_array'), 0, 20)));

        $reason = $status === DrillStatus::Skipped ? mb_substr((string) ($result['reason'] ?? ''), 0, 900) : null;

        if ($reason !== null && ! $hasDrillServer) {
            $reason .= ' Choose a drill server on the schedule to run drills elsewhere.';
        }

        $download = (int) ($result['download_ms'] ?? 0);
        $restore = (int) ($result['restore_ms'] ?? 0);

        return new self(
            status: $status,
            error: $succeeded && ! $missingOutcome ? ($status === DrillStatus::Failed ? self::firstFailure($checks) : null) : $error,
            checks: $checks,
            reason: $reason,
            durationMs: isset($result['duration_ms']) ? (int) $result['duration_ms'] : null,
            rtoEstimateSeconds: $status === DrillStatus::Passed ? (int) ceil(($download + $restore) / 1000) : null,
        );
    }

    /**
     * @param  list<array{name: string, passed: bool, detail?: string}>  $checks
     */
    public static function firstFailure(array $checks): string
    {
        foreach ($checks as $check) {
            if (! $check['passed']) {
                return mb_substr($check['name'].': '.($check['detail'] ?? 'failed'), 0, 1000);
            }
        }

        return 'A check failed.';
    }
}
