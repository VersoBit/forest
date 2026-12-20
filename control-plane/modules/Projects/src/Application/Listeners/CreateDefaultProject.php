<?php

namespace Forest\Projects\Application\Listeners;

use Forest\Identity\Events\OrganizationCreated;
use Forest\Projects\Application\Actions\EnsureDefaultProject;

final class CreateDefaultProject
{
    public function __construct(private readonly EnsureDefaultProject $defaultProject) {}

    public function handle(OrganizationCreated $event): void
    {
        ($this->defaultProject)($event->organizationId, $event->ownerId);
    }
}
