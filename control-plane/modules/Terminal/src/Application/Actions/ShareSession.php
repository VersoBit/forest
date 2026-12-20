<?php

namespace Forest\Terminal\Application\Actions;

use Forest\Identity\Contracts\AuditLog;
use Forest\Terminal\Application\SessionTransitions;
use Forest\Terminal\Domain\Models\TerminalSession;
use Forest\Terminal\Infrastructure\RelayKicker;

final class ShareSession
{
    public function __construct(
        private readonly SessionTransitions $transitions,
        private readonly AuditLog $audit,
        private readonly RelayKicker $relay,
    ) {}

    public function __invoke(TerminalSession $session, bool $shared): void
    {
        if ($session->shared === $shared) {
            return;
        }

        $previousEpoch = $session->channel_epoch;

        // Presence channels are authorized only on subscribe: unsharing moves the session to a new
        // channel name so watchers that are no longer allowed cannot keep receiving output.
        $session->forceFill(['shared' => $shared, 'channel_epoch' => $shared ? $previousEpoch : $previousEpoch + 1])->save();

        $this->audit->record($shared ? 'terminal.session_shared' : 'terminal.session_unshared', 'terminal_session', $session->id, [
            'server_id' => $session->server_id,
        ], $session->organization_id);

        if (! $shared) {
            // Tell everyone on the old channel (the owner resubscribes to the new epoch; others are refused).
            $this->transitions->broadcast($session, $previousEpoch);
            // Watchers connected through the relay keep their socket otherwise: only the owner's stay.
            $this->relay->kick($session, keep: $session->user_id);
        }

        $this->transitions->broadcast($session);
    }
}
