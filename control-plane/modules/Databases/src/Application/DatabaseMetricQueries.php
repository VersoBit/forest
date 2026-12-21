<?php

namespace Forest\Databases\Application;

use Forest\Databases\Domain\Enums\Engine;
use Forest\Telemetry\Contracts\PromQl;

/**
 * Queries behind a database instance's Metrics tab (docs/plans/OBSERVABILITY.md phase 3): the engine's own `forest_db_*`
 * series from `forest-db observe`, and phase 1's container series (`forest_workload_*`) against the server's capacity
 * and the instance's limits. Instances are matched by `forest_db_instance_id`, the instance id in lowercase (server ids
 * are uppercase in VictoriaMetrics).
 */
final class DatabaseMetricQueries
{
    /** Shortest rate window of counters, in seconds (as a site's charts). */
    private const MIN_WINDOW = 300;

    /**
     * @param  int  $step  range step in seconds (deadlocks are counted per step)
     * @return array<string, string> chart key => PromQL
     */
    public static function for(string $instanceId, string $serverId, Engine $engine, int $step = 30): array
    {
        $step = max(1, $step);
        $w = max(self::MIN_WINDOW, $step).'s';
        $inst = PromQl::label('forest_db_instance_id', strtolower($instanceId));
        $server = PromQl::label('forest_server_id', strtoupper($serverId));
        $rate = fn (string $metric, string $by = '') => 'sum'.($by !== '' ? " by ({$by})" : '')."(rate({$metric}{{$inst}}[{$w}]))";

        $dbCores = "sum(rate(forest_workload_cpu_time_seconds_total{{$inst}}[{$w}]))";
        $dbUsed = "sum(forest_workload_memory_usage_bytes{{$inst},forest_memory_type=\"used\"})";
        $hostCores = "sum(rate(system_cpu_time_seconds_total{{$server},cpu_mode!~\"idle|iowait|steal\"}[{$w}]))";
        $hostUsed = "sum(system_memory_usage_bytes{{$server},system_memory_state=\"used\"})";

        $queries = [
            'up' => "max(forest_db_up{{$inst}})",
            'connections' => "sum by (forest_db_connection_state) (forest_db_connections{{$inst}})",
            'connections_max' => "max(forest_db_connections_max{{$inst}})",
            // Slow queries a minute.
            'slow_queries' => $rate('forest_db_slow_queries_total').' * 60',
            'cache_hit' => "sum(rate(forest_db_cache_requests_total{{$inst},forest_db_cache_result=\"hit\"}[{$w}])) / sum(rate(forest_db_cache_requests_total{{$inst}}[{$w}])) * 100",

            // The container (phase 1) against the server and the instance's limits.
            'cpu' => $dbCores,
            'cpu_rest' => "clamp_min({$hostCores} - ({$dbCores} or vector(0)), 0)",
            'cpu_limit' => "max(forest_workload_cpu_limit{{$inst}})",
            'server_cores' => "sum(system_cpu_logical_count{{$server}})",
            'memory' => "sum by (forest_memory_type) (forest_workload_memory_usage_bytes{{$inst}})",
            'memory_rest' => "clamp_min({$hostUsed} - ({$dbUsed} or vector(0)), 0)",
            'memory_limit' => "max(forest_workload_memory_limit_bytes{{$inst}})",
            'server_memory' => "sum(system_memory_limit_bytes{{$server}})",
            'oom_kills' => "sum(increase(forest_workload_memory_oom_kills_total{{$inst}}[{$step}s]))",
            'disk_io' => "sum by (disk_io_direction) (rate(forest_workload_disk_io_bytes_total{{$inst}}[{$w}]))",
        ];

        if ($engine->isKeyValue()) {
            return $queries + [
                'ops' => $rate('forest_db_queries_total'),
                'used_memory' => "max(forest_db_memory_usage_bytes{{$inst}})",
                'maxmemory' => "max by (forest_db_maxmemory_policy) (forest_db_memory_limit_bytes{{$inst}})",
                'evicted' => $rate('forest_db_keys_evicted_total'),
                'expired' => $rate('forest_db_keys_expired_total'),
                'keys' => "sum by (forest_db_name) (forest_db_keys{{$inst}})",
                'rejected' => $rate('forest_db_connections_aborted_total'),
                'network' => $rate('forest_db_network_io_bytes_total', 'network_io_direction'),
            ];
        }

        $sql = [
            'transactions' => $rate('forest_db_transactions_total', 'forest_db_transaction_outcome'),
            'rows' => $rate('forest_db_rows_total', 'forest_db_row_operation'),
            // Deadlocks per step, over windows that do not overlap (the panel adds the points up).
            'deadlocks' => "sum(increase(forest_db_deadlocks_total{{$inst}}[{$step}s]))",
            'replication_lag' => "max(forest_db_replication_lag_seconds{{$inst}})",
            'sizes' => "sum by (forest_db_name) (forest_db_size_bytes{{$inst}})",
            'table_sizes' => "topk(10, sum by (forest_db_name, forest_db_table) (forest_db_table_size_bytes{{$inst}}))",
        ];

        if ($engine === Engine::PostgreSql) {
            return $queries + $sql + [
                'locks_waiting' => "max(forest_db_locks_waiting{{$inst}})",
                'temp_io' => $rate('forest_db_temp_io_bytes_total'),
            ];
        }

        return $queries + $sql + [
            'queries' => $rate('forest_db_queries_total'),
            'operations' => $rate('forest_db_operations_total', 'forest_db_operation'),
            'lock_waits' => $rate('forest_db_lock_waits_total'),
            'lock_wait_time' => $rate('forest_db_lock_wait_time_seconds_total'),
            'aborted' => $rate('forest_db_connections_aborted_total'),
            'network' => $rate('forest_db_network_io_bytes_total', 'network_io_direction'),
        ];
    }
}
