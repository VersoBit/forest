<?php

namespace Forest\Sites\Http\Controllers;

use Forest\Fleet\Contracts\AgentDirectory;
use Forest\Projects\Contracts\ProjectDirectory;
use Forest\Projects\Contracts\ServiceKind;
use Forest\Servers\Contracts\Data\ServerData;
use Forest\Servers\Contracts\ServerDirectory;
use Forest\Sites\Contracts\BuildMode;
use Forest\Sites\Contracts\Framework;
use Forest\Sites\Contracts\SiteRuntime;
use Forest\Sites\Contracts\TargetStatus;
use Forest\Sites\Domain\Models\Site;
use Forest\Sites\Domain\Models\SiteTarget;
use Forest\Sites\Domain\Presets\Preset;
use Forest\Sites\Infrastructure\EloquentSiteHeaders;
use Forest\SourceControl\Contracts\Data\ConnectionData;
use Forest\SourceControl\Contracts\SourceControlGateway;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

trait PresentsSites
{
    /** A fetch() from the canvas service panel (JSON), as opposed to a browser / Inertia visit. */
    protected function wantsPanelJson(Request $request): bool
    {
        return $request->wantsJson() && $request->header('X-Inertia') === null;
    }

    /**
     * Legacy site pages (/sites/{id}/…) open the site's canvas service panel on the matching tab
     * (UI_DESIGN §3 legacy redirects); sites outside every project land on the projects list.
     */
    protected function toPanel(Site $site, ?string $tab = null, ?string $anchor = null): RedirectResponse
    {
        $url = app(ProjectDirectory::class)->serviceUrl(ServiceKind::Site, $site->id, $tab);

        return redirect($url !== null ? $url.($anchor !== null ? "/{$anchor}" : '') : '/projects');
    }

    /**
     * @return array<string, mixed>
     */
    protected function header(Site $site): array
    {
        return app(EloquentSiteHeaders::class)->forSite($site);
    }

    protected function status(Site $site): string
    {
        $statuses = $site->targets->map(fn (SiteTarget $target) => $target->status);

        return match (true) {
            $statuses->isEmpty() => 'no_servers',
            $statuses->contains(TargetStatus::Failed) => 'failed',
            $statuses->contains(fn (TargetStatus $status) => in_array($status, [TargetStatus::Pending, TargetStatus::Provisioning], true)) => 'provisioning',
            default => 'ready',
        };
    }

    /**
     * @param  array<string, ServerData>  $servers
     * @return list<array<string, mixed>>
     */
    protected function targets(Site $site, array $servers): array
    {
        return $site->targets->map(fn (SiteTarget $target) => [
            'id' => $target->id,
            'server_id' => $target->server_id,
            'server_name' => $servers[$target->server_id]->name ?? 'deleted server',
            'server_ip' => $servers[$target->server_id]->ipv4 ?? null,
            'role' => $target->role->value,
            'status' => $target->status->value,
            'status_message' => $target->status_message,
            'command_id' => $target->command_id,
        ])->values()->all();
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, ServerData>
     */
    protected function serversById(ServerDirectory $directory, array $ids): array
    {
        $servers = [];

        foreach (array_unique($ids) as $id) {
            if ($server = $directory->find($id)) {
                $servers[$id] = $server;
            }
        }

        return $servers;
    }

    /**
     * Options for the create wizard and the settings page.
     *
     * @return array<string, mixed>
     */
    protected function options(string $organizationId, ServerDirectory $servers, AgentDirectory $agents, SourceControlGateway $sourceControl): array
    {
        $candidates = array_values(array_filter($servers->forOrganization($organizationId), fn (ServerData $server) => $server->type->hostsSites()));
        $facts = $agents->forServers(array_map(fn (ServerData $server) => $server->id, $candidates));

        return [
            'frameworks' => array_map(function (Framework $framework) {
                $preset = Preset::for($framework);

                return [
                    'value' => $framework->value,
                    'label' => $framework->label(),
                    'runtimes' => array_map(fn (SiteRuntime $runtime) => $runtime->value, $preset->runtimes),
                    'web_directory' => $preset->webDirectory,
                    'is_php' => $framework->isPhp(),
                    'is_laravel' => $framework->isLaravel(),
                ];
            }, Framework::cases()),
            'runtimes' => array_map(fn (SiteRuntime $runtime) => [
                'value' => $runtime->value,
                'label' => $runtime->label(),
                'is_php' => $runtime->isPhp(),
                'proxies' => $runtime->proxiesToPort(),
                'container' => $runtime->isContainer(),
                'function' => $runtime->isFunction(),
                'build_modes' => array_map(fn (BuildMode $mode) => $mode->value, $runtime->buildModes()),
            ], SiteRuntime::cases()),
            'build_modes' => array_map(fn (BuildMode $mode) => ['value' => $mode->value, 'label' => $mode->label()], BuildMode::cases()),
            'servers' => array_map(fn (ServerData $server) => [
                'id' => $server->id,
                'name' => $server->name,
                'type' => $server->type->value,
                'type_label' => $server->type->label(),
                'status' => $server->status->value,
                'ipv4' => $server->ipv4,
                'php_runtime' => $server->phpRuntime,
                'php_versions' => $server->phpVersions,
                'default_php' => $server->defaultPhpVersion,
                'docker' => $server->docker,
                // The agent runs the function gateway (Functions).
                'functions' => $server->docker && isset($facts[$server->id]) && $facts[$server->id]->supports('fn.v1'),
                'memory_bytes' => is_numeric($facts[$server->id]->facts['memory_bytes'] ?? null) ? (int) $facts[$server->id]->facts['memory_bytes'] : null,
            ], $candidates),
            'connections' => array_map(fn (ConnectionData $connection) => [
                'id' => $connection->id,
                'name' => $connection->name,
                'provider' => $connection->provider->value,
                'provider_label' => $connection->provider->label(),
                'has_api' => $connection->provider->hasApi(),
            ], $sourceControl->connections($organizationId)),
            'php_versions' => array_values((array) config('sites.php_versions')),
            'node_versions' => array_values((array) config('sites.node_versions')),
            'test_domain' => config('sites.test_domain') ?: null,
            'on_server_min_memory_bytes' => BuildMode::ON_SERVER_MIN_MEMORY_BYTES,
        ];
    }
}
