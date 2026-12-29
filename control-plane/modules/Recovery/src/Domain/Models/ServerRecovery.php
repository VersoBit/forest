<?php

namespace Forest\Recovery\Domain\Models;

use Illuminate\Support\Carbon;

/**
 * One run of "This server is gone": the lost server's databases, volumes, services and domains brought back on the
 * target server, step by step.
 *
 * Steps, in order: replacement (the target is active), sites (their servers swapped, no deploy yet; edge routes and
 * managed DNS follow), databases (relocated, then restored), volumes (restored, attachments handed over), deploy
 * (every site redeployed on the restored data), domains (managed ones verified, others listed to change by hand).
 * A step's items each have a state: pending → running → succeeded | skipped | manual | failed.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $lost_server_id
 * @property string $lost_server_name
 * @property string $target_server_id
 * @property string $target_server_name
 * @property string $status running | failed | succeeded
 * @property ?string $current_step
 * @property list<array{key: string, title: string, status: string, message: ?string, items: list<array<string, mixed>>}> $steps
 * @property array<string, mixed> $plan
 * @property ?string $requested_by
 * @property ?Carbon $finished_at
 * @property Carbon $created_at
 */
class ServerRecovery extends StepRun
{
    public const STEPS = [
        'replacement' => 'Replacement server',
        'sites' => 'Move services',
        'databases' => 'Restore databases',
        'volumes' => 'Restore volumes',
        'deploy' => 'Redeploy services',
        'domains' => 'Domains',
    ];

    protected $table = 'recovery_server_recoveries';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            ...parent::casts(),
            'plan' => 'array',
        ];
    }
}
