<?php

namespace Forest\Fleet\Application\Actions;

use Forest\Fleet\Application\CommandRedelivery;
use Forest\Fleet\Contracts\AgentStatus;
use Forest\Fleet\Contracts\CommandStatus;
use Forest\Fleet\Domain\Models\Agent;
use Forest\Fleet\Domain\Models\AgentMetric;
use Forest\Fleet\Events\AgentCameOnline;
use Forest\Fleet\Events\AgentDatabasesReported;
use Forest\Fleet\Events\AgentFactsReported;
use Forest\Fleet\Events\AgentSecretsMissing;
use Forest\Fleet\Events\AgentServiceEventsReported;
use Forest\Fleet\Events\AgentVersionChanged;
use Illuminate\Support\Carbon;

final class RecordHeartbeat
{
    public function __construct(private readonly CommandRedelivery $redelivery) {}

    /**
     * @param  array<string, mixed>  $heartbeat  validated heartbeat.schema.json document
     * @param  ?string  $session  the reporting agent process (X-Forest-Agent-Session)
     */
    public function __invoke(Agent $agent, array $heartbeat, ?string $ip = null, ?string $session = null): void
    {
        // A new process first: commands delivered to the previous one are redelivered or failed before the
        // running list below is applied.
        $this->redelivery->observeSession($agent, $session);

        $wasOffline = $agent->status === AgentStatus::Offline;
        $previousHeartbeat = $agent->last_heartbeat_at;
        $at = Carbon::parse((string) $heartbeat['at']);
        $load = array_map('floatval', (array) $heartbeat['load']);
        $running = array_values(array_map('strval', (array) ($heartbeat['running_commands'] ?? [])));
        $disks = self::disks($heartbeat['disks'] ?? null);

        $attributes = [
            'status' => AgentStatus::Online,
            'last_heartbeat_at' => now(),
            'last_ip' => $ip,
            'metrics' => [
                'at' => $at->toIso8601String(),
                'uptime_s' => (int) $heartbeat['uptime_s'],
                'load' => $load,
                'cpu_percent' => isset($heartbeat['cpu_percent']) ? (float) $heartbeat['cpu_percent'] : null,
                'memory_used_bytes' => (int) $heartbeat['memory_used_bytes'],
                'disk_used_bytes' => (int) $heartbeat['disk_used_bytes'],
                'disks' => $disks,
                'running_commands' => $running,
            ],
        ];

        $facts = isset($heartbeat['facts']) && is_array($heartbeat['facts']) ? $heartbeat['facts'] : null;
        $previousVersion = $agent->agent_version;

        if ($facts !== null) {
            $attributes += [
                'facts' => $facts,
                'hostname' => $facts['hostname'] ?? $agent->hostname,
                'arch' => $facts['arch'] ?? $agent->arch,
                'agent_version' => $facts['agent_version'] ?? $agent->agent_version,
            ];
        }

        $agent->forceFill($attributes)->save();

        AgentMetric::query()->create([
            'agent_id' => $agent->id,
            'server_id' => $agent->server_id,
            'at' => $at,
            'uptime_s' => (int) $heartbeat['uptime_s'],
            'load1' => $load[0] ?? 0,
            'load5' => $load[1] ?? 0,
            'load15' => $load[2] ?? 0,
            'cpu_percent' => isset($heartbeat['cpu_percent']) ? (float) $heartbeat['cpu_percent'] : null,
            'memory_used_bytes' => (int) $heartbeat['memory_used_bytes'],
            'disk_used_bytes' => (int) $heartbeat['disk_used_bytes'],
            'disks' => $disks === [] ? null : $disks,
        ]);

        // Commands the agent reports as running were evidently delivered (to this process).
        if ($running !== []) {
            $agent->commands()->whereIn('id', $running)->where('status', CommandStatus::Delivered)
                ->where(fn ($q) => $session === null ? $q->whereNull('delivered_session') : $q->where('delivered_session', $session))
                ->update(['status' => CommandStatus::Running, 'started_at' => now()]);
        }

        if ($wasOffline) {
            AgentCameOnline::dispatch($agent->id, $agent->organization_id, $agent->server_id, $previousHeartbeat?->toDateTimeImmutable());
        }

        $missing = array_values(array_unique(array_map('strval', (array) ($heartbeat['missing_secrets'] ?? []))));

        if ($missing !== [] && $agent->server_id !== null) {
            AgentSecretsMissing::dispatch($agent->id, $agent->organization_id, $agent->server_id, $missing);
        }

        // Database containers (state, health, lost password files): only when the agent sent the key.
        if (array_key_exists('databases', $heartbeat) && $agent->server_id !== null) {
            $instances = array_values(array_map(fn (array $instance) => [
                'id' => strtolower((string) $instance['id']),
                'state' => (string) $instance['state'],
                'health' => (string) ($instance['health'] ?? 'none'),
                'secrets_missing' => (bool) ($instance['secrets_missing'] ?? false),
                'pitr' => is_array($instance['pitr'] ?? null) ? $instance['pitr'] : null,
            ], array_filter((array) $heartbeat['databases'], 'is_array')));

            AgentDatabasesReported::dispatch($agent->id, $agent->organization_id, $agent->server_id, $instances);
        }

        // OOM kills and restarts (each delivered once): Limits maps them to services and raises alerts.
        if (is_array($heartbeat['service_events'] ?? null) && $heartbeat['service_events'] !== [] && $agent->server_id !== null) {
            $events = array_values(array_map(fn (array $event) => [
                'kind' => (string) $event['kind'],
                'source' => (string) $event['source'],
                'name' => (string) $event['name'],
                'site' => isset($event['site']) ? (string) $event['site'] : null,
                'project' => isset($event['project']) ? (string) $event['project'] : null,
                'service' => isset($event['service']) ? (string) $event['service'] : null,
                'instance' => isset($event['instance']) ? strtolower((string) $event['instance']) : null,
                'count' => max(1, (int) $event['count']),
                'at' => (string) $event['at'],
            ], array_filter($heartbeat['service_events'], 'is_array')));

            AgentServiceEventsReported::dispatch($agent->id, $agent->organization_id, $agent->server_id, $events);
        }

        if ($facts !== null) {
            AgentFactsReported::dispatch($agent->id, $agent->organization_id, $agent->server_id, $facts);

            if (is_string($facts['agent_version'] ?? null) && $facts['agent_version'] !== $previousVersion) {
                AgentVersionChanged::dispatch($agent->id, $agent->organization_id, $agent->server_id, $previousVersion, $facts['agent_version'], $agent->features());
            }
        }
    }

    /**
     * The heartbeat's data filesystems, compact: mount => [used, available, total] bytes.
     *
     * @return array<string, array{0: int, 1: int, 2: int}>
     */
    private static function disks(mixed $disks): array
    {
        $out = [];

        foreach (is_array($disks) ? $disks : [] as $disk) {
            if (is_array($disk) && is_string($disk['mount'] ?? null) && count($out) < 20) {
                $out[$disk['mount']] = [max(0, (int) ($disk['used_bytes'] ?? 0)), max(0, (int) ($disk['available_bytes'] ?? 0)), max(0, (int) ($disk['total_bytes'] ?? 0))];
            }
        }

        return $out;
    }
}
