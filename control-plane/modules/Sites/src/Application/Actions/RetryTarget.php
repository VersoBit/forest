<?php

namespace Forest\Sites\Application\Actions;

use Forest\Sites\Application\TargetProvisioner;
use Forest\Sites\Contracts\TargetStatus;
use Forest\Sites\Domain\Models\SiteTarget;
use Illuminate\Validation\ValidationException;

final class RetryTarget
{
    public function __construct(private readonly TargetProvisioner $provisioner) {}

    public function __invoke(SiteTarget $target): void
    {
        if ($target->status === TargetStatus::Provisioning) {
            throw ValidationException::withMessages(['target' => 'The server is still being prepared.']);
        }

        $this->provisioner->start($target);
    }
}
