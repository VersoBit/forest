<?php

namespace Forest\Servers\Infrastructure;

use Forest\Servers\Contracts\FrankenPhpRuntime;
use Forest\Servers\Contracts\PhpRuntime;
use Forest\Servers\Contracts\ServerType;
use Forest\Servers\Domain\Enums\PhpVersionStatus;
use Forest\Servers\Domain\MachineCheck\ComponentDecision;
use Forest\Servers\Domain\MachineCheck\Decision;
use Forest\Servers\Domain\MachineCheck\MachineCheck;
use Forest\Servers\Domain\Models\Server;
use Forest\Servers\Domain\Stack\Stack;
use Forest\Sites\Contracts\NodeRuntime;
use Illuminate\Support\Str;

/**
 * Builds the full desired state for `provision.apply`
 * (contracts/agent-protocol/commands/provision.apply.schema.json) from a server's type and stack.
 *
 * Every server gets Docker Engine (servers.docker.min_version or newer, from Docker's apt repository: the agent's
 * docker step, not `apt`) and its service, with `live-restore` on, so restarting or upgrading the daemon leaves
 * database containers running. Databases are containers (the Databases module), never packages.
 *
 * With a machine check (agents with provision.v2) the plan follows its decisions: adopted and blocked components
 * install nothing (an adopted engine keeps its service entry), completed ones install only their missing packages, an
 * adopted swap / hostname / SSH is left out, and `components` tells the agent what was adopted.
 */
