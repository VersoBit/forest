<?php

use Forest\Edge\Contracts\EdgeRoutes;
use Forest\Edge\Contracts\TlsMode;
use Forest\Edge\Domain\Enums\WwwRedirect;
use Forest\Edge\Domain\Models\Domain;
use Forest\Edge\Tests\Support\FakeServerDirectory;
use Forest\Edge\Tests\Support\FakeSiteDirectory;
use Forest\Edge\Tests\Support\RecordingAgentGateway;
use Forest\Fleet\Contracts\AgentDirectory;
use Forest\Fleet\Contracts\AgentGateway;
use Forest\Fleet\Contracts\AgentStatus;
use Forest\Fleet\Contracts\Data\AgentInfo;
use Forest\Fleet\Infrastructure\ProtocolSchemas;
use Forest\Servers\Contracts\Data\ServerData;
use Forest\Servers\Contracts\ServerDirectory;
use Forest\Servers\Contracts\ServerStatus;
use Forest\Servers\Contracts\ServerType;
use Forest\Sites\Contracts\BuildMode;
use Forest\Sites\Contracts\Data\LaravelSettings;
use Forest\Sites\Contracts\Data\SiteData;
use Forest\Sites\Contracts\Data\SiteTargetData;
use Forest\Sites\Contracts\Framework;
use Forest\Sites\Contracts\SiteDirectory;
use Forest\Sites\Contracts\SiteHeaders;
use Forest\Sites\Contracts\SiteRuntime;
use Forest\Sites\Contracts\TargetRole;
use Forest\Sites\Contracts\TargetStatus;
use Illuminate\Support\Str;

/**
 * Bind in-memory Sites / Servers directories and a schema-validating recording AgentGateway.
 *
 * @return array{sites: FakeSiteDirectory, servers: FakeServerDirectory, agents: RecordingAgentGateway}
 */
function edge_fakes(): array
{
    $sites = new FakeSiteDirectory;
    $servers = new FakeServerDirectory;
    $agents = new RecordingAgentGateway(fn (string $type, array $payload) => edge_schema_errors($type, $payload));

    app()->instance(SiteDirectory::class, $sites);
    app()->instance(SiteHeaders::class, $sites);
    app()->instance(ServerDirectory::class, $servers);
    app()->instance(AgentGateway::class, $agents);

    return ['sites' => $sites, 'servers' => $servers, 'agents' => $agents];
}

/**
 * Bind an AgentDirectory advertising the given features per server id (servers absent from the map have none).
 *
 * @param  array<string, list<string>>  $featuresByServer
 */
