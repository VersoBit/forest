<?php

use Forest\Edge\Contracts\TlsMode;
use Forest\Edge\Domain\Enums\LbPolicy;
use Forest\Edge\Domain\Enums\WwwRedirect;
use Forest\Edge\Domain\Models\Domain;
use Forest\Edge\Domain\Models\LoadBalancer;
use Forest\Edge\Infrastructure\IngressConfig;
use Forest\Edge\Infrastructure\RouteCompiler;
use Forest\Fleet\Application\PayloadCompatibility;
use Forest\Fleet\Contracts\Exceptions\InvalidCommandPayload;
use Forest\Servers\Contracts\ServerType;
use Forest\Sites\Contracts\ComposeSource;
use Forest\Sites\Contracts\Data\ComposeConfig;
use Forest\Sites\Contracts\Data\PublicService;
use Forest\Sites\Contracts\SiteRuntime;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/helpers.php';

beforeEach(function () {
    ['sites' => $this->sites, 'servers' => $this->servers, 'agents' => $this->agents] = edge_fakes();
    $this->org = (string) Str::ulid();
    $this->web = edge_server($this->servers, $this->org, ['privateIpv4' => '10.0.0.2']);
    edge_agent_features([$this->web->id => [RouteCompiler::ORIGIN_PULL, RouteCompiler::SHARED_FALLBACK]]);
    config([
        'edge.origin_pull_client_cas' => ['origin.example.test' => '/etc/forest/trust/origin-pull.pem'],
        'edge.shared_origin_fallbacks' => (object) [],
    ]);
});

it('attaches bounded shared fallback hosts to the isolated canonical route', function () {
    config(['edge.shared_origin_fallbacks' => ['origin.example.test' => ['*.tenant.example.test', '*.team.example.test']]]);
    $site = edge_site($this->sites, $this->org, [$this->web->id], ['slug' => 'origin']);
    edge_domain($this->org, $site->id, 'origin.example.test', ['is_primary' => true]);
    edge_domain($this->org, $site->id, 'other.example.test');

    $payload = edge_compile($this->web->id);
    $routeId = strtolower($site->id);
    $canonical = edge_entry($payload, $routeId);
    $other = edge_entry($payload, "{$routeId}-1");

    expect($canonical['domains'])->toBe(['origin.example.test'])
        ->and($canonical['shared_fallback_hosts'])->toBe(['*.tenant.example.test', '*.team.example.test'])
        ->and($canonical['tls'])->toBe(['mode' => 'acme', 'client_ca_file' => '/etc/forest/trust/origin-pull.pem'])
        ->and($canonical)->not->toHaveKey('shared_fallback_any_host')
        ->and($other['domains'])->toBe(['other.example.test'])
        ->and($other)->not->toHaveKey('shared_fallback_hosts')
        ->and($other)->not->toHaveKey('client_ca_file');
});

it('accepts a single any_host fallback and refuses a second one on the edge', function () {
    config([
        'edge.origin_pull_client_cas' => [
            'origin.example.test' => '/etc/forest/trust/origin-pull.pem',
            'origin2.example.test' => '/etc/forest/trust/origin-pull.pem',
        ],
        'edge.shared_origin_fallbacks' => ['origin.example.test' => ['any_host' => true]],
    ]);
    $one = edge_site($this->sites, $this->org, [$this->web->id], ['slug' => 'one']);
    edge_domain($this->org, $one->id, 'origin.example.test', ['is_primary' => true]);

    $entry = edge_entry(edge_compile($this->web->id), strtolower($one->id));
    expect($entry['shared_fallback_any_host'])->toBeTrue()
        ->and($entry)->not->toHaveKey('shared_fallback_hosts');

    config(['edge.shared_origin_fallbacks' => [
        'origin.example.test' => ['any_host' => true],
        'origin2.example.test' => ['any_host' => true],
    ]]);
    $two = edge_site($this->sites, $this->org, [$this->web->id], ['slug' => 'two']);
    edge_domain($this->org, $two->id, 'origin2.example.test', ['is_primary' => true]);
    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, 'any_host per edge');
});

it('validates canonical route requirements', function () {
    config(['edge.shared_origin_fallbacks' => ['origin.example.test' => ['*.tenant.example.test']]]);

    // Missing origin-pull client authentication.
    config(['edge.origin_pull_client_cas' => (object) []]);
    $site = edge_site($this->sites, $this->org, [$this->web->id], ['slug' => 'site']);
    edge_domain($this->org, $site->id, 'origin.example.test', ['is_primary' => true]);
    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, 'origin-pull client authentication');

    // Redirect domains are refused (both redirect pair hosts are AOP-configured so the fallback rule reports it).
    config(['edge.origin_pull_client_cas' => [
        'origin.example.test' => '/etc/forest/trust/origin-pull.pem',
        'www.origin.example.test' => '/etc/forest/trust/origin-pull.pem',
    ]]);
    Domain::query()->where('name', 'origin.example.test')->update(['www_redirect' => WwwRedirect::ToApex->value]);
    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, 'redirect domains');

    // TLS off and unavailable custom certificates fail closed.
    Domain::query()->where('name', 'origin.example.test')->update(['www_redirect' => WwwRedirect::None->value, 'tls_mode' => TlsMode::Off->value]);
    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, 'TLS off');

    Domain::query()->where('name', 'origin.example.test')->update(['tls_mode' => TlsMode::Custom->value]);
    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, 'TLS certificate');

    Domain::query()->where('name', 'origin.example.test')->update(['tls_mode' => TlsMode::Auto->value]);
});

