<?php

namespace Forest\Databases\Contracts;

use Forest\Databases\Contracts\Data\KopiaConnectionPayload;
use Forest\Databases\Contracts\Data\KopiaRepositoryData;
use Forest\Databases\Contracts\Exceptions\KopiaUnavailable;

/**
 * Per-organization Kopia direct-to-S3 repository access for other modules (Volumes).
 */
interface KopiaStorage
{
    public function repository(string $organizationId): ?KopiaRepositoryData;

    /**
     * @throws KopiaUnavailable
     */
    public function connection(string $organizationId, ?string $repositoryId = null, ?string $serverArch = null): KopiaConnectionPayload;

    /**
     * List entries at a relative directory inside a Kopia snapshot tree.
     *
     * @return array{path: string, entries: list<array{name: string, path: string, type: string, size: int, mtime: string}>, total: int, truncated: bool}
     *
     * @throws KopiaUnavailable
     */
    public function browse(string $organizationId, string $repositoryId, string $rootId, string $path = ''): array;

    /**
     * Delete a single Kopia snapshot manifest from the repository.
     *
     * @throws KopiaUnavailable
     */
    public function deleteSnapshot(string $organizationId, string $repositoryId, string $snapshotId): void;
}
