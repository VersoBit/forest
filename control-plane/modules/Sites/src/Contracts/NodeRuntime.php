<?php

namespace Forest\Sites\Contracts;

/**
 * Node.js runtime layout: existing majors (18–24) keep using the server's global Node in /usr/local/bin;
 * opt-in majors (Node 26+) run from a checksum-pinned, per-exact-version toolchain under
 * /opt/forest/toolchains/node/<version>/bin, so choosing Node 26 for one site never changes the server's default
 * executables. The toolchain carries an isolated npm/npx (12.2.3 for Node 26) and Corepack (0.37.0 for
 * project-pinned pnpm/yarn): Node 26 ships npm 11.21.3 and no Corepack.
 */
final class NodeRuntime
{
    /** Agent protocol feature for the isolated toolchain and provision.apply node pins. */
    public const FEATURE = 'runtime.node26';

    /** Per-version toolchain root (host path). */
    public const ROOT = '/opt/forest/toolchains/node';

    /** PATH base of existing (unconfigured) Node sites. */
    public const DEFAULT_PATH = '/usr/local/bin:/usr/bin:/bin';

    /**
     * @return array<string, string> major => exact version
     */
    public static function versions(): array
    {
        return (array) config('servers.node_versions', []);
    }

    public static function exactVersion(?string $major): ?string
    {
        $major = trim((string) $major);

        if ($major === '') {
            return null;
        }

        $exact = self::versions()[$major] ?? null;

        return is_string($exact) && preg_match('/^\d+\.\d+\.\d+$/', $exact) === 1 ? $exact : null;
    }

    /**
     * @return array<string, string>
     */
    public static function toolchain(?string $major): array
    {
        $major = trim((string) $major);

        if ($major === '') {
            return [];
        }

        $all = (array) config('servers.node_toolchains', []);
        $toolchain = $all[$major] ?? [];

        return is_array($toolchain) ? array_map(fn ($value) => is_string($value) ? trim($value) : '', $toolchain) : [];
    }

    public static function isIsolated(?string $major): bool
    {
        $toolchain = self::toolchain($major);

        return self::exactVersion($major) !== null
            && ($toolchain['npm_version'] ?? '') !== ''
            && ($toolchain['corepack_version'] ?? '') !== '';
    }

    public static function requiredFeature(?string $major): ?string
    {
        return self::isIsolated($major) ? self::FEATURE : null;
    }

    /**
     * Configured opt-in Node majors (currently Node 26) that need the isolated toolchain.
     *
     * @return list<string>
     */
    public static function isolatedMajors(): array
    {
        $majors = [];

        foreach (array_keys(self::versions()) as $major) {
            if (self::isIsolated((string) $major)) {
                $majors[] = (string) $major;
            }
        }

        return $majors;
    }

    /**
     * Node 26+ is a host runtime only for Node sites. PHP, static, Bun, Deno and Docker applications may carry
     * node_version 26 as a build-assets hint, but no host Node toolchain is provisioned for them.
     */
    public static function isHostRuntime(SiteRuntime $runtime, ?string $major): bool
    {
        return $runtime === SiteRuntime::Node && self::isIsolated($major);
    }

    public static function hostBinDir(SiteRuntime $runtime, ?string $major): ?string
    {
        if (! self::isHostRuntime($runtime, $major)) {
            return null;
        }

        return self::ROOT.'/'.self::exactVersion($major).'/bin';
    }

    public static function hostBinary(string $name, SiteRuntime $runtime, ?string $major): ?string
    {
        $dir = self::hostBinDir($runtime, $major);

        if ($dir === null || preg_match('/^[a-z0-9]+$/i', $name) !== 1) {
            return null;
        }

        return $dir.'/'.$name;
    }

    public static function hostPath(SiteRuntime $runtime, ?string $major, string $base = self::DEFAULT_PATH): string
    {
        $dir = self::hostBinDir($runtime, $major);

        return $dir === null ? $base : $dir.':'.$base;
    }

