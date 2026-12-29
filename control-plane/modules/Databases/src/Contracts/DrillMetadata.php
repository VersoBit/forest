<?php

namespace Forest\Databases\Contracts;

/**
 * Shared drill payload metadata for FKB1 backups and Kopia snapshots (database and volume drills).
 */
final class DrillMetadata
{
    /**
     * @param  array<string, string>  $encryption
     * @return array<string, mixed>
     */
    public static function fkb1(#[\SensitiveParameter] array $encryption, string $downloadUrl, ?string $sha256, ?string $plaintextSha256 = null, ?int $archiveBytes = null, ?int $uncompressedBytes = null): array
    {
        return array_filter([
            'source' => ['kind' => 'url', 'url' => $downloadUrl],
            'sha256' => $sha256,
            ...array_filter([
                'plaintext_sha256' => $plaintextSha256,
                'archive_bytes' => $archiveBytes,
                'uncompressed_bytes' => $uncompressedBytes,
            ], fn ($value) => $value !== null),
            'encryption' => $encryption,
        ], fn ($value) => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $kopia
     * @return array<string, mixed>
     */
    public static function kopia(array $kopia, ?string $rootId, ?int $uncompressedBytes = null): array
    {
        return array_filter([
            'kopia' => $kopia,
            'root_id' => $rootId,
            'uncompressed_bytes' => $uncompressedBytes,
        ], fn ($value) => $value !== null);
    }
}
