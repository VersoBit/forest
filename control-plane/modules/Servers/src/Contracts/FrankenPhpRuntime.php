<?php

namespace Forest\Servers\Contracts;

/**
 * Versioned FrankenPHP executables for opt-in embedded PHP releases, separate from the shared edge binary.
 *
 * The shared edge keeps running /usr/local/bin/frankenphp (managed default release 1.13.6, embedded PHP 8.5; also the
 * rollback binary). Opt-in PHP releases such as 8.6 get a pinned, versioned executable under
 * /opt/forest/frankenphp/<version>/frankenphp used by a dedicated process and by Octane, never replacing the edge.
 */
final class FrankenPhpRuntime
{
    public const EDGE_BINARY = '/usr/local/bin/frankenphp';

    public const VERSIONED_ROOT = '/opt/forest/frankenphp';

    public const INI_ROOT = '/etc/forest/frankenphp';

    /**
     * @return ?array{version: string, sha256_by_arch?: array<string, string>}
     */
    public static function versioned(string $phpVersion): ?array
    {
        $configured = (array) config('servers.frankenphp.versioned', []);
        $entry = $configured[$phpVersion] ?? null;

        return is_array($entry) && is_string($entry['version'] ?? null) ? $entry : null;
    }

    public static function requiresDedicatedProcess(string $runtime, ?string $phpVersion): bool
    {
        return $runtime === 'frankenphp' && $phpVersion !== null
            && (PhpRuntime::isOptIn($phpVersion) || self::versioned($phpVersion) !== null);
    }

    public static function versionedBinary(string $phpVersion): ?string
    {
        $entry = self::versioned($phpVersion);

        return $entry !== null ? self::VERSIONED_ROOT.'/'.ltrim((string) $entry['version'], 'vV').'/frankenphp' : null;
    }

    public static function versionedDir(string $phpVersion): ?string
    {
        $entry = self::versioned($phpVersion);

        return $entry !== null ? self::VERSIONED_ROOT.'/'.ltrim((string) $entry['version'], 'vV') : null;
    }

    public static function phpIniDir(string $phpVersion): ?string
    {
        return self::versioned($phpVersion) !== null ? self::INI_ROOT.'/'.$phpVersion : null;
    }

    /**
     * The runtime.frankenphp.configure / provision.apply descriptor for a versioned executable.
     *
     * @return ?array{version: string, sha256?: string, mirror?: string}
     */
    public static function descriptor(string $phpVersion, ?string $arch): ?array
    {
        $entry = self::versioned($phpVersion);

        if ($entry === null) {
            return null;
        }

        $descriptor = ['version' => (string) $entry['version']];
        $sum = self::sha256($entry, $arch);

        if ($sum !== null) {
            $descriptor['sha256'] = $sum;
        }

        $mirror = trim((string) config('servers.mirrors.frankenphp', ''));

        if ($mirror !== '') {
            $descriptor['mirror'] = rtrim($mirror, '/');
        }

        return $descriptor;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    public static function sha256(array $entry, ?string $arch): ?string
    {
        $arch = match (strtolower(trim((string) $arch))) {
            'amd64', 'x86_64', 'x64' => 'amd64',
            'arm64', 'aarch64', 'armv8', 'armv8l' => 'arm64',
            default => null,
        };

        if ($arch === null) {
            return null;
        }

        $sum = ((array) ($entry['sha256_by_arch'] ?? []))[$arch] ?? null;

        return is_string($sum) && $sum !== '' ? strtolower($sum) : null;
    }
}
