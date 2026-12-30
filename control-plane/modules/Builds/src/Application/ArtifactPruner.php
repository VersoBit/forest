<?php

namespace Forest\Builds\Application;

use FilesystemIterator;
use Forest\Builds\Application\Artifacts\ArtifactStorage;
use Forest\Builds\Contracts\BuildStatus;
use Forest\Builds\Domain\Models\Build;
use Forest\Builds\Domain\Models\BuildLog;
use Forest\Builds\Infrastructure\Artifacts\LocalArtifactStorage;
use Forest\Deployments\Contracts\RetainedBuilds;
use Forest\Sites\Contracts\SiteDirectory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Retention sweep for build artifacts: keeps the newest N distinct succeeded artifacts per site (and none older than
 * max_age_days), always protects builds referenced by pending/active releases or in-flight deployments, removes
 * artifacts left by failed/cancelled/timed-out builds, cleans deleted sites' native artifacts immediately while keeping
 * deleted sites' Docker builds for the registry grace period, and (on full sweeps) removes stale local upload temp
 * files, orphaned artifact files, empty directories, and expired build logs.
 */
final class ArtifactPruner
{
    public function __construct(
        private readonly ArtifactStorage $storage,
        private readonly SiteDirectory $sites,
        private readonly RetainedBuilds $retained,
    ) {}

    /**
     * @return array{pruned_builds: int, deleted_files: int, deleted_orphans: int, kept_groups: int}
     */
    public function prune(?string $siteId = null, bool $dryRun = false): array
    {
        $keep = max(1, (int) config('builds.artifacts.keep_per_site', 5));
        $cutoff = now()->subDays(max(1, (int) config('builds.artifacts.max_age_days', 90)));
        $deletedSiteGrace = now()->subDays(max(1, (int) config('builds.registry.deleted_site_grace_days', 7)));
        $protectedIds = array_flip($this->retained->protectedBuildIds($siteId));

        $prunedBuilds = 0;
        $deletedFiles = 0;
        $deletedOrphans = 0;
        $keptGroups = 0;

        $siteIds = Build::query()
            ->when($siteId !== null, fn ($q) => $q->where('site_id', $siteId))
            ->where('status', BuildStatus::Succeeded)
            ->whereNull('artifact_pruned_at')
            ->distinct()
            ->pluck('site_id')
            ->map(fn ($id) => (string) $id)
            ->values()
            ->all();

        $existingSites = $siteIds === [] ? [] : $this->sites->findMany($siteIds);

        foreach ($siteIds as $sid) {
            $siteExists = isset($existingSites[$sid]);
            $builds = Build::query()
                ->where('site_id', $sid)
                ->where('status', BuildStatus::Succeeded)
                ->whereNull('artifact_pruned_at')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get();

            // Distinct artifacts (a reused build shares its origin's), newest first.
            $artifacts = $builds->toBase()->groupBy(fn (Build $b) => $b->reused_build_id ?? $b->id);
            $retainedKeys = [];

            if (! $siteExists) {
                foreach ($artifacts as $groupKey => $group) {
                    /** @var Build $head */
                    $head = $group->first();
                    $protected = $this->groupIsProtected($group, $protectedIds);

                    if ($protected || ($head->mode === 'docker' && $head->created_at->greaterThan($deletedSiteGrace))) {
                        $retainedKeys[$groupKey] = true;
                    }
                }
            } else {
                foreach ($artifacts as $groupKey => $group) {
                    if ($this->groupIsProtected($group, $protectedIds)) {
                        $retainedKeys[$groupKey] = true;
                    }
                }

                $remainingSlots = max(0, $keep - count($retainedKeys));

                if ($remainingSlots > 0) {
                    $candidates = $artifacts->except(array_keys($retainedKeys))->take($remainingSlots);

                    foreach ($candidates as $groupKey => $group) {
                        /** @var Build $head */
                        $head = $group->first();

                        if ($head->created_at->greaterThan($cutoff)) {
                            $retainedKeys[$groupKey] = true;
                        }
                    }
                }
            }

            $keptGroups += count($retainedKeys);

            $retainedArtifactKeys = [];

            foreach (array_keys($retainedKeys) as $groupKey) {
                foreach ($artifacts->get($groupKey, collect()) as $build) {
                    /** @var Build $build */
                    if ($build->artifact_key !== null) {
                        $retainedArtifactKeys[$build->artifact_key] = true;
                    }
                }
            }

            foreach ($artifacts->except(array_keys($retainedKeys)) as $group) {
                $keys = [];

                foreach ($group as $build) {
                    /** @var Build $build */
                    if ($build->artifact_key !== null && ! isset($retainedArtifactKeys[$build->artifact_key])) {
                        $keys[$build->artifact_key] = true;
                    }
                }

                $allDeleted = true;
                $groupDeletedFiles = 0;

                foreach (array_keys($keys) as $key) {
                    $existed = $this->storage instanceof LocalArtifactStorage ? $this->storage->exists($key) : true;

                    if (! $dryRun && ! $this->storage->delete($key)) {
                        $allDeleted = false;

                        continue;
                    }

                    if ($existed) {
                        $groupDeletedFiles++;
                    }
                }

                if (! $allDeleted && ! $dryRun) {
                    continue;
                }

                $deletedFiles += $groupDeletedFiles;
                $prunedBuilds += $group->count();

                if (! $dryRun) {
                    $now = now();

                    foreach ($group as $build) {
                        /** @var Build $build */
                        $build->forceFill(['artifact_pruned_at' => $now])->save();
                    }
                }
            }
        }

        // Terminal non-succeeded builds may still hold an uploaded tarball if they failed after upload.
        $liveKeys = $this->liveArtifactKeys();
        $handledFailedKeys = [];

        $failedBuilds = Build::query()
            ->when($siteId !== null, fn ($q) => $q->where('site_id', $siteId))
            ->whereIn('status', [BuildStatus::Failed, BuildStatus::Cancelled, BuildStatus::TimedOut])
            ->whereNotNull('artifact_key')
            ->whereNull('artifact_pruned_at')
            ->get();

        foreach ($failedBuilds as $build) {
            /** @var Build $build */
            $key = (string) $build->artifact_key;

            if (isset($liveKeys[$key])) {
                continue;
            }

            if (! isset($handledFailedKeys[$key])) {
                $existed = $this->storage instanceof LocalArtifactStorage ? $this->storage->exists($key) : true;

                if (! $dryRun && ! $this->storage->delete($key)) {
                    $handledFailedKeys[$key] = false;

                    continue;
                }

                $handledFailedKeys[$key] = true;

                if ($existed) {
                    $deletedFiles++;
                }
            } elseif (! $handledFailedKeys[$key]) {
                continue;
            }

            $prunedBuilds++;

            if (! $dryRun) {
                $build->forceFill(['artifact_pruned_at' => now()])->save();
            }
        }

        if ($siteId === null) {
            if ($this->storage instanceof LocalArtifactStorage) {
                $deletedOrphans = $this->sweepLocalOrphans($this->storage, $dryRun);
            }

            if (! $dryRun) {
                BuildLog::query()->where('at', '<', now()->subDays(max(1, (int) config('builds.log_retention_days', 30))))->delete();
            }
        }

        return [
            'pruned_builds' => $prunedBuilds,
            'deleted_files' => $deletedFiles,
            'deleted_orphans' => $deletedOrphans,
            'kept_groups' => $keptGroups,
        ];
    }

