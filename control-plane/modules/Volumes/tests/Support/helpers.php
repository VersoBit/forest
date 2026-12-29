<?php

use Forest\Deployments\Contracts\DeploymentDirectory;
use Forest\Deployments\Contracts\DeploymentTrigger;
use Forest\Servers\Contracts\ServerType;
use Forest\Servers\Domain\Models\Server;
use Forest\Servers\Domain\Stack\Stack;
use Forest\Sites\Contracts\TargetRole;
use Forest\Sites\Contracts\TargetStatus;
use Forest\Sites\Domain\Models\Site;
use Forest\Sites\Domain\Models\SiteTarget;
use Forest\Volumes\Contracts\VolumeKind;
use Forest\Volumes\Domain\Enums\VolumeStatus;
use Forest\Volumes\Domain\Models\Volume;
use Illuminate\Support\Str;

require_once __DIR__.'/../../../../tests/Support/FakeAgentGateway.php';
require_once __DIR__.'/../../../Databases/tests/Support/helpers.php';

function volumes_server(string $organizationId, string $name = 'app-1'): Server
{
    return Server::factory()->create([
        'organization_id' => $organizationId,
        'name' => $name,
        'type' => ServerType::App,
        'stack' => new Stack(null, [], null, '22'),
    ]);
}

/**
 * A docker site running on $servers (leader first).
 *
 * @param  list<Server>  $servers
 */
function volumes_docker_site(string $organizationId, array $servers, string $name = 'Api'): Site
{
    $site = Site::query()->forceCreate([
        'id' => strtolower((string) Str::ulid()),
        'organization_id' => $organizationId,
        'name' => $name,
        'slug' => Str::slug($name).'-'.strtolower(Str::random(4)),
        'runtime' => 'docker',
        'build_mode' => 'docker',
        'framework' => 'docker',
        'unix_user' => 'forest',
        'deploy_script' => '',
        'laravel' => [],
        'app_port' => 3100,
        'docker_image' => 'ghcr.io/acme/api:1',
        'test_domain_enabled' => false,
    ]);

    foreach ($servers as $index => $server) {
        SiteTarget::query()->create(['site_id' => $site->id, 'server_id' => $server->id, 'role' => $index === 0 ? TargetRole::Leader : TargetRole::Member, 'status' => TargetStatus::Ready]);
    }

    return $site;
}

function volumes_volume(string $organizationId, Server $server, string $name = 'data', VolumeKind $kind = VolumeKind::Sized, array $attributes = []): Volume
{
    return Volume::query()->create([
        'organization_id' => $organizationId,
        'server_id' => $server->id,
        'name' => $name,
        'kind' => $kind,
        'docker_name' => $kind === VolumeKind::Docker ? "forest-{$name}" : null,
        'size_limit_bytes' => $kind === VolumeKind::Sized ? 10 * 1024 ** 3 : null,
        'status' => VolumeStatus::Active,
        ...$attributes,
    ]);
}

/**
 * Deployments seen by Volumes' redeploys: every site counts as live; queued deploys are recorded.
 */
final class VolumesFakeDeployments implements DeploymentDirectory, DeploymentTrigger
{
    /** @var list<array{site: string, message: ?string}> */
    public array $deployed = [];

    public static function install(): self
    {
        $fake = new self;
        app()->instance(DeploymentDirectory::class, $fake);
        app()->instance(DeploymentTrigger::class, $fake);

        return $fake;
    }

    public function deploy(string $siteId, ?string $requestedBy = null, ?string $commit = null, ?string $message = null, ?string $author = null): string
    {
        $this->deployed[] = ['site' => $siteId, 'message' => $message];

        return (string) Str::ulid();
    }

    public function currentForSites(array $siteIds): array
    {
        return array_fill_keys(array_values($siteIds), true);
    }

    public function recentForSites(array $siteIds, int $limit = 20): array
    {
        return [];
    }

    public function liveCommit(string $siteId): ?string
    {
        return null;
    }
}
