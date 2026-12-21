<?php

namespace Forest\Builds\Application\Actions;

use Forest\Builds\Application\BuildProgress;
use Forest\Builds\Domain\Models\Build;
use Forest\Identity\Contracts\AuditLog;

/**
 * Cancel a build. Running builds are aborted by the builder on its next event delivery (HTTP 410).
 */
final class CancelBuild
{
    public function __construct(
        private readonly BuildProgress $progress,
        private readonly AuditLog $audit,
    ) {}

    public function __invoke(Build $build, string $reason = 'Cancelled by a user.', ?string $actorId = null): bool
    {
        if (! $this->progress->cancel($build, $reason)) {
            return false;
        }

        $this->audit->record('builds.cancelled', 'build', $build->id, ['site_id' => $build->site_id], $build->organization_id, $actorId);

        return true;
    }
}
