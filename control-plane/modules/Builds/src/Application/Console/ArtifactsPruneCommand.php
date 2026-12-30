<?php

namespace Forest\Builds\Application\Console;

use Forest\Builds\Application\ArtifactPruner;
use Illuminate\Console\Command;

final class ArtifactsPruneCommand extends Command
{
    protected $signature = 'forest:artifacts-prune {--dry-run : list what would be pruned, delete nothing}';

    protected $description = 'Delete build artifacts beyond retention and stale or orphaned local artifact files';

    public function handle(ArtifactPruner $pruner): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $pruner->prune(dryRun: $dryRun);
        $verb = $dryRun ? 'would be pruned' : 'pruned';
        $delVerb = $dryRun ? 'would be deleted' : 'deleted';

        $this->info(sprintf(
            '%d build(s) %s, %d artifact file(s) %s, %d orphan/temp file(s) %s, %d artifact group(s) kept.',
            $result['pruned_builds'],
            $verb,
            $result['deleted_files'],
            $delVerb,
            $result['deleted_orphans'],
            $delVerb,
            $result['kept_groups'],
        ));

        return self::SUCCESS;
    }
}
