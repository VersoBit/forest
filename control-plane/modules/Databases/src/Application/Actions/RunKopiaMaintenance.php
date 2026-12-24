<?php

namespace Forest\Databases\Application\Actions;

use Forest\Alerting\Contracts\AlertConditions;
use Forest\Alerting\Contracts\Data\AlertData;
use Forest\Alerting\Contracts\Severity;
use Forest\Databases\Domain\Models\KopiaRepository;
use Forest\Databases\Infrastructure\Kopia\KopiaRunner;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Runs serialized Kopia maintenance from the control plane so app servers never race each other or spend extra RAM.
 */
final class RunKopiaMaintenance
{
    public const ALERT_FAILED = 'databases.kopia_maintenance_failed';

    public function __construct(
        private readonly KopiaRunner $runner,
        private readonly AlertConditions $alerts,
    ) {}

    public function __invoke(KopiaRepository $repository, bool $full = false): bool
    {
        $repository->loadMissing('storageProvider');

        if ($repository->storageProvider === null) {
            return false;
        }

        $lock = Cache::lock("kopia:maintenance:{$repository->id}", (int) config('databases.kopia.timeouts.maintenance', 1800));

        if (! $lock->get()) {
            return false;
        }

        $error = null;

        try {
            $this->runner->runMaintenance($repository, $repository->storageProvider, $full);
            $repository->forceFill([
                'last_maintenance_at' => now(),
                'last_maintenance_status' => 'succeeded',
                'last_maintenance_error' => null,
            ])->save();
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 1000);
            $repository->forceFill([
                'last_maintenance_at' => now(),
                'last_maintenance_status' => 'failed',
                'last_maintenance_error' => $error,
            ])->save();
        } finally {
            $lock->release();
        }

        $this->alerts->observe(
            $repository->organization_id,
            self::ALERT_FAILED.':'.$repository->id,
            $error !== null,
            fn () => new AlertData(
                $repository->organization_id,
                self::ALERT_FAILED,
                Severity::Warning,
                'Kopia repository maintenance failed',
                'Scheduled Kopia maintenance failed on the organization repository.',
                '/settings/storage',
                context: ['kopia_repository_id' => $repository->id, 'full' => $full],
                detail: (string) $error,
            ),
            fn () => new AlertData(
                $repository->organization_id,
                self::ALERT_FAILED,
                Severity::Info,
                'Kopia repository maintenance recovered',
                '',
                '/settings/storage',
            ),
        );

        return $error === null;
    }
}