    /**
     * Extra environment selecting the isolated host toolchain; empty for non-Node runtimes and existing majors so
     * their behaviour is unchanged.
     *
     * @return array<string, string>
     */
    public static function hostProcessEnv(SiteRuntime $runtime, ?string $major): array
    {
        if (! self::isHostRuntime($runtime, $major)) {
            return [];
        }

        return [
            'PATH' => self::hostPath($runtime, $major),
            'FOREST_NODE_VERSION' => trim((string) $major),
            'COREPACK_ENABLE_DOWNLOAD_PROMPT' => '0',
            'COREPACK_DEFAULT_TO_LATEST' => '0',
        ];
    }

    public static function mirror(string $name): ?string
    {
        $mirror = trim((string) (((array) config('servers.mirrors', []))[$name] ?? ''));

        return $mirror === '' ? null : rtrim($mirror, '/');
    }

    public static function sha256(?string $major, ?string $arch): ?string
    {
        $exact = self::exactVersion($major);
        $normalized = self::normalizeArch($arch);

        if ($exact === null || $normalized === null) {
            return null;
        }

        $map = (array) (((array) config('servers.node_sha256_by_arch', []))[$exact] ?? []);
        $sum = $map[$normalized] ?? null;

        return is_string($sum) && preg_match('/^[a-f0-9]{64}$/i', $sum) === 1 ? strtolower($sum) : null;
    }

    /**
     * runtime.node.install payload for one opted-in major (never changes the global default: default=false).
     *
     * @return ?array<string, mixed>
     */
    public static function installPayload(?string $major, ?string $arch = null): ?array
    {
        if (! self::isIsolated($major)) {
            return null;
        }

        $payload = ['version' => self::exactVersion($major), 'default' => false];

        if (($mirror = self::mirror('node')) !== null) {
            $payload['mirror'] = $mirror;
        }

        if (($sha = self::sha256($major, $arch)) !== null) {
            $payload['sha256'] = $sha;
        }

        $payload += self::toolchainFields($major);

        if (($mirror = self::mirror('npm')) !== null) {
            $payload['npm_mirror'] = $mirror;
        }

        if (($mirror = self::mirror('corepack')) !== null) {
            $payload['corepack_mirror'] = $mirror;
        }

        return $payload;
    }

    /**
     * Toolchain entry for provision.apply runtimes.node.toolchains[<exact version>].
     *
     * @return array<string, string>
     */
    public static function provisionToolchain(?string $major): array
    {
        if (! self::isIsolated($major)) {
            return [];
        }

        $fields = self::toolchainFields($major);

        if (($mirror = self::mirror('npm')) !== null) {
            $fields['npm_mirror'] = $mirror;
        }

        if (($mirror = self::mirror('corepack')) !== null) {
            $fields['corepack_mirror'] = $mirror;
        }

        return $fields;
    }

    /**
     * Checksums per architecture for provision.apply runtimes.node.sha256[<exact version>].
     *
     * @return array<string, string>
     */
    public static function provisionSha256(?string $major): array
    {
        $exact = self::exactVersion($major);

        if ($exact === null || ! self::isIsolated($major)) {
            return [];
        }

        $out = [];

        foreach (['amd64', 'arm64'] as $arch) {
            if (($sum = self::sha256($major, $arch)) !== null) {
                $out[$arch] = $sum;
            }
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    private static function toolchainFields(?string $major): array
    {
        $out = [];

        foreach (['npm_version', 'npm_sha256', 'npm_integrity', 'corepack_version', 'corepack_sha256', 'corepack_integrity'] as $field) {
            if (($value = self::toolchain($major)[$field] ?? '') !== '') {
                $out[$field] = $value;
            }
        }

        return $out;
    }

    private static function normalizeArch(?string $arch): ?string
    {
        return match (strtolower(trim((string) $arch))) {
            'amd64', 'x86_64', 'x64' => 'amd64',
            'arm64', 'aarch64', 'armv8', 'armv8l' => 'arm64',
            default => null,
        };
    }
}
