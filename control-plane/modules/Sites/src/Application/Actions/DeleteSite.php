<?php

namespace Forest\Sites\Application\Actions;

use Forest\Identity\Contracts\AuditLog;
use Forest\Sites\Application\SourceControlLinker;
use Forest\Sites\Application\TargetProvisioner;
use Forest\Sites\Contracts\SiteRuntime;
use Forest\Sites\Domain\Models\Site;
use Forest\Sites\Events\SiteDeleted;
use Forest\Volumes\Contracts\ServiceVolumes;
use Illuminate\Validation\ValidationException;

/**
 * Delete a site: remove PHP-FPM pools, containers / compose projects and provider hooks; Edge drops its routes and
 * Processes its programs on SiteDeleted. Files under /srv/forest/sites/<slug> are left on the servers, and its volumes
 * too: Volumes deletes only those picked in $deleteVolumeIds (opt-in per volume, never protected ones), once the
 * containers stopped mounting them.
 */
final class DeleteSite
{
    public function __construct(
        private readonly TargetProvisioner $provisioner,
        private readonly SourceControlLinker $sourceControl,
        private readonly AuditLog $audit,
        private readonly ServiceVolumes $volumes,
    ) {}

    /**
     * @param  list<string>  $deleteVolumeIds
     *
     * @throws ValidationException when one of $deleteVolumeIds is protected or not the site's
     */
    public function __invoke(Site $site, bool $cleanupRemote = true, array $deleteVolumeIds = [], ?string $actorId = null): void
    {
        $site->loadMissing('targets');
        $serverIds = $site->serverIds();

        if (! $cleanupRemote && $deleteVolumeIds !== []) {
            throw ValidationException::withMessages(['delete_volumes' => 'Volumes are deleted on their servers: not without cleaning up the site there.']);
        }

        // First: a protected or foreign pick fails the delete before anything is removed. The picked volumes are
        // deleted on their servers once the containers stopped below no longer mount them (volume.delete wait_s).
        $this->volumes->releaseSite($site->id, $deleteVolumeIds, $actorId);

        if ($cleanupRemote && $site->runtime === SiteRuntime::PhpFpm && $site->php_version) {
            foreach ($serverIds as $serverId) {
                $this->provisioner->removePool($site, $serverId, $site->php_version);
            }
        }

        if ($cleanupRemote && $site->runtime->usesDocker()) {
            foreach ($serverIds as $serverId) {
                $this->provisioner->removeContainers($site, $serverId);
            }
        }

        if ($cleanupRemote) {
            $this->sourceControl->unlink($site->id, $site->source_connection_id, $site->repository, $site->deploy_key_id);
        }

        $site->delete();

        $this->audit->record('site.deleted', 'site', $site->id, ['name' => $site->name, 'slug' => $site->slug], $site->organization_id);
        SiteDeleted::dispatch($site->id, $site->organization_id, $site->slug, $serverIds);
    }
}
