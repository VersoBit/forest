<?php

namespace Forest\Config\Application\Actions;

use Forest\Config\Application\Runs\FileFetcher;
use Forest\Config\Application\Runs\RunEngine;
use Forest\Config\Domain\Enums\RunTrigger;
use Forest\Config\Domain\Models\ConfigRun;
use Forest\Config\Domain\Models\ConfigSource;
use Forest\Projects\Contracts\Data\EnvironmentData;
use Illuminate\Validation\ValidationException;

/**
 * A run asked for by a person (the CLI's `forest apply`, the dashboard's "Apply now"): from a file they send (commit
 * null: the units deploy their branch's head), or from the file at a commit.
 */
final class RequestRun
{
    public function __construct(
        private readonly FileFetcher $files,
        private readonly RunEngine $engine,
    ) {}

    public function __invoke(ConfigSource $source, EnvironmentData $environment, ?string $file, ?string $format, ?string $commit, RunTrigger $trigger, ?string $userId, bool $allowDestroy = false, ?string $branch = null): ConfigRun
    {
        if ($file === null) {
            [$file, $problem] = $this->files->fetch($source, (string) $commit);

            if ($file === null) {
                throw ValidationException::withMessages(['commit' => $problem]);
            }

            $format = $source->format();
        }

        return $this->engine->start($source, $environment, $file, $format === 'json' ? 'json' : 'yaml', $trigger, $commit, $branch, $userId, $allowDestroy);
    }
}
