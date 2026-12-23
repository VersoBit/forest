<?php

namespace Forest\Databases\Infrastructure\Kopia;

use Forest\Databases\Domain\Models\KopiaRepository;
use Forest\Databases\Domain\Models\StorageProvider;

/**
 * Abstraction over the control plane's Kopia CLI runner so tests can fake CLI calls without external S3.
 */
interface KopiaRunner
{
    /**
     * Connects to an existing repository or initializes a new one, applies global policy + maintenance ownership, and
     * returns the repository's unique ID.
     */
    public function initializeOrConnect(KopiaRepository $repository, StorageProvider $provider): string;

    /**
     * Checks connectivity and repository status.
     */
    public function verify(KopiaRepository $repository, StorageProvider $provider): string;

    /**
     * Updates global compression/retention policy and maintenance settings on an existing repository.
     */
    public function applyPolicy(KopiaRepository $repository, StorageProvider $provider): void;

    /**
     * Lists directory entries at $path inside a snapshot root directory object.
     *
     * @return array{path: string, entries: list<array{name: string, path: string, type: string, size: int, mtime: string}>, total: int, truncated: bool}
     */
    public function browse(KopiaRepository $repository, StorageProvider $provider, string $rootId, string $path = ''): array;

    /**
     * Deletes a snapshot manifest by ID.
     */
    public function deleteSnapshot(KopiaRepository $repository, StorageProvider $provider, string $snapshotId): void;

    /**
     * Runs quick or full repository maintenance as the designated maintenance owner.
     */
    public function runMaintenance(KopiaRepository $repository, StorageProvider $provider, bool $full): void;
}
