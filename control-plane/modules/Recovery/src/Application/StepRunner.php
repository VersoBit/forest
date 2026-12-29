<?php

namespace Forest\Recovery\Application;

use Forest\Deployments\Contracts\DeploymentDirectory;
use Forest\Deployments\Contracts\DeploymentTrigger;
use Forest\Fleet\Contracts\Exceptions\AgentUnavailable;
use Forest\Identity\Contracts\AuditLog;
use Forest\Recovery\Domain\Models\StepRun;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Shared step machinery for {@see ServerRecoveryRunner} and {@see SiteMoveRunner}: locking, reset, advance, status
 * rollup, exception handling, deployment polling and step scaffolding. Subclasses supply the steps' own work and the
 * audit wording.
 */
abstract class StepRunner
{
    public function __construct(
        protected readonly DeploymentTrigger $deploys,
        protected readonly DeploymentDirectory $deployments,
        protected readonly AuditLog $audit,
    ) {}

    /** Failed items of a step go back to pending; the flow runs again from there. */
    public function retry(StepRun $run, string $stepKey): void
    {
        // Under the lock advance() takes: a scheduler tick never sees half-reset steps.
        Cache::lock($this->runLockKey($run), 120)->block(30, fn () => $this->reset($run->refresh(), $stepKey));
        [$subjectType, $subjectId] = $this->auditSubject($run);
        $this->audit->record($this->auditPrefix().'_retried', $subjectType, $subjectId, [...$this->auditContext($run), 'step' => $stepKey], $run->organization_id);
        $this->advance($run);
    }

    public function advance(StepRun $run): void
    {
        Cache::lock($this->runLockKey($run), 120)->get(function () use ($run) {
            $run->refresh();

            if (! $run->isRunning()) {
                return;
            }

            $steps = $run->steps;

            foreach ($steps as $i => $step) {
                if ($step['status'] === 'succeeded') {
                    continue;
                }

                $run->current_step = $step['key'];
                $run->steps = $steps;
                $steps[$i] = $this->runStep($run, $step);
                $run->forceFill(['steps' => $steps])->save();

                if ($steps[$i]['status'] !== 'succeeded') {
                    break;
                }
            }

            $statuses = array_column($steps, 'status');
            $status = match (true) {
                in_array('failed', $statuses, true) => 'failed',
                array_unique($statuses) === ['succeeded'] => 'succeeded',
                default => 'running',
            };

            $run->forceFill(['status' => $status, 'finished_at' => $status === 'running' ? null : now()])->save();

            if ($status !== 'running') {
                [$subjectType, $subjectId] = $this->auditSubject($run);
                $this->audit->record($this->auditPrefix()."_{$status}", $subjectType, $subjectId, [...$this->auditContext($run), 'step' => $run->current_step], $run->organization_id);
            }
        });

        $this->afterAdvance($run);
    }

    protected function reset(StepRun $run, string $stepKey): void
    {
        $steps = $run->steps;

        foreach ($steps as $i => $step) {
            if ($step['key'] !== $stepKey) {
                continue;
            }

            if ($step['status'] !== 'failed') {
                throw ValidationException::withMessages(['step' => 'Only a failed step can be retried.']);
            }

            foreach ($step['items'] as $j => $item) {
                if ($item['state'] === 'failed') {
                    $steps[$i]['items'][$j] = [...$item, 'state' => 'pending', 'message' => null, 'retry' => true];
                }
            }

            $steps[$i]['status'] = 'running';
            $steps[$i]['message'] = null;
        }

        $run->forceFill(['steps' => $steps, 'status' => 'running', 'finished_at' => null])->save();
    }

    /**
     * @param  array{key: string, title: string, status: string, message: ?string, items: list<array<string, mixed>>}  $step
     * @return array{key: string, title: string, status: string, message: ?string, items: list<array<string, mixed>>}
     */
    protected function runStep(StepRun $run, array $step): array
    {
        foreach ($step['items'] as $j => $item) {
            if (in_array($item['state'], [...StepRun::DONE, 'failed'], true)) {
                continue;
            }

            try {
                $step['items'][$j] = $this->runItem($run, $step['key'], $item);
            } catch (ValidationException $e) {
                $step['items'][$j] = [...$item, 'state' => 'failed', 'message' => (string) collect($e->errors())->flatten()->first()];
            } catch (AgentUnavailable) {
                $step['items'][$j] = [...$item, 'state' => 'failed', 'message' => $this->agentUnavailableMessage($run)];
            } catch (Throwable $e) {
                report($e);
                Log::warning($this->failureLogMessage(), [...$this->auditContext($run), 'step' => $step['key'], 'item' => $item['id'] ?? null]);
                $step['items'][$j] = [...$item, 'state' => 'failed', 'message' => 'Unexpected error: '.mb_substr($e->getMessage(), 0, 300)];
            }
        }

        $step = $this->extendStep($run, $step);

        $states = array_column($step['items'], 'state');
        $step['status'] = match (true) {
            in_array('failed', $states, true) => 'failed',
            array_diff($states, StepRun::DONE) === [] => 'succeeded',
            default => 'running',
        };

        return $step;
    }

