<?php

namespace Forest\Deployments\Infrastructure;

use Forest\Deployments\Application\Actions\TriggerDeployment;
use Forest\Deployments\Contracts\DeploymentTrigger;
use Forest\Deployments\Domain\Enums\Trigger;
use Forest\Sites\Contracts\SiteDirectory;
use Illuminate\Validation\ValidationException;

final class ActionDeploymentTrigger implements DeploymentTrigger
{
    public function __construct(
        private readonly SiteDirectory $sites,
        private readonly TriggerDeployment $trigger,
    ) {}

    public function deploy(string $siteId, ?string $requestedBy = null, ?string $commit = null, ?string $message = null, ?string $author = null): string
    {
        $site = $this->sites->find(strtolower($siteId)) ?? throw ValidationException::withMessages(['site' => 'Unknown site.']);

        return ($this->trigger)($site, Trigger::Manual, commit: $commit, message: $message, author: $author, requestedBy: $requestedBy)->id;
    }
}
