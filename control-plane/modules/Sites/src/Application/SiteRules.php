<?php

namespace Forest\Sites\Application;

use Forest\Fleet\Contracts\AgentDirectory;
use Forest\Servers\Contracts\Data\ServerData;
use Forest\Servers\Contracts\FrankenPhpRuntime;
use Forest\Servers\Contracts\PhpRuntime;
use Forest\Servers\Contracts\ServerDirectory;
use Forest\Servers\Contracts\ServerStatus;
use Forest\Sites\Contracts\BuildMode;
use Forest\Sites\Contracts\Framework;
use Forest\Sites\Contracts\NodeRuntime;
use Forest\Sites\Contracts\SiteRuntime;
use Forest\Sites\Domain\Models\Site;
use Forest\Sites\Domain\Models\SiteTarget;
use Forest\SourceControl\Contracts\SourceControlGateway;
use Illuminate\Validation\ValidationException;

/**
 * Cross-module validation shared by the create / update actions.
 */
final class SiteRules
{
    public const DOCKER_ON_CONTROL_PLANE = 'Docker builds on the control-plane machine need a builder server; native builds run on the control plane\'s builder.';

    public function __construct(
        private readonly ServerDirectory $servers,
        private readonly AgentDirectory $agents,
        private readonly SourceControlGateway $sourceControl,
    ) {}

    /**
     * Servers must belong to the organization, host sites and support the runtime.
     *
     * @param  list<string>  $serverIds
     * @param  ?string  $leaderId  the site's leader (on-server builds run there); null: any of the servers may lead
     * @return list<ServerData>
     *
     * @throws ValidationException
     */
    public function targets(string $organizationId, array $serverIds, SiteRuntime $runtime, ?string $phpVersion, BuildMode $buildMode, string $field = 'server_ids', ?string $leaderId = null): array
    {
        if ($serverIds === []) {
            throw ValidationException::withMessages([$field => 'Pick at least one server.']);
        }

        $servers = [];

        foreach (array_values(array_unique($serverIds)) as $serverId) {
            $server = $this->servers->find($serverId);

            if (! $server || $server->organizationId !== $organizationId) {
                throw ValidationException::withMessages([$field => 'One of the selected servers does not exist.']);
            }

            if (! $server->type->hostsSites()) {
                throw ValidationException::withMessages([$field => "{$server->name} is a {$server->type->label()} and cannot host sites."]);
            }

            if ($server->status === ServerStatus::Deleting) {
                throw ValidationException::withMessages([$field => "{$server->name} is being deleted."]);
            }

            $this->runtimeSupported($server, $runtime, $phpVersion, $field);

            if ($buildMode === BuildMode::OnServer) {
                $memory = $this->agents->forServer($server->id)?->facts['memory_bytes'] ?? null;

                // The control plane's builder is native only (no Docker daemon in it): an image can't be built there.
                if ($runtime === SiteRuntime::Docker && $server->controlPlaneHost && ($leaderId === null || $leaderId === $server->id)) {
                    throw ValidationException::withMessages(['build_mode' => self::DOCKER_ON_CONTROL_PLANE]);
                }

                if (! is_numeric($memory) || (int) $memory < BuildMode::ON_SERVER_MIN_MEMORY_BYTES) {
                    throw ValidationException::withMessages(['build_mode' => "On-server builds need at least 2 GB of RAM; {$server->name} ".(is_numeric($memory) ? 'has '.round(((int) $memory) / 1024 ** 3, 1).' GB.' : 'has not reported its memory yet.')]);
                }
            }

            $servers[] = $server;
        }

        return $servers;
    }

    /**
     * The PHP version a site gets when the client sent none (the canvas Create picker): the newest version installed
     * on every given server, else the newest Forest supports.
     *
     * @param  list<string>  $serverIds
     */
    public function defaultPhpVersion(string $organizationId, array $serverIds): string
    {
        // Opt-in versions (8.6) are never implicit defaults: adding them must not change the default for existing or
        // new default sites. Only default-eligible versions take part in the "newest common installed" choice.
        $optIn = array_values(array_map('strval', (array) config('sites.php_versions_opt_in', [])));
        $supported = array_values(array_diff(array_map('strval', (array) config('sites.php_versions')), $optIn));
        $common = $supported;

        foreach ($serverIds as $serverId) {
            $server = $this->servers->find($serverId);
            if ($server !== null && $server->organizationId === $organizationId && $server->phpVersions !== []) {
                $common = array_values(array_intersect($common, $server->phpVersions));
            }
        }

        return (string) (end($common) ?: end($supported));
    }

