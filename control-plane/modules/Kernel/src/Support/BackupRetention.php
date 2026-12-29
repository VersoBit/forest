<?php

namespace Forest\Kernel\Support;

use Carbon\CarbonInterface;

/**
 * Picks which backups a schedule's retention removes: the newest successful backup (index 0) always stays; the rest go
 * when beyond `retention_count` or older than `retention_days`.
 */
final class BackupRetention
{
    /**
     * @template T of object
     *
     * @param  iterable<T>  $backups  newest first
     * @return list<T>
     */
    public static function select(iterable $backups, ?int $retentionCount, ?int $retentionDays, CarbonInterface $now): array
    {
        if ($retentionCount === null && $retentionDays === null) {
            return [];
        }

        $cutoff = $retentionDays !== null ? $now->copy()->subDays($retentionDays) : null;
        $items = is_array($backups) ? array_values($backups) : iterator_to_array($backups, false);
        $selected = [];

        foreach ($items as $index => $backup) {
            if ($index === 0) {
                continue;
            }

            $overCount = $retentionCount !== null && $index >= $retentionCount;
            $tooOld = $cutoff !== null && $backup->created_at->lt($cutoff);

            if ($overCount || $tooOld) {
                $selected[] = $backup;
            }
        }

        return $selected;
    }
}
