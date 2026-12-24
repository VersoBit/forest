<?php

namespace Forest\Databases\Application\Actions;

use Forest\Databases\Domain\Models\KopiaRepository;
use Forest\Databases\Infrastructure\Kopia\KopiaRunner;
use Illuminate\Validation\ValidationException;
use Throwable;

final class VerifyKopiaRepository
{
    public function __construct(private readonly KopiaRunner $runner) {}

    public function __invoke(KopiaRepository $repository): KopiaRepository
    {
        $repository->loadMissing('storageProvider');

        if ($repository->storageProvider === null) {
            throw ValidationException::withMessages(['kopia' => 'The storage provider linked to this Kopia repository no longer exists.']);
        }

        try {
            $repoId = $this->runner->verify($repository, $repository->storageProvider);
        } catch (Throwable $e) {
            $message = mb_substr($e->getMessage(), 0, 1000);
            $repository->forceFill([
                'status' => KopiaRepository::STATUS_FAILED,
                'status_message' => $message,
            ])->save();

            throw ValidationException::withMessages(['kopia' => "Kopia verification failed: {$message}"]);
        }

        $repository->forceFill([
            'status' => KopiaRepository::STATUS_READY,
            'status_message' => null,
            'kopia_repo_id' => $repoId !== '' ? $repoId : $repository->kopia_repo_id,
            'verified_at' => now(),
        ])->save();

        return $repository;
    }
}
