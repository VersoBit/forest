<?php

namespace Forest\Databases\Infrastructure\Kopia;

/**
 * Resolves the pinned Kopia binary delivered to agents: prefers the pre-baked binary in binaries_path served at
 * /install/kopia/kopia-linux-<arch> (format "binary"), falling back to the pinned official GitHub release tarball.
 */
final class KopiaBuilds
{
    public const ARCHES = ['amd64', 'arm64'];

    public function file(string $arch): ?string
    {
        if (! in_array($arch, self::ARCHES, true)) {
            return null;
        }

        $base = (string) (config('databases.kopia.binaries_path') ?: config('fleet.agent.binaries_path'));
        $file = rtrim($base, '/')."/kopia-linux-{$arch}";

        return is_file($file) ? $file : null;
    }

    public function checksum(string $arch): ?string
    {
        $file = $this->file($arch);

        if ($file === null) {
            return null;
        }

        $sidecar = "{$file}.sha256";

        if (is_file($sidecar) && filemtime($sidecar) >= filemtime($file)) {
            $sum = strtolower(trim(explode(' ', (string) file_get_contents($sidecar))[0]));

            if (preg_match('/^[a-f0-9]{64}$/', $sum) === 1) {
                return $sum;
            }
        }

        return hash_file('sha256', $file) ?: null;
    }

    /**
     * @return array{version: string, url: string, sha256: string, format: string}
     */
    public function forArch(?string $arch): array
    {
        $normalized = match (strtolower((string) $arch)) {
            'x86_64', 'amd64' => 'amd64',
            'aarch64', 'arm64' => 'arm64',
            default => 'amd64',
        };

        $version = (string) config('databases.kopia.version', '0.23.1');

        if (($sum = $this->checksum($normalized)) !== null) {
            $base = rtrim((string) (config('fleet.panel_url') ?: config('app.url')), '/');

            return [
                'version' => $version,
                'url' => "{$base}/install/kopia/kopia-linux-{$normalized}",
                'sha256' => $sum,
                'format' => 'binary',
            ];
        }

        $archRelease = $normalized === 'amd64' ? 'x64' : 'arm64';
        $urlTemplate = (string) config('databases.kopia.upstream_url');
        $url = str_replace(['{version}', '{arch_release}'], [$version, $archRelease], $urlTemplate);
        $sha = (string) config("databases.kopia.checksums.{$normalized}", '');

        return [
            'version' => $version,
            'url' => $url,
            'sha256' => $sha,
            'format' => 'tar.gz',
        ];
    }
}