    /**
     * Why the server's agent can't run the selected Node runtime (opt-in Node 26+), or null.
     *
     * @return ?array{message: string}
     */
    public function nodeProblem(ServerData $server, SiteRuntime $runtime, ?string $nodeVersion): ?array
    {
        if ($runtime !== SiteRuntime::Node || $nodeVersion === null || ! NodeRuntime::isIsolated($nodeVersion)) {
            return null;
        }

        $agent = $this->agents->forServer($server->id);

        if ($agent === null || ! $agent->supports(NodeRuntime::FEATURE)) {
            return ['message' => "Node.js {$nodeVersion} on {$server->name} needs a newer Forest agent; update it first."];
        }

        return null;
    }

    /**
     * @param  list<string>  $serverIds
     *
     * @throws ValidationException
     */
    public function nodeTargets(string $organizationId, array $serverIds, SiteRuntime $runtime, ?string $nodeVersion, string $field = 'server_ids'): void
    {
        if ($runtime !== SiteRuntime::Node || $nodeVersion === null || ! NodeRuntime::isIsolated($nodeVersion)) {
            return;
        }

        foreach (array_values(array_unique($serverIds)) as $serverId) {
            $server = $this->servers->find($serverId);

            if ($server !== null && $server->organizationId === $organizationId && ($problem = $this->nodeProblem($server, $runtime, $nodeVersion)) !== null) {
                throw ValidationException::withMessages([$field => $problem['message']]);
            }
        }
    }

    public function runtimeSupported(ServerData $server, SiteRuntime $runtime, ?string $phpVersion, string $field = 'server_ids'): void
    {
        $problem = $this->runtimeProblem($server, $runtime, $phpVersion);

        if ($problem !== null) {
            throw ValidationException::withMessages([$field => $problem['message']]);
        }
    }

    /**
     * Why the server can't run the runtime (config as code reports it at validation), or null.
     *
     * @return ?array{field: 'php'|'runtime', message: string}
     */
    public function runtimeProblem(ServerData $server, SiteRuntime $runtime, ?string $phpVersion): ?array
    {
        if ($runtime->isPhp() && $server->phpRuntime !== null && $phpVersion !== null && PhpRuntime::isOptIn($phpVersion)) {
            $agent = $this->agents->forServer($server->id);

            if (! PhpRuntime::agentSupports($agent, $phpVersion)) {
                return ['field' => 'php', 'message' => "The Forest agent on {$server->name} does not support PHP {$phpVersion} yet; update the agent first."];
            }

            $facts = PhpRuntime::facts($agent);

            if (! PhpRuntime::packagesAvailable($facts, $phpVersion)) {
                return ['field' => 'php', 'message' => "PHP {$phpVersion} packages are not available on {$server->name}."];
            }

            if ($runtime === SiteRuntime::PhpFpm && $server->phpRuntime === 'frankenphp') {
                return ['field' => 'runtime', 'message' => "PHP {$phpVersion} FPM is not available on {$server->name}: it uses FrankenPHP and installs opt-in PHP {$phpVersion} without FPM. Use the FrankenPHP runtime or an FPM server."];
            }

            if ($runtime === SiteRuntime::FrankenPhp && ! PhpRuntime::versionedFrankenPhpAvailable($facts, $phpVersion)) {
                return ['field' => 'php', 'message' => "PHP {$phpVersion} is not available with FrankenPHP on {$server->name}: the versioned FrankenPHP executable is missing."];
            }
        }

        if ($runtime->isPhp() && $server->phpRuntime !== null && $phpVersion !== null && ! in_array($phpVersion, $server->phpVersions, true)
            && ($runtime !== SiteRuntime::FrankenPhp || $server->phpRuntime === 'frankenphp')) {
            return ['field' => 'php', 'message' => "PHP {$phpVersion} is not installed on {$server->name} (install it in Servers → {$server->name} → PHP)."];
        }

        $error = match (true) {
            $runtime->isPhp() && $server->phpRuntime === null => "{$server->name} does not run PHP (add it: forest servers stack {$server->name} --php 8.4).",
            $runtime === SiteRuntime::FrankenPhp && $server->phpRuntime !== 'frankenphp' => "{$server->name} does not run FrankenPHP; use the PHP-FPM runtime.",
            $runtime->usesDocker() && ! $server->docker => "Docker is not installed on {$server->name}.",
            $runtime->isFunction() && ! ($this->agents->forServer($server->id)?->supports('fn.v1') ?? false) => "The Forest agent on {$server->name} is too old for functions; update it first.",
            default => null,
        };

        return $error !== null ? ['field' => 'runtime', 'message' => $error] : null;
    }

