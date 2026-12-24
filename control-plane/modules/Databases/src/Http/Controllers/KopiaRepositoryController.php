<?php

namespace Forest\Databases\Http\Controllers;

use Forest\Databases\Application\Actions\DeleteKopiaRepository;
use Forest\Databases\Application\Actions\RunKopiaMaintenance;
use Forest\Databases\Application\Actions\SaveKopiaRepository;
use Forest\Databases\Application\Actions\VerifyKopiaRepository;
use Forest\Databases\Domain\Models\KopiaRepository;
use Forest\Databases\Domain\Policies\DatabasesPolicy;
use Forest\Databases\Infrastructure\Kopia\KopiaBuilds;
use Forest\Databases\Infrastructure\Kopia\KopiaEndpoint;
use Forest\Identity\Contracts\AuditLog;
use Forest\Identity\Contracts\CurrentOrganization;
use Forest\Identity\Contracts\OrganizationAccess;
use Forest\Kernel\Http\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class KopiaRepositoryController extends Controller
{
    public function __construct(
        private readonly CurrentOrganization $organization,
        private readonly OrganizationAccess $access,
    ) {}

    public function save(Request $request, SaveKopiaRepository $save): RedirectResponse
    {
        $organizationId = $this->organization->requireId();
        $this->access->authorize($request->user(), $organizationId, DatabasesPolicy::STORAGE);

        $data = $request->validate([
            'storage_provider_id' => ['required', 'string', 'size:26'],
            'prefix' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9._\/-]*$/'],
            'compression' => ['sometimes', Rule::in(KopiaRepository::COMPRESSIONS)],
            'object_lock_enabled' => ['sometimes', 'boolean'],
            'object_lock_days' => ['sometimes', 'integer', 'between:1,3650'],
            'default_for_new' => ['sometimes', 'boolean'],
            'retention_hourly' => ['nullable', 'integer', 'between:0,1000'],
            'retention_daily' => ['nullable', 'integer', 'between:0,1000'],
            'retention_weekly' => ['nullable', 'integer', 'between:0,520'],
            'retention_monthly' => ['nullable', 'integer', 'between:0,240'],
            'retention_annual' => ['nullable', 'integer', 'between:0,100'],
        ]);

        $save($organizationId, $data, $request->user()?->getAuthIdentifier());

        return back()->with('success', 'Kopia repository saved and verified.');
    }

    public function verify(Request $request, VerifyKopiaRepository $verify): RedirectResponse
    {
        $repo = $this->requireRepo($request);
        $verify($repo);

        return back()->with('success', 'Kopia repository verified.');
    }

    public function maintenance(Request $request, RunKopiaMaintenance $run): RedirectResponse
    {
        $repo = $this->requireRepo($request);
        $full = (bool) $request->boolean('full', true);
        $ok = $run($repo, $full);

        if (! $ok) {
            throw ValidationException::withMessages(['kopia' => $repo->fresh()?->last_maintenance_error ?: 'Maintenance could not start (already running or storage missing).']);
        }

        return back()->with('success', $full ? 'Full Kopia maintenance finished.' : 'Quick Kopia maintenance finished.');
    }

    /**
     * POST /databases/kopia/recovery-kit: returns the repository password and offline `kopia repository connect s3`
     * command. Requires storage permission + recent reauthentication; audited and never cached.
     */
    public function recoveryKit(Request $request, AuditLog $audit): JsonResponse
    {
        $repo = $this->requireRepo($request);
        $repo->loadMissing('storageProvider');

        if ($repo->storageProvider === null) {
            throw ValidationException::withMessages(['kopia' => 'The linked storage provider no longer exists.']);
        }

        $ep = KopiaEndpoint::fromProvider($repo->storageProvider, guard: false);
        $prefix = $repo->fullPrefix($repo->storageProvider);
        $commandParts = [
            'kopia repository connect s3',
            '--bucket='.escapeshellarg($ep['bucket']),
            '--endpoint='.escapeshellarg($ep['endpoint']),
            '--prefix='.escapeshellarg($prefix),
            ...($ep['region'] !== null ? ['--region='.escapeshellarg($ep['region'])] : []),
            ...($ep['disable_tls'] ? ['--disable-tls'] : []),
        ];
        $command = "AWS_ACCESS_KEY_ID=<your-access-key> AWS_SECRET_ACCESS_KEY=<your-secret-key> KOPIA_PASSWORD=<password> \\\n  ".implode(" \\\n  ", $commandParts);

        $audit->record('databases.kopia_recovery_kit_exported', 'kopia_repository', $repo->id, [
            'bucket' => $ep['bucket'],
            'prefix' => $prefix,
        ], $repo->organization_id);

        return response()->json([
            'repository_id' => $repo->id,
            'bucket' => $ep['bucket'],
            'endpoint' => $ep['endpoint'],
            'region' => $ep['region'],
            'prefix' => $prefix,
            'source_host' => $repo->sourceHost(),
            'password' => $repo->repository_password,
            'command' => $command,
            'filename' => "forest-kopia-recovery-{$repo->organization_id}.txt",
        ])->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, DeleteKopiaRepository $delete): RedirectResponse
    {
        $repo = $this->requireRepo($request);
        $delete($repo);

        return back()->with('success', 'Kopia repository disconnected. Existing snapshots remain in your bucket.');
    }

    /**
     * GET /install/kopia/kopia-linux-{arch}: public verified Kopia binary for agents (mirrors /install/edge/caddy-linux-{arch}).
     */
    public function binary(string $arch, KopiaBuilds $builds): BinaryFileResponse
    {
        $file = $builds->file($arch);

        if ($file === null) {
            throw new NotFoundHttpException;
        }

        return response()->download($file, "kopia-linux-{$arch}", [
            'Content-Type' => 'application/octet-stream',
            'X-Checksum-Sha256' => (string) $builds->checksum($arch),
        ]);
    }

    private function requireRepo(Request $request): KopiaRepository
    {
        $organizationId = $this->organization->requireId();
        $this->access->authorize($request->user(), $organizationId, DatabasesPolicy::STORAGE);

        return KopiaRepository::query()->where('organization_id', $organizationId)->firstOrFail();
    }
}
