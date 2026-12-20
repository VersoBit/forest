<?php

namespace Forest\Identity\Application\Actions;

use Forest\Identity\Contracts\AuditLog;
use Forest\Identity\Domain\Models\Team;

final class DeleteTeam
{
    public function __construct(private readonly AuditLog $audit) {}

    public function __invoke(Team $team): void
    {
        $team->delete();

        $this->audit->record('team.deleted', 'team', $team->id, ['name' => $team->name], $team->organization_id);
    }
}
