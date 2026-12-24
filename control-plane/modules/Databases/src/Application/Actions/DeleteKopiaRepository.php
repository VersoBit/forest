<?php

namespace Forest\Databases\Application\Actions;

use Forest\Databases\Contracts\BackupBackend;
use Forest\Databases\Domain\Models\BackupSchedule;
use Forest\Databases\Domain\Models\KopiaRepository;
use Forest\Identity\Contracts\AuditLog;
use Forest\Volumes\Contracts\ServiceVolumes;
use Illuminate\Validation\ValidationException;

/**
 * Disconnects an organization's Kopia repository row while leaving existing bucket objects untouched.
 */
final class DeleteKopiaRepository
{
    public function __construct(
        private readonly AuditLog $audit,
    ) {}

    public function __invoke(KopiaRepository $repository): void
    {
        $dbSchedules = BackupSchedule::query()
            ->where('organization_id', $repository->organization_id)
            ->where('backend', BackupBackend::Kopia->value)
            ->pluck('name');

        if ($dbSchedules->isNotEmpty()) {
            throw ValidationException::withMessages(['kopia' => 'Still used by database backup schedules: '.$dbSchedules->implode(', ').'.']);
        }

        if (app(ServiceVolumes::class)->hasKopiaSchedules($repository->organization_id)) {
            throw ValidationException::withMessages(['kopia' => 'Still used by one or more volume backup schedules. Switch or delete them first.']);
        }

        $id = $repository->id;
        $orgId = $repository->organization_id;
        $repository->delete();

        $this->audit->record('databases.kopia_repository_deleted', 'kopia_repository', $id, [], $orgId);
    }
}
