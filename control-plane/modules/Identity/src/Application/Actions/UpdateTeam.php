<?php

namespace Forest\Identity\Application\Actions;

use Forest\Identity\Contracts\AuditLog;
use Forest\Identity\Domain\Models\Team;

final class UpdateTeam
{
    public function __construct(private readonly AuditLog $audit) {}

    public function __invoke(Team $team, string $name, ?string $description): Team
    {
        $team->update(['name' => $name, 'description' => $description]);

        $this->audit->record('team.updated', 'team', $team->id, ['name' => $name], $team->organization_id);

        return $team;
    }
}
