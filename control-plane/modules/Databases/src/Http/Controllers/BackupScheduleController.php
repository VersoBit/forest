<?php

namespace Forest\Databases\Http\Controllers;

use Forest\Databases\Application\Actions\DeleteBackupSchedule;
use Forest\Databases\Application\Actions\RunBackupSchedule;
use Forest\Databases\Application\Actions\SaveBackupSchedule;
use Forest\Databases\Application\Actions\StartDrill;
use Forest\Databases\Domain\Models\BackupSchedule;
use Forest\Databases\Domain\Models\DatabaseInstance;
use Forest\Databases\Domain\Policies\DatabasesPolicy;
use Forest\Databases\Infrastructure\Config\DatabasesReconciler;
use Forest\Identity\Contracts\OrganizationAccess;
use Forest\Kernel\Http\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class BackupScheduleController extends Controller
{
    use GuardsConfigManaged;

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'storage_provider_id' => ['nullable', 'required_unless:backend,kopia', 'string'],
            'backend' => ['sometimes', 'in:fkb1,kopia'],
            'database_ids' => ['required', 'array', 'min:1', 'max:200'],
            'database_ids.*' => ['string'],
            'cron' => ['required', 'string', 'max:120'],
            'retention_count' => ['nullable', 'integer', 'between:1,1000'],
            'retention_days' => ['nullable', 'integer', 'between:1,3650'],
            'enabled' => ['boolean'],
            'encryption_mode' => ['nullable', 'in:cp,customer'],
            'age_recipient' => ['nullable', 'string', 'max:100'],
            'drill' => ['nullable', 'in:off,weekly,monthly'],
            'drill_query' => ['nullable', 'string', 'max:4000'],
            'drill_server_id' => ['nullable', 'string', 'size:26'],
        ];
    }

    public function store(Request $request, DatabaseInstance $instance, SaveBackupSchedule $save): RedirectResponse
    {
        $this->authorize('manage', $instance);

        $data = $request->validate($this->rules());

        if ($data['name'] === DatabasesReconciler::SCHEDULE && $this->managed('database_instance', $instance->id)->any()) {
            throw ValidationException::withMessages(['name' => 'This name is reserved for the schedule forest.yaml manages.']);
        }

        $this->authorizeDrillServer($request, $instance->organization_id, $data, null);
        $save($instance, $data, null, $request->user()?->getAuthIdentifier());

        return back();
    }

    public function update(Request $request, BackupSchedule $backupSchedule, SaveBackupSchedule $save): RedirectResponse
    {
        $this->authorize('manage', $backupSchedule);

        $data = $request->validate($this->rules());
        $this->guardSchedule($backupSchedule, $data);
        $this->authorizeDrillServer($request, $backupSchedule->organization_id, $data, $backupSchedule->drill_server_id);
        $save($backupSchedule->instance, $data, $backupSchedule);

        return back();
    }

    public function run(Request $request, BackupSchedule $backupSchedule, RunBackupSchedule $run): RedirectResponse
    {
        $this->authorize('manage', $backupSchedule);

        $run($backupSchedule, 'manual', $request->user()?->getAuthIdentifier());

        return back();
    }

    /** POST /databases/schedules/{schedule}/drill: a restore drill now (the schedule's next one stays as planned). */
    public function drill(Request $request, BackupSchedule $backupSchedule, StartDrill $start): RedirectResponse
    {
        $this->authorize('manage', $backupSchedule);

        $start($backupSchedule, true, $request->user()?->getAuthIdentifier());

        return back();
    }

    public function destroy(BackupSchedule $backupSchedule, DeleteBackupSchedule $delete): RedirectResponse
    {
        $this->authorize('manage', $backupSchedule);
        $this->guardManaged('backup_schedule', $backupSchedule->id, 'schedule', 'this backup schedule');

        $delete($backupSchedule);

        return back();
    }

    /**
     * Drills on another server put the restored data there: choosing (or changing) a drill server takes the restore
     * permission (admins), like restoring a backup does.
     *
     * @param  array<string, mixed>  $data
     */
    private function authorizeDrillServer(Request $request, string $organizationId, array $data, ?string $current): void
    {
        $server = isset($data['drill_server_id']) && $data['drill_server_id'] !== '' ? strtolower((string) $data['drill_server_id']) : null;

        if ($server !== null && $server !== $current && ! app(OrganizationAccess::class)->can($request->user(), $organizationId, DatabasesPolicy::RESTORE)) {
            throw ValidationException::withMessages(['drill_server_id' => 'Only admins can run drills on another server (it receives the restored data).']);
        }
    }
}
