<?php

namespace Forest\Servers\Contracts;

use Forest\Fleet\Contracts\Data\AgentInfo;

/**
 * Opt-in PHP version capability gates. PHP 8.6 is never an implicit default: selecting or installing it requires a
 * capable agent (feature runtime.php86), available packages (reported facts or a source the agent can configure) and,
 * for FrankenPHP, the versioned embedded-PHP executable in the agent's facts.
 */
final class PhpRuntime
{
    public const FEATURE = 'runtime.php86';

    public const PHP86 = '8.6';

    /**
     * @return list<string>
     */
    public static function optInVersions(): array
    {
        return array_values(array_map('strval', (array) config('servers.php_versions_opt_in', [])));
    }

    public static function isOptIn(string $version): bool
    {
        return in_array($version, self::optInVersions(), true);
    }

    public static function agentSupports(?AgentInfo $agent, string $version): bool
    {
        return ! self::isOptIn($version) || ($agent?->supports(self::FEATURE) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public static function facts(?AgentInfo $agent): array
    {
        return is_array($agent?->facts) ? $agent->facts : [];
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    public static function factsKnown(array $facts): bool
    {
        return array_key_exists('php_available', $facts) || isset($facts['runtimes']['php']);
    }

    /**
     * OS-offered versions, narrowed for opt-in releases by the agent's capability and package availability.
     *
     * @param  list<string>  $versions
     * @return list<string>
     */
    public static function installable(array $versions, string $os, ?string $arch, ?AgentInfo $agent): array
    {
        $facts = self::facts($agent);
        $preparable = self::preparable($os, $arch);

        return array_values(array_filter($versions, function (string $version) use ($agent, $facts, $preparable): bool {
            if (! self::isOptIn($version)) {
                return true;
            }

            if (! self::agentSupports($agent, $version)) {
                return false;
            }

            return $preparable || self::packagesAvailable($facts, $version);
        }));
    }

    /**
     * Whether the agent reports the PHP minor as installed (host CLI) or installable from configured apt sources.
     *
     * @param  array<string, mixed>  $facts
     */
    public static function packagesAvailable(array $facts, string $version): bool
    {
        $available = array_map('strval', (array) ($facts['php_available'] ?? []));
        $installed = array_map('strval', (array) ($facts['runtimes']['php'] ?? []));

        return in_array($version, $available, true) || in_array($version, $installed, true);
    }

    /**
     * Whether the agent can prepare an apt source for an opt-in version on this OS/architecture (Sury on Ubuntu 26.04,
     * ppa:ondrej/php on other Ubuntu releases). The agent still verifies the actual package candidates and fails closed.
     */
    public static function preparable(string $os, ?string $arch): bool
    {
        $os = strtolower(trim($os));

        if (! str_starts_with($os, 'ubuntu ')) {
            return false;
        }

        if ($os === 'ubuntu 26.04') {
            return in_array(strtolower(trim((string) $arch)), ['', 'amd64', 'x86_64', 'x64', 'arm64', 'aarch64', 'armv8', 'armv8l'], true);
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    public static function versionedFrankenPhpAvailable(array $facts, string $version): bool
    {
        $expected = FrankenPhpRuntime::versioned($version);
        $expectedBinary = FrankenPhpRuntime::versionedBinary($version);

        if ($expected === null || $expectedBinary === null || ! str_starts_with($expectedBinary, '/')) {
            return false;
        }

        $expectedVersion = ltrim((string) $expected['version'], 'vV');

        foreach ((array) ($facts['frankenphp']['versioned'] ?? []) as $binary) {
            if (! is_array($binary)) {
                continue;
            }

            $path = $binary['binary'] ?? null;
            $entryVersion = $binary['version'] ?? null;
            $phpVersion = $binary['php_version'] ?? null;

            if (! is_string($path) || ! is_string($entryVersion) || ! is_string($phpVersion)) {
                continue;
            }

            if ($path === $expectedBinary && ltrim($entryVersion, 'vV') === $expectedVersion && self::minorMatches($phpVersion, $version)) {
                return true;
            }
        }

        return false;
    }

    public static function minorMatches(string $full, string $minor): bool
    {
        return $full === $minor || str_starts_with($full, $minor.'.');
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    public static function embeddedFrankenPhp(?array $facts): ?string
    {
        $php = $facts['frankenphp']['php_version'] ?? null;

        return is_string($php) && $php !== '' ? $php : null;
    }
}
