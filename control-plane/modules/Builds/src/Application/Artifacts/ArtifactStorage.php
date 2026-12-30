<?php

namespace Forest\Builds\Application\Artifacts;

/**
 * Where native release tarballs live. Builders upload with a presigned PUT; agents download with a
 * presigned GET (deploy.fetch). Drivers: `local` (served by this control plane through signed,
 * expiring URLs) and `s3` (any S3-compatible store, SigV4 presigned URLs).
 */
interface ArtifactStorage
{
    public function driver(): string;

    /**
     * @return array{url: string, headers: array<string, string>}
     */
    public function uploadTarget(string $key, int $ttlSeconds): array;

    /** Presigned https GET URL. */
    public function downloadUrl(string $key, int $ttlSeconds): string;

    /** SHA-256 of the stored object when the driver can compute it cheaply (local), else null. */
    public function checksum(string $key): ?string;

    public function size(string $key): ?int;

    /** Whether the stored object is present (always true for S3 to avoid an extra HEAD request). */
    public function exists(string $key): bool;

    /** Delete the stored object; returns true when deleted or already absent, false on failure. */
    public function delete(string $key): bool;
}
