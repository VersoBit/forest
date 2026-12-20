<?php

namespace Forest\Network\Application\Listeners;

use Forest\Fleet\Contracts\SkipsSandboxCommands;
use Forest\Fleet\Events\AgentCameOnline;
use Forest\Fleet\Events\AgentVersionChanged;
use Forest\Fleet\Events\CommandFailed;
use Forest\Fleet\Events\CommandFinished;
use Forest\Network\Application\ConfigureEbpf;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Settles the eBPF setting's delivery (docs/plans/network/ebpf.md), re-sends it to an upgraded agent (which may only now
 * list `net.ebpf`) and to an agent back online that has not applied it (turned off while it was offline).
 */
final class HandleEbpfOutcome implements ShouldQueue
{
    use SkipsSandboxCommands;

    public function __construct(private readonly ConfigureEbpf $configure) {}

    public function handleFinished(CommandFinished $event): void
    {
        if ($event->type === 'net.ebpf.configure') {
            $this->configure->settled($event->commandId, true);
        }
    }

    public function handleFailed(CommandFailed $event): void
    {
        if ($event->type === 'net.ebpf.configure') {
            $this->configure->settled($event->commandId, false, $event->error ?: "Command {$event->status}");
        }
    }

    public function handleOnline(AgentCameOnline $event): void
    {
        if ($event->serverId !== null) {
            $this->configure->converge($event->serverId);
        }
    }

    public function handleUpgrade(AgentVersionChanged $event): void
    {
        if ($event->serverId !== null) {
            ($this->configure)($event->serverId, force: true);
        }
    }
}