    /**
     * @throws ValidationException
     */
    public function runtimeAndFramework(Framework $framework, SiteRuntime $runtime, BuildMode $buildMode): void
    {
        if ($framework->isPhp() !== $runtime->isPhp() && $framework !== Framework::Static && $runtime !== SiteRuntime::Docker) {
            throw ValidationException::withMessages(['runtime' => "{$framework->label()} sites cannot use the {$runtime->label()} runtime."]);
        }

        if (! in_array($buildMode, $runtime->buildModes(), true)) {
            throw ValidationException::withMessages(['build_mode' => "{$runtime->label()} sites cannot use {$buildMode->label()} builds."]);
        }
    }

    /**
     * @throws ValidationException
     */
    public function connection(string $organizationId, ?string $connectionId): void
    {
        if ($connectionId === null) {
            return;
        }

        if ($this->sourceControl->connection($connectionId)?->organizationId !== $organizationId) {
            throw ValidationException::withMessages(['source_connection_id' => 'Unknown source control connection.']);
        }
    }

    /**
     * Whether a PHP site needs a dedicated FrankenPHP process instead of the shared edge interpreter.
     */
    public function requiresDedicatedFrankenPhp(SiteRuntime $runtime, ?string $phpVersion): bool
    {
        return FrankenPhpRuntime::requiresDedicatedProcess($runtime->value, $phpVersion);
    }

    /**
     * A free local port for the app on all given servers.
     *
     * @param  list<string>  $serverIds
     * @param  list<int>  $alsoTaken  ports reserved by the caller (e.g. earlier public services of the same site)
     */
    public function freePort(array $serverIds, ?string $exceptSiteId = null, array $alsoTaken = [], string $range = 'app_port_range', string $field = 'app_port'): int
    {
        $used = [...$this->portsInUse($serverIds, $exceptSiteId), ...$alsoTaken];
        $default = $range === 'php_port_range' ? [7000, 7999] : [3000, 3999];
        [$from, $to] = array_map('intval', (array) config('sites.'.$range, $default));

        for ($port = $from; $port <= $to; $port++) {
            if (! in_array($port, $used, true)) {
                return $port;
            }
        }

        throw ValidationException::withMessages([$field => $range === 'php_port_range'
            ? 'No free dedicated PHP port left on the selected servers.'
            : 'No free application port left on the selected servers.']);
    }

    /**
     * A free loopback port for a site's dedicated FrankenPHP process.
     */
    public function freePhpPort(array $serverIds, ?string $exceptSiteId = null): int
    {
        return $this->freePort($serverIds, $exceptSiteId, [], 'php_port_range', 'php_port');
    }

    /**
     * @param  list<string>  $serverIds
     *
     * @throws ValidationException
     */
    public function portAvailable(int $port, array $serverIds, ?string $exceptSiteId = null, string $field = 'app_port'): void
    {
        if (in_array($port, $this->portsInUse($serverIds, $exceptSiteId), true)) {
            throw ValidationException::withMessages([$field => "Port {$port} is already used by another site on these servers."]);
        }
    }

    /**
     * Loopback ports used by sites on the servers: app ports, compose public service ports and the
     * ports of Octane-enabled sites (server + admin/RPC port).
     *
     * @param  list<string>  $serverIds
     * @return list<int>
     */
    public function portsInUse(array $serverIds, ?string $exceptSiteId = null): array
    {
        $sites = Site::query()
            ->when($exceptSiteId, fn ($q, $id) => $q->whereKeyNot($id))
            ->whereIn('id', SiteTarget::query()->select('site_id')->whereIn('server_id', $serverIds))
            ->get(['id', 'app_port', 'php_port', 'public_services', 'laravel']);

        $ports = [];

        foreach ($sites as $site) {
            if ($site->app_port !== null) {
                $ports[] = (int) $site->app_port;
            }

            if ($site->php_port !== null) {
                $ports[] = (int) $site->php_port;
            }

            foreach ((array) $site->public_services as $public) {
                if (is_array($public) && isset($public['host_port'])) {
                    $ports[] = (int) $public['host_port'];
                }
            }

            if ($site->laravel->servesOctane()) {
                $ports[] = (int) $site->laravel->octanePort;
                $ports[] = (int) $site->laravel->octaneAuxPort();
            }
        }

        return array_values(array_unique($ports));
    }
}
