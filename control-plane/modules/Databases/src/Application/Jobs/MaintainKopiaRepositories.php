<?php

namespace Forest\Databases\Application\Jobs;

use Forest\Databases\Application\Actions\RunKopiaMaintenance;
use Forest\Databases\Domain\Models\KopiaRepository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class MaintainKopiaRepositories implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 1800;

    public function __construct(public bool $full = false) {}

    public function uniqueId(): string
    {
        return $this->full ? 'full' : 'quick';
    }

    public function handle(RunKopiaMaintenance $run): void
    {
        KopiaRepository::query()
            ->with('storageProvider')
            ->where('status', KopiaRepository::STATUS_READY)
            ->chunkById(50, function ($repos) use ($run) {
                foreach ($repos as $repo) {
                    $run($repo, $this->full);
                }
            });
    }
}
