<?php

namespace Forest\Servers\Application\Actions;

use Forest\Identity\Contracts\AuditLog;
use Forest\Servers\Domain\Models\Server;

final class RenameServer
{
    public function __construct(private readonly AuditLog $audit) {}

    public function __invoke(Server $server, string $name): void
    {
        $from = $server->name;
        $server->forceFill(['name' => $name])->save();

        $this->audit->record('server.renamed', 'server', $server->id, ['from' => $from, 'to' => $name], $server->organization_id);
    }
}