function edge_agent_features(array $featuresByServer): void
{
    app()->instance(AgentDirectory::class, new class($featuresByServer) implements AgentDirectory
    {
        /** @param array<string, list<string>> $featuresByServer */
        public function __construct(private array $featuresByServer) {}

        public function forServer(string $serverId): ?AgentInfo
        {
            return isset($this->featuresByServer[$serverId])
                ? new AgentInfo('a-'.$serverId, $serverId, AgentStatus::Online, 'v0.26.0', 'h', 'amd64', ['features' => $this->featuresByServer[$serverId]], [], new DateTimeImmutable, null, null)
                : null;
        }

        public function forServers(array $serverIds): array
        {
            return array_filter(array_combine($serverIds, array_map(fn ($id) => $this->forServer($id), $serverIds)));
        }

        public function metrics(string $serverId, DateTimeInterface $since): array
        {
            return [];
        }
    });
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<string, list<string>>
 */
function edge_schema_errors(string $type, array $payload): array
{
    return app(ProtocolSchemas::class)->validateCommand($type, ProtocolSchemas::toJson($payload));
}

function edge_server(FakeServerDirectory $servers, string $organizationId, array $overrides = []): ServerData
{
    $args = array_replace([
        'id' => (string) Str::ulid(),
        'organizationId' => $organizationId,
        'name' => 'web-'.Str::lower(Str::random(4)),
        'type' => ServerType::Web,
        'status' => ServerStatus::Active,
        'provider' => 'custom',
        'ipv4' => '203.0.113.'.random_int(2, 250),
        'ipv6' => null,
        'privateIpv4' => '10.0.0.'.random_int(2, 250),
        'arch' => 'amd64',
        'phpVersions' => ['8.4'],
        'defaultPhpVersion' => '8.4',
        'phpRuntime' => 'frankenphp',
        'nodeVersion' => null,
        'docker' => true,
        'unixUser' => 'forest',
    ], $overrides);

    return $servers->put(new ServerData(...$args));
}

/**
 * @param  list<string>  $serverIds  first one is the leader
 */
function edge_site(FakeSiteDirectory $sites, string $organizationId, array $serverIds, array $overrides = []): SiteData
{
    $id = $overrides['id'] ?? (string) Str::ulid();
    $slug = $overrides['slug'] ?? 'shop-'.Str::lower(Str::random(4));

    $args = array_replace([
        'id' => $id,
        'organizationId' => $organizationId,
        'name' => 'Shop',
        'slug' => $slug,
        'runtime' => SiteRuntime::FrankenPhp,
        'buildMode' => BuildMode::Native,
        'framework' => Framework::Laravel,
        'phpVersion' => '8.4',
        'nodeVersion' => null,
        'sourceConnectionId' => null,
        'repository' => 'acme/shop',
        'branch' => 'main',
        'deployKeyId' => null,
        'pushToDeploy' => false,
        'rootPath' => "/srv/forest/sites/{$slug}",
        'webDirectory' => 'public',
        'unixUser' => 'forest',
        'isolated' => false,
        'appPort' => null,
        'dockerImage' => null,
        'dockerfile' => null,
        'composeFile' => null,
        'healthCheckPath' => null,
        'deployScript' => '',
        'laravel' => new LaravelSettings,
        'testDomain' => null,
        'targets' => array_map(fn (string $serverId, int $i) => new SiteTargetData(
            (string) Str::ulid(), $id, $serverId, $i === 0 ? TargetRole::Leader : TargetRole::Member, TargetStatus::Ready,
        ), $serverIds, array_keys($serverIds)),
    ], $overrides);

    return $sites->put(new SiteData(...$args));
}

/**
 * Compiled edge.caddy.apply payload for a server, asserting it is schema-valid.
 *
 * @return array<string, mixed>
 */
function edge_compile(string $serverId): array
{
    $payload = app(EdgeRoutes::class)->compile($serverId);
    expect(edge_schema_errors('edge.caddy.apply', $payload))->toBe([]);

    return $payload;
}

/**
 * @return array<string, mixed>|null
 */
function edge_entry(array $payload, string $id): ?array
{
    foreach ($payload['sites'] as $entry) {
        if ($entry['id'] === $id) {
            return $entry;
        }
    }

    return null;
}

/**
 * Self-signed certificate + key for $domains.
 *
 * @param  list<string>  $domains
 * @return array{cert: string, key: string}
 */
function edge_self_signed(array $domains, int $days = 90): array
{
    $config = tempnam(sys_get_temp_dir(), 'forest-openssl');
    file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[san]\nsubjectAltName=".implode(',', array_map(fn ($d) => "DNS:{$d}", $domains))."\n");

    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048, 'config' => $config]);
    $csr = openssl_csr_new(['commonName' => $domains[0]], $key, ['digest_alg' => 'sha256', 'config' => $config]);
    $cert = openssl_csr_sign($csr, null, $key, $days, ['digest_alg' => 'sha256', 'config' => $config, 'x509_extensions' => 'san'], random_int(1, PHP_INT_MAX));

    openssl_x509_export($cert, $certPem);
    openssl_pkey_export($key, $keyPem);
    unlink($config);

    return ['cert' => $certPem, 'key' => $keyPem];
}

function edge_domain(string $org, string $siteId, string $name, array $attributes = []): Domain
{
    return Domain::query()->create(['organization_id' => $org, 'site_id' => $siteId, 'name' => $name, 'is_primary' => false, 'www_redirect' => WwwRedirect::None, 'tls_mode' => TlsMode::Auto, ...$attributes]);
}
