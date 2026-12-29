<?php

use Carbon\CarbonImmutable;
use Forest\Kernel\Support\BackupRetention;

/**
 * @return list<object{created_at: CarbonImmutable}>
 */
function retention_backups(string ...$at): array
{
    return array_map(function (string $time): object {
        $backup = new stdClass;
        $backup->created_at = CarbonImmutable::parse($time);

        return $backup;
    }, $at);
}

it('keeps every backup when no retention is configured', function () {
    expect(BackupRetention::select(retention_backups('2026-10-05', '2026-09-01'), null, null, CarbonImmutable::parse('2026-10-06')))->toBe([]);
});

it('always keeps the newest and prunes beyond the count', function () {
    $backups = retention_backups('2026-10-05', '2026-09-01', '2026-08-01');
    $now = CarbonImmutable::parse('2026-10-06');

    expect(BackupRetention::select($backups, 1, null, $now))->toBe([$backups[1], $backups[2]])
        ->and(BackupRetention::select($backups, 2, null, $now))->toBe([$backups[2]]);
});

it('prunes by age while still keeping the newest', function () {
    $backups = retention_backups('2026-10-05', '2026-09-01', '2026-08-01');
    $now = CarbonImmutable::parse('2026-10-06');

    // cutoff 2026-09-01: the 09-01 backup is not older than the cutoff yet.
    expect(BackupRetention::select($backups, null, 35, $now))->toBe([$backups[2]]);

    $old = retention_backups('2025-01-02', '2025-01-01');
    expect(BackupRetention::select($old, null, 30, $now))->toBe([$old[1]]);
});

it('matches either count or age when both are set', function () {
    $backups = retention_backups('2026-10-05', '2026-09-20', '2026-08-01');
    $now = CarbonImmutable::parse('2026-10-06');

    expect(BackupRetention::select($backups, 3, 30, $now))->toBe([$backups[2]]);
});