it('requires a direct canonical route and the shared fallback agent feature', function () {
    config(['edge.shared_origin_fallbacks' => ['origin.example.test' => ['*.tenant.example.test']]]);
    $lb = edge_server($this->servers, $this->org, ['type' => ServerType::LoadBalancer]);
    edge_agent_features([$this->web->id => [RouteCompiler::ORIGIN_PULL, RouteCompiler::SHARED_FALLBACK], $lb->id => [RouteCompiler::ORIGIN_PULL]]);
    $site = edge_site($this->sites, $this->org, [$this->web->id], ['slug' => 'balanced']);
    edge_domain($this->org, $site->id, 'origin.example.test', ['is_primary' => true]);
    LoadBalancer::query()->create(['organization_id' => $this->org, 'site_id' => $site->id, 'server_id' => $lb->id, 'policy' => LbPolicy::RoundRobin, 'health_uri' => null, 'backend_port' => 80, 'weights' => []]);

    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, 'direct HTTPS');
    expect(fn () => edge_compile($lb->id))->toThrow(RuntimeException::class, 'direct HTTPS');

    LoadBalancer::query()->delete();
    edge_agent_features([$this->web->id => [RouteCompiler::ORIGIN_PULL]]);
    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, 'edge.shared_origin_fallback');
});

it('rejects a fallback canonical domain belonging to a secondary compose service', function () {
    config(['edge.shared_origin_fallbacks' => ['origin.example.test' => ['*.tenant.example.test']]]);
    $site = edge_site($this->sites, $this->org, [$this->web->id], [
        'runtime' => SiteRuntime::Compose, 'appPort' => 3000,
        'compose' => new ComposeConfig(ComposeSource::Inline, null, [
            new PublicService('web', 80, null, 3000, null),
            new PublicService('admin', 9000, null, 3001, null),
        ]),
    ]);
    edge_domain($this->org, $site->id, 'origin.example.test', ['is_primary' => true, 'compose_service' => 'admin']);

    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, 'secondary compose service');
});

it('rejects malformed shared fallback configuration', function (mixed $value, string $message) {
    config(['edge.shared_origin_fallbacks' => $value]);
    $site = edge_site($this->sites, $this->org, [$this->web->id]);
    edge_domain($this->org, $site->id, 'origin.example.test', ['is_primary' => true]);

    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, $message);
})->with([
    'string' => ['{"origin.example.test":["*.tenant.example.test"]}', 'JSON object'],
    'wildcard canonical' => [['*.origin.example.test' => ['*.tenant.example.test']], 'canonical hostname'],
    'empty hosts' => [['origin.example.test' => []], 'at least one'],
    'duplicate hosts' => [['origin.example.test' => ['*.tenant.example.test', '*.tenant.example.test']], 'more than once'],
    'single label wildcard' => [['origin.example.test' => ['*.test']], 'invalid wildcard'],
    'not wildcard' => [['origin.example.test' => ['tenant.example.test']], 'invalid wildcard'],
    'any_host false' => [['origin.example.test' => ['any_host' => false]], 'any_host'],
    'any_host extra key' => [['origin.example.test' => ['any_host' => true, 'extra' => true]], 'any_host'],
    'numeric spec' => [['origin.example.test' => 1], 'list of wildcard hosts'],
    'empty list top level' => [[], 'JSON object'],
    'list top level' => [['origin.example.test'], 'JSON object'],
    'null top level' => [null, 'JSON object'],
]);

it('accepts an empty JSON object map for shared origin fallbacks', function () {
    config(['edge.shared_origin_fallbacks' => (object) []]);

    expect(IngressConfig::sharedOriginFallbacks())->toBe([]);
});

it('refuses shared fallback fields for agents without the feature and leaves compatible payloads unchanged', function () {
    config(['edge.shared_origin_fallbacks' => ['origin.example.test' => ['*.tenant.example.test']]]);
    $site = edge_site($this->sites, $this->org, [$this->web->id]);
    edge_domain($this->org, $site->id, 'origin.example.test', ['is_primary' => true]);
    $payload = edge_compile($this->web->id);

    expect(fn () => PayloadCompatibility::adapt('edge.caddy.apply', json_decode(json_encode($payload)), [RouteCompiler::ORIGIN_PULL]))
        ->toThrow(InvalidCommandPayload::class, '/sites/0/shared_fallback_hosts')
        ->and(fn () => PayloadCompatibility::adapt('edge.caddy.apply', json_decode(json_encode($payload)), []))
        ->toThrow(InvalidCommandPayload::class, '/sites/0/tls/client_ca_file');

    $original = json_decode(json_encode($payload));
    $supported = PayloadCompatibility::adapt('edge.caddy.apply', json_decode(json_encode($payload)), ['edge.access_log', RouteCompiler::ORIGIN_PULL, RouteCompiler::SHARED_FALLBACK]);
    expect($supported)->toEqual($original)
        ->and(json_encode($supported))->toContain('shared_fallback_hosts')
        ->and(json_encode($supported))->toContain('client_ca_file');

    config(['edge.origin_pull_client_cas' => (object) [], 'edge.shared_origin_fallbacks' => (object) []]);
    $plain = edge_site($this->sites, $this->org, [$this->web->id], ['slug' => 'plain']);
    edge_domain($this->org, $plain->id, 'plain.example.test', ['is_primary' => true]);
    $ordinary = json_decode(json_encode(edge_compile($this->web->id)));
    expect(PayloadCompatibility::adapt('edge.caddy.apply', json_decode(json_encode($ordinary)), ['edge.access_log']))->toEqual($ordinary);
});