final class ProvisioningPlanBuilder
{
    /**
     * @param  array<string, mixed>  $config  the `servers` config array
     */
    public function __construct(private readonly array $config) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Server $server, ?MachineCheck $check = null): array
    {
        $stack = $server->stack;
        $type = $server->type;
        $phpVersions = $server->desiredPhpVersions() ?: $stack->phpVersions;
        // Never plan a version the OS cannot install (PhpVersionsForOs has already fitted the server's records);
        // versions already on the host stay.
        $installed = $server->phpVersions()->where('status', PhpVersionStatus::Installed)->pluck('version')->map(fn ($v) => (string) $v)->all();
        $phpVersions = array_values(array_filter($phpVersions, fn (string $v) => in_array($v, $server->installablePhpVersions(), true) || in_array($v, $installed, true)));
        $defaultPhp = $server->phpVersions()->where('is_default', true)->value('version') ?? $stack->phpDefault;

        if ($stack->phpRuntime !== null && $phpVersions !== []) {
            [$phpVersions, $defaultPhp] = $this->phpDefaultFor($server, $stack, $phpVersions, $defaultPhp);
        }

        [$packages, $services] = $this->packagesAndServices($check);

        if ($stack->node !== null && NodeRuntime::isIsolated($stack->node) && ! in_array('libatomic1', $packages, true)) {
            $packages[] = 'libatomic1';
            sort($packages);
        }

        $plan = [
            'hostname' => $this->hostname($server->name),
            'timezone' => $server->timezone ?: 'UTC',
            'swap_mb' => $this->swapMb($server->memory_bytes),
            'apt' => ['packages' => $packages],
            'users' => [$this->unixUser()],
            'runtimes' => $this->runtimes($type, $stack, $phpVersions, $defaultPhp, $server),
            'services' => $services,
            'docker' => $this->docker($check),
            'unattended_upgrades' => ['enabled' => true, 'auto_reboot' => false, 'reboot_time' => '04:00'],
            'ssh' => ['port' => $server->ssh_port, 'permit_root_login' => 'prohibit-password', 'password_authentication' => false],
        ];

        if ($check !== null) {
            if ($this->decided($check, 'swap', Decision::Adopt, Decision::Skip)) {
                unset($plan['swap_mb']);
            }

            if ($this->decided($check, 'hostname', Decision::Adopt)) {
                unset($plan['hostname']);
            }

            // Only the control plane's machine adopts SSH: its sshd stays as the operator set it up.
            if ($this->decided($check, 'ssh', Decision::Adopt)) {
                unset($plan['ssh']);
            }

            $plan['components'] = $this->components($check);
        }

        if ($plan['runtimes'] === []) {
            unset($plan['runtimes']);
        }

        if ($plan['services'] === []) {
            unset($plan['services']);
        }

        return $plan;
    }

    /**
     * RFC 1123 hostname derived from the server name.
     */
    public function hostname(string $name): string
    {
        $hostname = trim((string) preg_replace('/-+/', '-', (string) preg_replace('/[^a-z0-9-]/', '-', Str::lower(Str::ascii($name)))), '-');
        $hostname = substr($hostname, 0, 63);

        return trim($hostname, '-') ?: 'forest-server';
    }

    public function swapMb(?int $memoryBytes): int
    {
        if ($memoryBytes === null) {
            return 2048;
        }

        foreach ($this->config['swap'] ?? [] as [$below, $megabytes]) {
            if ($memoryBytes < $below) {
                return (int) $megabytes;
            }
        }

        return 0;
    }

    /**
     * @return array{0: list<string>, 1: list<array{name: string, enabled: bool, state: string}>}
     */
    private function packagesAndServices(?MachineCheck $check): array
    {
        $packages = (array) ($this->config['base_packages'] ?? []);
        $services = [['name' => 'fail2ban', 'enabled' => true, 'state' => 'started']];

        // Docker's packages come from its own repository (the agent's docker step); apt only completes a kept family.
        [$install, $service] = $this->decidedPackages($check?->for('docker'), [], $this->config['docker']['service']);
        $packages = [...$packages, ...$install];

        if ($service !== null) {
            $services[] = ['name' => $service, 'enabled' => true, 'state' => 'started'];
        }

        $packages = array_values(array_unique($packages));
        sort($packages);

        return [$packages, $services];
    }

    /**
     * provision.apply `docker`: live-restore, and the Docker Engine version to reach (none when the machine check
     * adopted or blocked the machine's Docker).
     *
     * @return array{live_restore: bool, min_version?: string}
     */
    private function docker(?MachineCheck $check): array
    {
        $decision = $check?->for('docker')?->decision;

        return in_array($decision, [Decision::Adopt, Decision::Block, Decision::Skip], true)
            ? ['live_restore' => true]
            : ['live_restore' => true, 'min_version' => (string) ($this->config['docker']['min_version'] ?? '28')];
    }

    /**
     * Packages to install and the service to run for a component after its machine-check decision (none: as before).
     *
     * @param  list<string>  $packages
     * @return array{0: list<string>, 1: ?string}
     */
    private function decidedPackages(?ComponentDecision $decision, array $packages, string $service): array
    {
        return match ($decision?->decision) {
            null, Decision::Install => [$packages, $service],
            Decision::Adopt => [[], $decision->service ?? $service],
            Decision::Complete => [$decision->install, $decision->service ?? $service],
            Decision::Block, Decision::Skip => [[], null],
        };
    }

    private function decided(MachineCheck $check, string $component, Decision ...$decisions): bool
    {
        return in_array($check->for($component)?->decision, $decisions, true);
    }

    /**
     * provision.apply `components`: the decision per component, with the packages an adopted one is made of (verified,
     * never installed) or a completed one adds.
     *
     * @return list<array<string, mixed>>
     */
    private function components(MachineCheck $check): array
    {
        $components = [];

        foreach ($check->components as $decision) {
            if (! in_array($decision->decision, [Decision::Install, Decision::Adopt, Decision::Complete], true)) {
                continue;
            }

            $packages = match ($decision->decision) {
                Decision::Adopt => $decision->keep,
                Decision::Complete => $decision->install,
                default => [],
            };

            $components[] = array_filter([
                'name' => $decision->component,
                'decision' => $decision->decision->value,
                'packages' => array_values(array_unique($packages)) ?: null,
                'service' => $decision->service,
            ], fn ($value) => $value !== null);
        }

        return $components;
    }

    /**
     * @return array<string, mixed>
     */
    private function unixUser(): array
    {
        $user = (string) ($this->config['unix_user'] ?? 'forest');
        // Never docker: membership is root on the server (the socket reaches every container and its secrets). Only the
        // agent, as root, drives Docker; the agent also takes the user out of docker where an earlier build put it.
        $groups = ['www-data'];

        return [
            'name' => $user,
            'shell' => '/bin/bash',
            'home' => "/home/{$user}",
            'groups' => $groups,
            'sudo' => 'none',
        ];
    }

    /**
     * @param  list<string>  $phpVersions
     * @return array<string, mixed>
     */
    private function runtimes(ServerType $type, Stack $stack, array $phpVersions, ?string $defaultPhp, Server $server): array
    {
        $runtimes = [];
        $arch = $server->arch;

        if ($stack->phpRuntime !== null && $phpVersions !== []) {
            sort($phpVersions);

            $runtimes['php'] = [
                'versions' => array_values($phpVersions),
                'default' => $defaultPhp,
                'extensions' => array_values((array) ($this->config['php_extensions'] ?? [])),
                'fpm' => $stack->phpRuntime === 'fpm',
            ];

            if ($stack->phpRuntime === 'frankenphp') {
                $franken = (array) ($this->config['frankenphp'] ?? []);
                $version = (string) ($franken['version'] ?? '');
                $runtimes['frankenphp'] = array_filter([
                    'version' => $version,
                    'sha256' => $this->frankenphpSha256($franken, $version, $arch),
                    'mirror' => $this->mirror('frankenphp'),
                ]);
                if (($versioned = $this->frankenphpVersioned($server, $phpVersions)) !== []) {
                    $runtimes['frankenphp']['versioned'] = $versioned;
                }
            }
        }

        if ($stack->node !== null) {
            $version = (string) $this->config['node_versions'][$stack->node];
            $node = array_filter(['versions' => [$version], 'default' => $version, 'mirror' => $this->mirror('node')]);

            if (NodeRuntime::isIsolated($stack->node)) {
                if (($sha = NodeRuntime::provisionSha256($stack->node)) !== []) {
                    $node['sha256'] = [$version => $sha];
                }

                if (($toolchain = NodeRuntime::provisionToolchain($stack->node)) !== []) {
                    $node['toolchains'] = [$version => $toolchain];
                }
            }

            $runtimes['node'] = $node;
        }

        // FrankenPHP embeds Caddy; standalone Caddy fronts PHP-FPM sites and load balancers.
        if ($type->servesHttp()) {
            $runtimes['caddy'] = ['enabled' => $stack->phpRuntime !== 'frankenphp'];
        }

        return $runtimes;
    }

    /**
     * Resolve the PHP default without ever falling back implicitly to an opt-in version (PHP 8.6). A fresh OS
     * fallback uses a non-opt-in installable version (PHP 8.5) instead; explicit opt-in defaults remain allowed.
     *
     * @param  list<string>  $phpVersions
     * @return array{0: list<string>, 1: ?string}
     */
    private function phpDefaultFor(Server $server, Stack $stack, array $phpVersions, ?string $defaultPhp): array
    {
        $explicit = $stack->phpDefault;

        if ($defaultPhp !== null && in_array($defaultPhp, $phpVersions, true)
            && (! PhpRuntime::isOptIn($defaultPhp) || ($explicit === $defaultPhp && PhpRuntime::isOptIn($explicit)))) {
            return [$phpVersions, $defaultPhp];
        }

        $nonOptIn = array_values(array_filter($phpVersions, fn ($v) => ! PhpRuntime::isOptIn((string) $v)));

        if ($nonOptIn !== []) {
            usort($nonOptIn, 'version_compare');

            return [$phpVersions, (string) end($nonOptIn)];
        }

        if ($explicit !== null && PhpRuntime::isOptIn($explicit) && in_array($explicit, $phpVersions, true)) {
            return [$phpVersions, $explicit];
        }

        $fallbackPool = array_values(array_filter($server->installablePhpVersions(), fn ($v) => ! PhpRuntime::isOptIn((string) $v)));

        if ($fallbackPool !== []) {
            usort($fallbackPool, 'version_compare');
            $fallback = (string) end($fallbackPool);

            if (! in_array($fallback, $phpVersions, true)) {
                $phpVersions[] = $fallback;
                usort($phpVersions, 'version_compare');
            }

            return [$phpVersions, $fallback];
        }

        return [[], null];
    }

    /**
     * Versioned, isolated FrankenPHP executables for opt-in embedded PHP releases among the server's PHP versions.
     *
     * @param  list<string>  $phpVersions
     * @return list<array<string, mixed>>
     */
    private function frankenphpVersioned(Server $server, array $phpVersions): array
    {
        $out = [];

        foreach ($phpVersions as $phpVersion) {
            $descriptor = FrankenPhpRuntime::descriptor((string) $phpVersion, $server->arch);

            if ($descriptor === null) {
                continue;
            }

            $ini = $server->phpVersions()->where('version', $phpVersion)->first()?->ini;
            $entry = ['php_version' => (string) $phpVersion] + $descriptor;

            if (is_array($ini) && $ini !== []) {
                $entry['ini'] = $ini;
            }

            $out[] = $entry;
        }

        return $out;
    }

    /**
     * Checksum the agent must verify for this server's architecture. An explicit override always wins; otherwise the
     * verified checksums of the configured release apply only to that release. An unknown architecture yields no
     * checksum here: the agent resolves the managed release from its own architecture and refuses unverified downloads.
     *
     * @param  array<string, mixed>  $franken
     */
    private function frankenphpSha256(array $franken, string $version, ?string $arch): ?string
    {
        $explicit = strtolower(trim((string) ($franken['sha256'] ?? '')));

        if ($explicit !== '') {
            return $explicit;
        }

        $arch = $this->normalizeArch($arch);

        if ($arch === null) {
            return null;
        }

        $version = ltrim($version, 'vV');
        $byArch = (array) (($franken['sha256_by_arch'] ?? [])[$version] ?? []);
        $sum = $byArch[$arch] ?? null;

        return is_string($sum) && $sum !== '' ? strtolower($sum) : null;
    }

    private function normalizeArch(?string $arch): ?string
    {
        return match (strtolower(trim((string) $arch))) {
            'amd64', 'x86_64', 'x64' => 'amd64',
            'arm64', 'aarch64', 'armv8', 'armv8l' => 'arm64',
            default => null,
        };
    }

    private function mirror(string $runtime): ?string
    {
        $mirror = trim((string) ($this->config['mirrors'][$runtime] ?? ''));

        return $mirror === '' ? null : rtrim($mirror, '/');
    }
}
