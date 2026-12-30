<?php

namespace Forest\Recovery\Domain\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Shared storage and step access for the recovery flows that run step by step ({@see ServerRecovery}, {@see SiteMove}).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $status
 * @property ?string $current_step
 * @property ?string $requested_by
 * @property list<array{key: string, title: string, status: string, message: ?string, items: list<array<string, mixed>>}> $steps
 * @property ?Carbon $finished_at
 * @property Carbon $created_at
 */
abstract class StepRun extends Model
{
    use HasUlids;

    /** Item states that let a step finish. */
    public const DONE = ['succeeded', 'skipped', 'manual'];

    /** @var list<string> */
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'steps' => 'array',
            'finished_at' => 'datetime',
        ];
    }

    public function isRunning(): bool
    {
        return $this->status === 'running';
    }

    /** @return array{key: string, title: string, status: string, message: ?string, items: list<array<string, mixed>>}|null */
    public function step(string $key): ?array
    {
        foreach ($this->steps as $step) {
            if ($step['key'] === $key) {
                return $step;
            }
        }

        return null;
    }
}
