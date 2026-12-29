<?php

namespace Forest\Recovery\Application;

use Forest\Databases\Contracts\DatabaseRecovery;
use Forest\Deployments\Contracts\DeploymentDirectory;
use Forest\Deployments\Contracts\DeploymentTrigger;
use Forest\Edge\Contracts\DomainRecords;
use Forest\Fleet\Contracts\Enrollment;
use Forest\Identity\Contracts\AuditLog;
use Forest\Recovery\Domain\Models\ServerRecovery;
use Forest\Recovery\Domain\Models\StepRun;
use Forest\Servers\Contracts\Data\ServerData;
use Forest\Servers\Contracts\ServerDirectory;
use Forest\Servers\Contracts\ServerStatus;
use Forest\Sites\Contracts\SiteDirectory;
use Forest\Sites\Contracts\SiteRelocation;
use Forest\Sites\Contracts\TargetStatus;
use Forest\Volumes\Contracts\VolumeRecovery;
use Illuminate\Validation\ValidationException;

/**
 * Runs "This server is gone" (see {@see ServerRecovery} for the steps). advance() is idempotent: it starts what is
 * pending in the current step, polls what runs, and moves on once every item of a step is done; it runs right after a
 * start or retry and every minute from the scheduler (AdvanceServerRecoveries). A failed item stops the recovery
 * there until someone retries the step; nothing before it is redone.
 */
final class ServerRecoveryRunner extends StepRunner
{
    public function __construct(
        private readonly ServerDirectory $servers,
        private readonly SiteDirectory $sites,
        private readonly SiteRelocation $relocation,
        private readonly DatabaseRecovery $databases,
        private readonly VolumeRecovery $volumes,
        private readonly DomainRecords $domains,
        private readonly Enrollment $enrollment,
        DeploymentTrigger $deploys,
        DeploymentDirectory $deployments,
        AuditLog $audit,
    ) {
        parent::__construct($deploys, $deployments, $audit);
    }

    /**
     * @param  array<string, mixed>  $plan  ServerRecoveryPlanner::plan() for this target
     *
     * @throws ValidationException
     */
    public function start(ServerData $lost, ServerData $target, array $plan, ?string $actorId = null): ServerRecovery
    {
        if (ServerRecovery::query()->where('lost_server_id', $lost->id)->where('status', 'running')->exists()) {
            throw ValidationException::withMessages(['server' => "A recovery of {$lost->name} is already running."]);
        }

        if (($plan['blocking'] ?? []) !== []) {
            throw ValidationException::withMessages(['server' => implode(' ', $plan['blocking'])]);
        }

        $recovery = ServerRecovery::query()->create([
            'organization_id' => $lost->organizationId,
            'lost_server_id' => $lost->id,
            'lost_server_name' => $lost->name,
            'target_server_id' => $target->id,
            'target_server_name' => $target->name,
            'status' => 'running',
            'current_step' => 'replacement',
            'steps' => self::steps($plan, $target),
            'plan' => $plan,
            'requested_by' => $actorId,
        ]);

        // The lost server must never act again: if it comes back, its agent can't reconnect (no commands, no reports),
        // so nothing it still runs (the old containers) interferes with what moved. Re-enroll it to use it again.
        $this->enrollment->revokeServer($lost->id, "Recovered onto {$target->name}: this server was declared gone.");
        $this->audit->record('recovery.server_recovery_started', 'server', $lost->id, ['recovery_id' => $recovery->id, 'target' => $target->id], $lost->organizationId);
        $this->advance($recovery);

        return $recovery->refresh();
    }

    protected function flowKey(): string
    {
        return 'server-recovery';
    }

    /** @return array{0: string, 1: string} */
    protected function auditSubject(StepRun $run): array
    {
        assert($run instanceof ServerRecovery);

        return ['server', $run->lost_server_id];
    }

    /** @return array<string, string> */
    protected function auditContext(StepRun $run): array
    {
        return ['recovery_id' => $run->id];
    }

    protected function failureLogMessage(): string
    {
        return 'Server recovery step failed.';
    }

