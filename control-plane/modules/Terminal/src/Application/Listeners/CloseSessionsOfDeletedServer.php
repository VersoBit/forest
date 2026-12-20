<?php

namespace Forest\Terminal\Application\Listeners;

use Forest\Servers\Events\ServerDeleted;
use Forest\Terminal\Application\SessionTransitions;
use Forest\Terminal\Domain\Enums\SessionStatus;
use Forest\Terminal\Domain\Models\TerminalSession;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * The server is gone: end its live sessions. Recordings are kept.
 */
final class CloseSessionsOfDeletedServer implements ShouldQueue
{
    public function __construct(private readonly SessionTransitions $transitions) {}

    public function handle(ServerDeleted $event): void
    {
        TerminalSession::query()
            ->where('server_id', $event->serverId)
            ->where('organization_id', $event->organizationId)
            ->whereIn('status', SessionStatus::live())
            ->each(fn (TerminalSession $session) => $this->transitions->close($session, 'server_deleted'));
    }
}
