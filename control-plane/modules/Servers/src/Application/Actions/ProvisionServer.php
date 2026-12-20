<?php

namespace Forest\Servers\Application\Actions;

use Forest\Servers\Application\MachineChecks;
use Forest\Servers\Application\PhpVersionsForOs;
use Forest\Servers\Domain\Models\MachineInspection;
use Forest\Servers\Domain\Models\Server;

/**
 * Starts provisioning: the machine check first (agents with provision.v2), which applies the plan once nothing blocks;
 * older agents get the plan directly, as before.
 */
final class ProvisionServer
{
    public function __construct(
        private readonly MachineChecks $checks,
        private readonly RunMachineCheck $check,
        private readonly ApplyProvisioningPlan $apply,
        private readonly PhpVersionsForOs $php,
    ) {}

    /**
     * @return string the provision.inspect or provision.apply command id ('' when the agent is not enrolled)
     */
    public function __invoke(Server $server, ?string $actorId = null): string
    {
        $this->php->assertInstalledOptInSupported($server);

        if ($this->checks->supported($server)) {
            return ($this->check)($server, MachineInspection::PURPOSE_PROVISION, $actorId);
        }

        return ($this->apply)($server);
    }
}