    protected function agentUnavailableMessage(StepRun $run): string
    {
        assert($run instanceof ServerRecovery);

        return "{$run->target_server_name}'s agent is not connected.";
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    protected function runItem(StepRun $run, string $stepKey, array $item): array
    {
        assert($run instanceof ServerRecovery);

        return match ($stepKey) {
            'replacement' => $this->replacement($item),
            'sites' => $this->site($run, $item),
            'databases' => $this->database($run, $item),
            'volumes' => $this->volume($run, $item),
            'deploy' => $this->deploy($run, $item),
            'domains' => $this->domain($run, $item),
        };
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function replacement(array $item): array
    {
        $server = $this->servers->find((string) $item['id']);

        return match (true) {
            $server === null => [...$item, 'state' => 'failed', 'message' => 'The replacement server was deleted.'],
            $server->isActive() => [...$item, 'state' => 'succeeded', 'message' => null],
            in_array($server->status, [ServerStatus::Error, ServerStatus::NeedsAttention], true) => [...$item, 'state' => 'failed', 'message' => "{$server->name} is {$server->status->label()}: reprovision it, then retry."],
            default => [...$item, 'state' => 'running', 'message' => "Waiting for {$server->name} ({$server->status->label()})."],
        };
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function site(ServerRecovery $recovery, array $item): array
    {
        if ($item['state'] === 'pending') {
            $this->relocation->replaceServer((string) $item['id'], $recovery->lost_server_id, $recovery->target_server_id);
        }

        $site = $this->sites->find((string) $item['id']);
        $target = $site?->target($recovery->target_server_id);

        return match (true) {
            $site === null => [...$item, 'state' => 'skipped', 'message' => 'The site was deleted.'],
            $target === null => [...$item, 'state' => 'failed', 'message' => "{$site->name} does not target {$recovery->target_server_name}."],
            $target->status === TargetStatus::Ready => [...$item, 'state' => 'succeeded', 'message' => null],
            $target->status === TargetStatus::Failed => [...$item, 'state' => 'failed', 'message' => $target->statusMessage ?: 'Preparing the server for it failed.'],
            default => [...$item, 'state' => 'running', 'message' => 'Preparing the server for it.'],
        };
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function database(ServerRecovery $recovery, array $item): array
    {
        $id = (string) $item['id'];
        $phase = (string) ($item['phase'] ?? 'create');

        $pitr = ($item['method'] ?? 'backup') === 'pitr';

        if ($phase === 'create') {
            if ($item['state'] === 'pending') {
                $this->databases->relocate($id, $recovery->target_server_id, $recovery->requested_by, suspendPitr: $pitr);
                $item = [...$item, 'state' => 'running', 'retry' => false];
            }

            $progress = $this->databases->progress($id);

            if ($progress['state'] !== 'ready') {
                return [...$item, 'state' => $progress['state'] === 'failed' ? 'failed' : 'running', 'message' => $progress['message']];
            }

            $item = [...$item, 'phase' => 'restore', 'state' => 'pending', 'retry' => false];
        }

        if ($pitr) {
            return $this->pitr($recovery, $item);
        }

        if ($item['state'] === 'pending') {
            $result = $this->databases->restoreLatest($id, $recovery->requested_by);
            $item = [...$item, 'state' => 'running', 'restores' => $result['restores'], 'skipped' => $result['skipped']];
        }

        $skipped = (array) ($item['skipped'] ?? []);

        if (($item['restores'] ?? []) === []) {
            return [...$item, 'state' => $skipped !== [] ? 'manual' : 'succeeded', 'message' => $skipped !== [] ? implode(' ', $skipped) : 'Nothing to restore.'];
        }

        $progress = $this->databases->progress($id, (array) $item['restores']);

        return match ($progress['state']) {
            'succeeded' => [...$item, 'state' => $skipped !== [] ? 'manual' : 'succeeded', 'message' => $skipped !== [] ? implode(' ', $skipped) : null],
            'failed' => [...$item, 'state' => 'failed', 'message' => $progress['message']],
            default => [...$item, 'state' => 'running', 'message' => 'Restoring from the latest backup.'],
        };
    }

    /**
     * A PITR database: restored to the latest point of its shipped log, the copy swapped in, PITR on again. Without a
     * recovery point after all (the log was pruned meanwhile) it falls back to the latest backup.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function pitr(ServerRecovery $recovery, array $item): array
    {
        $id = (string) $item['id'];
        $restore = $item['restore'] ?? null;

        if ($item['state'] === 'pending' && is_string($restore) && ($item['retry'] ?? false)) {
            // A retry: a failed swap is tried again; a failed restore starts over.
            $progress = $this->databases->pitrProgress($restore, $recovery->requested_by, retry: true);
            $restore = $progress['state'] === 'failed' ? null : $restore;
            $item = [...$item, 'restore' => $restore, 'state' => $restore !== null ? 'running' : 'pending', 'retry' => false];
        }

        if ($item['state'] === 'pending') {
            try {
                $item = [...$item, 'state' => 'running', 'restore' => $this->databases->restoreToLatest($id, $recovery->requested_by)];
            } catch (ValidationException $e) {
                $why = (string) collect($e->errors())->flatten()->first();

                return $this->database($recovery, [...$item, 'method' => 'backup', 'state' => 'pending', 'note' => "PITR: {$why}"]);
            }
        }

        $progress = $this->databases->pitrProgress((string) $item['restore'], $recovery->requested_by);

        return [...$item, 'state' => $progress['state'], 'message' => $progress['message']];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function volume(ServerRecovery $recovery, array $item): array
    {
        if ($item['state'] === 'pending') {
            $item = [...$item, 'state' => 'running', 'operation' => $this->volumes->restoreOnto((string) $item['id'], $recovery->target_server_id, $recovery->requested_by)];
        }

        $progress = $this->volumes->progress((string) $item['operation']);

        return [...$item, 'state' => $progress['state'], 'message' => $progress['message']];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function deploy(ServerRecovery $recovery, array $item): array
    {
        return $this->deployAndPoll(
            (string) $item['id'],
            $recovery->requested_by,
            $item,
            "Recovered from {$recovery->lost_server_name}",
            neverDeployedState: 'skipped',
            adoptFrom: $recovery->created_at->getTimestamp(),
        );
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function domain(ServerRecovery $recovery, array $item): array
    {
        $record = collect($this->domains->forSites([(string) $item['site_id']]))->firstWhere('name', $item['id']);
        $target = $this->servers->find($recovery->target_server_id);
        $address = implode(' / ', array_filter([$target?->ipv4, $target?->ipv6]));

        return [...$item, ...self::domainRecordState($record, managedOnly: true, manualMessage: "Point its DNS record at {$address}.")];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return list<array{key: string, title: string, status: string, message: ?string, items: list<array<string, mixed>>}>
     */
    private static function steps(array $plan, ServerData $target): array
    {
        $items = [
            'replacement' => [self::stepItem($target->id, $target->name)],
            'sites' => array_map(fn (array $site) => self::stepItem($site['id'], $site['name']), $plan['sites']),
            'databases' => array_map(fn (array $instance) => self::stepItem($instance['id'], $instance['name'], extra: ['phase' => 'create', 'method' => $instance['method'] ?? 'backup']), $plan['databases']),
            'volumes' => array_map(fn (array $volume) => match ($volume['method']) {
                'none' => self::stepItem($volume['id'], $volume['name'], 'skipped', 'No backup: it starts empty.'),
                'manual' => self::stepItem($volume['id'], $volume['name'], 'manual', 'Its backups use your own key: restore the latest one on the Volumes page with your age identity.'),
                default => self::stepItem($volume['id'], $volume['name']),
            }, $plan['volumes']),
            'deploy' => array_map(fn (array $site) => self::stepItem($site['id'], $site['name']), $plan['sites']),
            'domains' => array_map(fn (array $domain) => self::stepItem($domain['name'], $domain['name'], extra: ['site_id' => $domain['site_id']]), $plan['domains']),
        ];

        return self::scaffoldSteps(ServerRecovery::STEPS, $items);
    }
}
