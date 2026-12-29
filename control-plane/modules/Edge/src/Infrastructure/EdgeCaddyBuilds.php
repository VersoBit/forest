<?php

namespace Forest\Edge\Infrastructure;

use Forest\Kernel\Support\BinaryChecksums;

/**
 * Forest's Caddy builds for servers' edges (Caddy + caddy-ratelimit + caddy-dns/cloudflare), baked into the control
 * plane image next to the agent binaries (forest-caddy-linux-<arch> with a .sha256 sidecar) and served at
 * /install/edge/caddy-linux-<arch>. edge.caddy.apply carries the URL and checksum when a server needs rate limits.
 */
final class EdgeCaddyBuilds
{
    public const ARCHES = ['amd64', 'arm64'];

    public function file(string $arch): ?string
    {
        if (! in_array($arch, self::ARCHES, true)) {
            return null;
        }

        $file = rtrim((string) (config('edge.caddy_builds_path') ?: config('fleet.agent.binaries_path')), '/')."/forest-caddy-linux-{$arch}";

        return is_file($file) ? $file : null;
    }

    public function checksum(string $arch): ?string
    {
        $file = $this->file($arch);

        return $file === null ? null : BinaryChecksums::forFile($file);
    }

    /**
     * The payload's caddy_build for a server architecture ("amd64", "x86_64", "arm64", "aarch64"), or null when no build
     * is published for it.
     *
     * @return ?array{url: string, sha256: string}
     */
    public function forArch(?string $arch): ?array
    {
        $arch = match ($arch) {
            'x86_64', 'amd64' => 'amd64',
            'aarch64', 'arm64' => 'arm64',
            default => null,
        };

        if ($arch === null || ($sum = $this->checksum($arch)) === null) {
            return null;
        }

        $base = rtrim((string) (config('fleet.panel_url') ?: config('app.url')), '/');

        return ['url' => "{$base}/install/edge/caddy-linux-{$arch}", 'sha256' => $sum];
    }
}
