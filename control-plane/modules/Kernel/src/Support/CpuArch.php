<?php

namespace Forest\Kernel\Support;

/**
 * Canonical CPU architecture names ("amd64", "arm64") from the aliases servers and agents report.
 */
final class CpuArch
{
    public static function normalize(?string $arch): ?string
    {
        return match (strtolower(trim((string) $arch))) {
            'amd64', 'x86_64', 'x64' => 'amd64',
            'arm64', 'aarch64', 'armv8', 'armv8l' => 'arm64',
            default => null,
        };
    }
}
