<?php

namespace Forest\Network\Application\Queries;

use Forest\Telemetry\Contracts\PromQl;

/**
 * PromQL behind the TCP & DNS sections of the Network tabs (docs/plans/network/ebpf.md, "Queries and endpoints"). Every
 * query is scoped by the servers (forest_server_id, uppercase as the relay stamps it) and, for a site or a database
 * instance, by its workload labels.
 */
final class EbpfQueries
{
    private const MIN_WINDOW = 300;

    /**
     * @param  array<string, string>  $workload  label => value (forest_site_id, forest_db_instance_id, forest_compose_service); [] = the whole server
     * @param  list<string>  $serverIds
     * @return array<string, string> chart key => PromQL
     */
    public static function charts(array $workload, array $serverIds, int $step, bool $server = false): array
    {
        $sel = self::selector($workload, $serverIds);
        $w = max(self::MIN_WINDOW, $step).'s';
        $quantile = fn (string $q, string $metric) => "histogram_quantile({$q}, sum by (le) (rate({$metric}_bucket{{$sel}}[{$w}])))";

        return [
            'dns_queries' => "sum(rate(forest_net_dns_queries_total{{$sel}}[{$w}]))",
            'dns_failures' => "sum by (forest_net_dns_error) (rate(forest_net_dns_failures_total{{$sel}}[{$w}]))",
            'dns_p50' => $quantile('0.5', 'forest_net_dns_duration_seconds'),
            'dns_p95' => $quantile('0.95', 'forest_net_dns_duration_seconds'),
            'retransmits' => "topk(5, sum by (forest_net_peer) (rate(forest_net_tcp_retransmits_total{{$sel}}[{$w}])))",
            'resets' => "sum by (forest_net_reset_direction) (rate(forest_net_tcp_resets_total{{$sel}}[{$w}]))",
            'rtt_p50' => $quantile('0.5', 'forest_net_tcp_rtt_seconds'),
            'rtt_p95' => $quantile('0.95', 'forest_net_tcp_rtt_seconds'),
            'connect_p95' => $quantile('0.95', 'forest_net_tcp_connect_duration_seconds'),
            'connect_failed' => "sum(rate(forest_net_tcp_connects_total{{$sel},forest_net_outcome=\"failed\"}[{$w}]))",
            'runq_p50' => $quantile('0.5', 'forest_workload_runqueue_delay_seconds'),
            'runq_p95' => $quantile('0.95', 'forest_workload_runqueue_delay_seconds'),
            'runq_p99' => $quantile('0.99', 'forest_workload_runqueue_delay_seconds'),
            ...($server ? ['overhead' => "sum by (forest_ebpf_component) (rate(forest_ebpf_cpu_time_seconds_total{{$sel}}[{$w}]))"] : []),
        ];
    }

    /**
     * The most queried names over the range (an instant query at the range's end); without $hostNames, the server
     * workload's (processes outside every site) are left out.
     *
     * @param  array<string, string>  $workload
     * @param  list<string>  $serverIds
     * @return array{names: string}
     */
    public static function topNames(array $workload, array $serverIds, int $rangeSeconds, bool $hostNames = true): array
    {
        $sel = self::selector($workload, $serverIds).($hostNames ? '' : ',forest_workload_kind!="host"');

        return [
            'names' => "topk(10, sum by (forest_net_dns_name) (increase(forest_net_dns_name_queries_total{{$sel},forest_net_dns_name!=\"other\"}[{$rangeSeconds}s])))",
        ];
    }

    /**
     * Alerts (docs/plans/network/ebpf.md, "Alerts"): per server and workload over the last 5 minutes, every server.
     *
     * @return array{dns_failures: string, dns_queries: string, retransmits: string}
     */
    public static function alerts(): array
    {
        $by = 'forest_server_id, service_name, forest_workload_name';

        return [
            // NXDOMAIN (search domains, probes) and unanswered queries (also answers the probe could not match) are
            // not failures of the resolver here; they are charted apart.
            'dns_failures' => "sum by ({$by}) (increase(forest_net_dns_failures_total{forest_net_dns_error!~\"nxdomain|timeout\"}[5m]))",
            'dns_queries' => "sum by ({$by}) (increase(forest_net_dns_queries_total[5m]))",
            'retransmits' => "sum by ({$by}) (increase(forest_net_tcp_retransmits_total[5m]))",
        ];
    }

    /**
     * @param  array<string, string>  $workload
     * @param  list<string>  $serverIds
     */
    private static function selector(array $workload, array $serverIds): string
    {
        $matchers = array_map(fn (string $label, string $value) => PromQl::label($label, $value), array_keys($workload), $workload);

        if ($serverIds !== []) {
            $pattern = implode('|', array_map(fn (string $id) => preg_quote(strtoupper($id), '/'), $serverIds));
            $matchers[] = 'forest_server_id=~'.PromQl::quote($pattern);
        }

        return implode(',', $matchers);
    }
}