    /**
     * @param  array{key: string, title: string, status: string, message: ?string, items: list<array<string, mixed>>}  $step
     * @return array{key: string, title: string, status: string, message: ?string, items: list<array<string, mixed>>}
     */
    protected function extendStep(StepRun $run, array $step): array
    {
        return $step;
    }

    protected function afterAdvance(StepRun $run): void {}

    /**
     * Deploy the site (once per item) and wait for it; never deployed: nothing to do unless a state is set.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    protected function deployAndPoll(
        string $siteId,
        ?string $requestedBy,
        array $item,
        string $message,
        string $neverDeployedState = 'succeeded',
        ?int $adoptFrom = null,
        bool $announceSucceeded = false,
    ): array {
        $current = $this->deployments->currentForSites([$siteId])[$siteId] ?? null;

        if ($item['state'] === 'pending') {
            if ($current === null) {
                return [...$item, 'state' => $neverDeployedState, 'message' => 'Never deployed: its first deploy goes to the new server.'];
            }

            // A deploy queued by an earlier step (after the flow started) counts when allowed.
            $adopt = $adoptFrom !== null && $current->createdAt->getTimestamp() >= $adoptFrom && ! in_array($current->status, ['failed', 'cancelled'], true);
            $id = $adopt ? $current->id : $this->deploys->deploy($siteId, $requestedBy, message: $message);
            $item = [...$item, 'state' => 'running', 'deployment' => $id, 'since' => now()->getTimestamp()];
            $current = $this->deployments->currentForSites([$siteId])[$siteId] ?? $current;
        }

        if ($current === null) {
            return [...$item, 'state' => 'failed', 'message' => 'The deployment disappeared.'];
        }

        // A newer deployment than ours (someone deployed meanwhile) settles it too.
        $ours = $current->id === ($item['deployment'] ?? null) || $current->createdAt->getTimestamp() >= (int) ($item['since'] ?? 0);

        return match (true) {
            ! $ours => [...$item, 'state' => 'running', 'message' => 'Queued.'],
            $current->status === 'succeeded' => [...$item, 'state' => 'succeeded', 'message' => $announceSucceeded ? "Deployment #{$current->number} succeeded." : null],
            in_array($current->status, ['failed', 'cancelled'], true) => [...$item, 'state' => 'failed', 'message' => $current->error ?: "Deployment #{$current->number} {$current->status}."],
            default => [...$item, 'state' => 'running', 'message' => "Deployment #{$current->number}: {$current->status}."],
        };
    }

    /**
     * @param  ?array{managed?: bool, status?: ?string}  $record
     * @return array{state: string, message: string}
     */
    protected static function domainRecordState(?array $record, bool $managedOnly, string $manualMessage): array
    {
        if ($record === null) {
            return ['state' => 'skipped', 'message' => 'The domain was removed.'];
        }

        $managed = ! $managedOnly || (bool) ($record['managed'] ?? false);

        if ($managed && ($record['status'] ?? null) === 'synced') {
            return ['state' => 'succeeded', 'message' => 'Forest moved its DNS record to the new server.'];
        }

        if ($managed && in_array($record['status'] ?? null, ['conflict', 'error'], true)) {
            return ['state' => 'failed', 'message' => "Its Cloudflare record is in {$record['status']}: see the domain's settings."];
        }

        if ($managed && ($record['status'] ?? null) === 'pending') {
            return ['state' => 'running', 'message' => 'Updating its DNS record at Cloudflare.'];
        }

        return ['state' => 'manual', 'message' => $manualMessage];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected static function stepItem(string $id, string $label, string $state = 'pending', ?string $message = null, array $extra = []): array
    {
        return ['id' => $id, 'label' => $label, 'state' => $state, 'message' => $message, ...$extra];
    }

    /**
     * @param  array<string, string>  $titles
     * @param  array<string, list<array<string, mixed>>>  $items
     * @return list<array{key: string, title: string, status: string, message: ?string, items: list<array<string, mixed>>}>
     */
    protected static function scaffoldSteps(array $titles, array $items): array
    {
        $steps = [];

        foreach ($titles as $key => $title) {
            $steps[] = ['key' => $key, 'title' => $title, 'status' => 'pending', 'message' => null, 'items' => $items[$key]];
        }

        return $steps;
    }

    protected function runLockKey(StepRun $run): string
    {
        return "recovery:{$this->flowKey()}:{$run->id}";
    }

    protected function auditPrefix(): string
    {
        return 'recovery.'.str_replace('-', '_', $this->flowKey());
    }

    abstract protected function flowKey(): string;

    /** @return array{0: string, 1: string} audit subject type and id */
    abstract protected function auditSubject(StepRun $run): array;

    /** @return array<string, string> */
    abstract protected function auditContext(StepRun $run): array;

    /** @param array<string, mixed> $item @return array<string, mixed> */
    abstract protected function runItem(StepRun $run, string $stepKey, array $item): array;

    abstract protected function agentUnavailableMessage(StepRun $run): string;

    abstract protected function failureLogMessage(): string;
}
