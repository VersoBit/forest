<?php

namespace Forest\Kernel\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Claims due schedules with a compare-and-set on their scheduled timestamp, so overlapping workers never run one twice.
 * Pages by id (chunkById) so updating the timestamp cannot skip rows.
 */
final class DueScheduleClaimer
{
    /**
     * @param  Builder<Model>  $query
     * @param  callable(Model): array<string, mixed>  $updates
     * @param  callable(Model): void  $claimed
     * @param  callable(Model, Throwable): void  $failed
     */
    public static function claim(Builder $query, string $timestamp, callable $updates, callable $claimed, callable $failed): void
    {
        $query->chunkById(200, function ($rows) use ($timestamp, $updates, $claimed, $failed) {
            foreach ($rows as $row) {
                $updated = $row->newQuery()
                    ->whereKey($row->getKey())
                    ->where($timestamp, $row->getAttribute($timestamp))
                    ->update($updates($row));

                if ($updated !== 1) {
                    continue;
                }

                try {
                    $claimed($row);
                } catch (Throwable $e) {
                    $failed($row, $e);
                }
            }
        });
    }
}