    /**
     * @param  iterable<Build>  $group
     * @param  array<string, int>  $protectedIds
     */
    private function groupIsProtected(iterable $group, array $protectedIds): bool
    {
        foreach ($group as $build) {
            if (isset($protectedIds[$build->id]) || ($build->reused_build_id !== null && isset($protectedIds[$build->reused_build_id]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Artifact keys referenced by active builds or unpruned succeeded builds.
     *
     * @return array<string, true>
     */
    private function liveArtifactKeys(): array
    {
        $keys = Build::query()
            ->whereNotNull('artifact_key')
            ->where(fn ($q) => $q
                ->whereIn('status', BuildStatus::active())
                ->orWhere(fn ($q) => $q->where('status', BuildStatus::Succeeded)->whereNull('artifact_pruned_at')))
            ->distinct()
            ->pluck('artifact_key')
            ->all();

        $live = [];

        foreach ($keys as $key) {
            $live[(string) $key] = true;
        }

        return $live;
    }

    private function sweepLocalOrphans(LocalArtifactStorage $storage, bool $dryRun): int
    {
        $root = rtrim($storage->root(), '/');

        if (! is_dir($root)) {
            return 0;
        }

        $staleSeconds = max((int) config('builds.artifacts.upload_ttl', 3600), (int) config('builds.timeout', 1800) + 3600);
        $staleCutoff = now()->subSeconds($staleSeconds)->getTimestamp();
        $liveKeys = $this->liveArtifactKeys();
        $deleted = 0;

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $path = $file->getPathname();
            $mtime = $file->getMTime();

            if ($mtime === false || $mtime >= $staleCutoff) {
                continue;
            }

            $rel = str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($root) + 1));
            $isTempUpload = str_contains($file->getFilename(), '.upload-');
            $isOrphanArtifact = LocalArtifactStorage::validKey($rel) && ! isset($liveKeys[$rel]);

            if (! $isTempUpload && ! $isOrphanArtifact) {
                continue;
            }

            if ($dryRun || @unlink($path)) {
                $deleted++;
            }
        }

        if (! $dryRun) {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );

            /** @var SplFileInfo $entry */
            foreach ($entries as $entry) {
                if ($entry->isDir() && $entry->getPathname() !== $root) {
                    @rmdir($entry->getPathname());
                }
            }
        }

        return $deleted;
    }
}
