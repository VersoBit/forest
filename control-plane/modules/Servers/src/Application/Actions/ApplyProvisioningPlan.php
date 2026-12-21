<?php

namespace Forest\Servers\Application\Actions;

use Forest\Fleet\Contracts\AgentDirectory;
use Forest\Fleet\Contracts\AgentGateway;
use Forest\Fleet\Contracts\Exceptions\AgentUnavailable;
use Forest\Identity\Contracts\AuditLog;
use Forest\Servers\Application\MachineChecks;
use Forest\Servers\Application\PhpVersionsForOs;
use Forest\Servers\Application\ServerStatusUpdater;
use Forest\Servers\Contracts\ServerStatus;
use Forest\Servers\Domain\Models\Server;
use Forest\Servers\Infrastructure\ProvisioningPlanBuilder;
use Forest\Sites\Contracts\NodeRuntime;
use Illuminate\Validation\ValidationException;

/**
 * Sends the full provisioning plan (provision.apply) to the server's agent. Used after the machine check (or right
 * after enrollment for agents without it), to retry a failed provisioning and to converge after changes (e.g. PHP
 * version removal). The plan follows the latest machine check's decisions, recomputed for the current stack.
 */
final class ApplyProvisioningPlan
{
    public function __construct(
        private readonly AgentGateway $agents,
        private readonly ProvisioningPlanBuilder $plans,
        private readonly ServerStatusUpdater $status,
        private readonly AuditLog $audit,
        private readonly PhpVersionsForOs $php,
        private readonly MachineChecks $checks,
        private readonly AgentDirectory $agentDirectory,
    ) {}

    public function __invoke(Server $server, bool $markProvisioning = true): string
    {
        $attempt = $server->provision_attempts + 1;
        $phpNote = $this->php->fit($server);
        $node = $server->stack->node;

        if ($node !== null && NodeRuntime::isIsolated($node)
            && ! ($this->agentDirectory->forServer($server->id)?->supports(NodeRuntime::FEATURE) ?? false)) {
            throw ValidationException::withMessages(['server' => "The Forest agent on this server is too old for Node.js {$node}; update the agent first."]);
        }

        try {
            $handle = $this->agents->dispatch(
                $server->id,
                'provision.apply',
                $this->plans->build($server, $this->checks->current($server)),
                (int) config('servers.provision_timeout', 1800),
                "provision:{$server->id}:{$attempt}",
            );
        } catch (AgentUnavailable) {
            if (! $markProvisioning) {
                throw ValidationException::withMessages(['server' => 'The server agent is not connected. Reinstall the agent first.']);
            }

            $this->status->set($server, ServerStatus::Error, 'The server agent is not enrolled. Run the install command on the server.');

            return '';
        }

        $attributes = ['provision_command_id' => $handle->id, 'provision_attempts' => $attempt];

        if ($markProvisioning) {
            $this->status->set($server, ServerStatus::Provisioning, trim('Applying provisioning plan. '.$phpNote), $attributes);
        } else {
            $server->forceFill($attributes)->save();
        }

        $this->audit->record('server.provisioning_started', 'server', $server->id, ['attempt' => $attempt, 'command_id' => $handle->id], $server->organization_id);

        return $handle->id;
    }
}
