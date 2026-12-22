<?php

namespace Forest\Projects\Application\Actions;

use Forest\Identity\Contracts\AuditLog;
use Forest\Projects\Domain\Models\Project;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Delete an empty project when at least one project remains in the organization.
 * Deleting the default project promotes the oldest remaining project.
 * Services are never deleted implicitly: delete or move them first.
 */
final class DeleteProject
{
    public function __construct(private readonly AuditLog $audit) {}

    /**
     * @throws ValidationException
     */
    public function __invoke(Project $project): void
    {
        $result = DB::transaction(function () use ($project): ?array {
            // Serializes with another delete: the organization keeps at least one project and one default.
            $projects = Project::query()
                ->where('organization_id', $project->organization_id)
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $current = $projects->firstWhere('id', $project->id);

            if ($current === null) {
                return null;
            }

            if ($projects->count() <= 1) {
                throw ValidationException::withMessages(['project' => 'The last remaining project cannot be deleted.']);
            }

            if ($current->services()->exists()) {
                throw ValidationException::withMessages(['project' => 'Delete the services of this project first.']);
            }

            $wasDefault = $current->is_default;
            $name = $current->name;
            $current->delete();

            $remaining = $projects->reject(fn (Project $other) => $other->id === $current->id);
            $promoted = null;

            if ($wasDefault && ! $remaining->contains(fn (Project $other) => $other->is_default)) {
                $promoted = $remaining->first();
                $promoted?->forceFill(['is_default' => true])->save();
            }

            return ['name' => $name, 'promoted_default_id' => $promoted?->id];
        });

        if ($result === null) {
            return;
        }

        $meta = ['name' => $result['name']];

        if ($result['promoted_default_id'] !== null) {
            $meta['promoted_default_id'] = $result['promoted_default_id'];
        }

        $this->audit->record('project.deleted', 'project', $project->id, $meta, $project->organization_id);
    }
}
