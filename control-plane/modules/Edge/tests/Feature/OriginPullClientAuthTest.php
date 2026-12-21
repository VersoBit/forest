<?php

use Forest\Edge\Contracts\TlsMode;
use Forest\Edge\Domain\Enums\LbPolicy;
use Forest\Edge\Domain\Enums\WwwRedirect;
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
    edge_agent_features([$this->web->id => [RouteCompiler::ORIGIN_PULL]]);
});

it('renders a per-hostname client CA on exact and wildcard TLS routes', function () {
    config(['edge.origin_pull_client_cas' => [
        'shop.example.test' => '/etc/forest/trust/origin-pull.pem',
        '*.wild.example.test' => '/etc/forest/trust/wild-origin-pull.pem',
    ]]);

    $shop = edge_site($this->sites, $this->org, [$this->web->id], ['slug' => 'shop']);
    edge_domain($this->org, $shop->id, 'shop.example.test', ['is_primary' => true]);
    $wild = edge_site($this->sites, $this->org, [$this->web->id], ['slug' => 'wild']);
    edge_domain($this->org, $wild->id, '*.wild.example.test', ['is_primary' => true, 'tls_mode' => TlsMode::Internal]);

    $payload = edge_compile($this->web->id);

    expect(edge_entry($payload, strtolower($shop->id))['tls'])->toBe([
        'mode' => 'acme',
        'client_ca_file' => '/etc/forest/trust/origin-pull.pem',
    ])->and(edge_entry($payload, strtolower($wild->id))['tls'])->toBe([
        'mode' => 'internal',
        'client_ca_file' => '/etc/forest/trust/wild-origin-pull.pem',
    ]);
});

it('requires the edge.origin_pull_client_auth feature on the server agent', function () {
    config(['edge.origin_pull_client_cas' => ['shop.example.test' => '/etc/forest/trust/origin-pull.pem']]);
    $site = edge_site($this->sites, $this->org, [$this->web->id]);
    edge_domain($this->org, $site->id, 'shop.example.test', ['is_primary' => true]);

    edge_agent_features([$this->web->id => []]);
    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, 'edge.origin_pull_client_auth');

    // Configured for another server: this server's agent needs nothing.
    $other = edge_server($this->servers, $this->org);
    $otherSite = edge_site($this->sites, $this->org, [$other->id]);
    edge_domain($this->org, $otherSite->id, 'other.example.test', ['is_primary' => true]);
    expect(edge_entry(edge_compile($other->id), strtolower($otherSite->id))['tls'])->toBe(['mode' => 'acme']);
});

it('refuses backend routes, TLS off and unavailable certificates', function () {
    config(['edge.origin_pull_client_cas' => [
        'off.example.test' => '/etc/forest/trust/origin-pull.pem',
        'custom.example.test' => '/etc/forest/trust/origin-pull.pem',
        'balanced.example.test' => '/etc/forest/trust/origin-pull.pem',
    ]]);

    $off = edge_site($this->sites, $this->org, [$this->web->id], ['slug' => 'off']);
    edge_domain($this->org, $off->id, 'off.example.test', ['is_primary' => true, 'tls_mode' => TlsMode::Off]);
    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, 'TLS off');

    $this->sites->forget($off->id);

    $custom = edge_site($this->sites, $this->org, [$this->web->id], ['slug' => 'custom']);
    edge_domain($this->org, $custom->id, 'custom.example.test', ['is_primary' => true, 'tls_mode' => TlsMode::Custom]);
    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, 'TLS certificate');

    $this->sites->forget($custom->id);

    $lb = edge_server($this->servers, $this->org, ['type' => ServerType::LoadBalancer]);
    edge_agent_features([$this->web->id => [RouteCompiler::ORIGIN_PULL], $lb->id => [RouteCompiler::ORIGIN_PULL]]);
    $site = edge_site($this->sites, $this->org, [$this->web->id], ['slug' => 'balanced']);
    edge_domain($this->org, $site->id, 'balanced.example.test', ['is_primary' => true]);
    LoadBalancer::query()->create(['organization_id' => $this->org, 'site_id' => $site->id, 'server_id' => $lb->id, 'policy' => LbPolicy::RoundRobin, 'health_uri' => null, 'backend_port' => 80, 'weights' => []]);
    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, 'direct HTTPS route');

    // The load balancer front keeps TLS and the client CA.
    expect(edge_entry(edge_compile($lb->id), strtolower($site->id))['tls']['client_ca_file'])->toBe('/etc/forest/trust/origin-pull.pem');
});

it('rejects malformed origin pull configuration', function (mixed $value, string $message) {
    config(['edge.origin_pull_client_cas' => $value]);
    $site = edge_site($this->sites, $this->org, [$this->web->id]);
    edge_domain($this->org, $site->id, 'shop.example.test', ['is_primary' => true]);

    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, $message);
})->with([
    'string' => ['{"shop.example.test":"/etc/forest/trust/a.pem"}', 'JSON object'],
    'numeric path' => [['shop.example.test' => 1], 'CA path'],
    'outside trust' => [['shop.example.test' => '/etc/forest/certs/a.pem'], 'CA path'],
    'traversal' => [['shop.example.test' => '/etc/forest/trust/../a.pem'], 'CA path'],
    'uppercase' => [['shop.example.test' => '/etc/forest/trust/Origin.pem'], 'CA path'],
    'newline' => [['shop.example.test' => "/etc/forest/trust/a.pem\n"], 'CA path'],
    'wildcard key' => [['shop*' => '/etc/forest/trust/a.pem'], 'hostname key'],
    'bad host key' => [['*.test' => '/etc/forest/trust/a.pem'], 'hostname key'],
    'hyphen label' => [['*.bad-.example.test' => '/etc/forest/trust/a.pem'], 'hostname key'],
    'empty list top level' => [[], 'JSON object'],
    'list top level' => [['shop.example.test'], 'JSON object'],
    'null top level' => [null, 'JSON object'],
]);

it('accepts an empty JSON object map for origin pull configuration', function () {
    config(['edge.origin_pull_client_cas' => (object) []]);

    expect(IngressConfig::originPullClientCas())->toBe([])
        ->and(IngressConfig::originPullProtected('shop.example.test'))->toBeFalse();
});

it('keeps exact routes ordinary under a wildcard origin-pull configuration', function () {
    config(['edge.origin_pull_client_cas' => ['*.routing.example.test' => '/etc/forest/trust/wild.pem']]);

    $wild = edge_site($this->sites, $this->org, [$this->web->id], ['slug' => 'wild']);
    edge_domain($this->org, $wild->id, '*.routing.example.test', ['is_primary' => true, 'tls_mode' => TlsMode::Internal]);
    $exact = edge_site($this->sites, $this->org, [$this->web->id], ['slug' => 'exact']);
    edge_domain($this->org, $exact->id, 'api.routing.example.test', ['is_primary' => true, 'tls_mode' => TlsMode::Internal]);

    $payload = edge_compile($this->web->id);

    expect(edge_entry($payload, strtolower($wild->id))['tls'])->toBe([
        'mode' => 'internal',
        'client_ca_file' => '/etc/forest/trust/wild.pem',
    ])->and(edge_entry($payload, strtolower($exact->id))['tls'])->toBe(['mode' => 'internal'])
        ->and(IngressConfig::originPullProtected('*.routing.example.test'))->toBeTrue()
        ->and(IngressConfig::originPullProtected('api.routing.example.test'))->toBeFalse()
        ->and(IngressConfig::originPullProtected('foo.routing.example.test'))->toBeFalse();
});

it('applies origin-pull authentication consistently to served and redirect hostnames or rejects partial pairs', function () {
    $site = edge_site($this->sites, $this->org, [$this->web->id], ['slug' => 'redirected']);
    edge_domain($this->org, $site->id, 'redirected.example.test', ['is_primary' => true, 'www_redirect' => WwwRedirect::ToWww]);

    config(['edge.origin_pull_client_cas' => ['www.redirected.example.test' => '/etc/forest/trust/origin.pem']]);
    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, 'configure both its served and redirect hostnames');

    config(['edge.origin_pull_client_cas' => ['redirected.example.test' => '/etc/forest/trust/origin.pem']]);
    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, 'configure both its served and redirect hostnames');

    config(['edge.origin_pull_client_cas' => [
        'redirected.example.test' => '/etc/forest/trust/origin.pem',
        'www.redirected.example.test' => '/etc/forest/trust/origin.pem',
    ]]);
    $entry = edge_entry(edge_compile($this->web->id), strtolower($site->id));
    expect($entry['domains'])->toBe(['www.redirected.example.test'])
        ->and($entry['redirect_domains'])->toBe(['redirected.example.test'])
        ->and($entry['tls'])->toBe(['mode' => 'acme', 'client_ca_file' => '/etc/forest/trust/origin.pem'])
        ->and(IngressConfig::originPullProtected('redirected.example.test'))->toBeTrue()
        ->and(IngressConfig::originPullProtected('www.redirected.example.test'))->toBeTrue();

    config(['edge.origin_pull_client_cas' => [
        'redirected.example.test' => '/etc/forest/trust/one.pem',
        'www.redirected.example.test' => '/etc/forest/trust/two.pem',
    ]]);
    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, 'conflicting CA bundles');
});

it('applies origin-pull authentication to test domains and legacy compose service domains', function () {
    config(['edge.origin_pull_client_cas' => [
        'shop.forest.example.test' => '/etc/forest/trust/test-domain.pem',
        'legacy.example.test' => '/etc/forest/trust/legacy.pem',
    ]]);

    $site = edge_site($this->sites, $this->org, [$this->web->id], [
        'slug' => 'shop', 'runtime' => SiteRuntime::Compose, 'appPort' => 3000,
        'testDomain' => 'shop.forest.example.test',
        'compose' => new ComposeConfig(ComposeSource::Inline, null, [
            new PublicService('web', 80, 'legacy.example.test', 3000, null),
        ]),
    ]);

    $payload = edge_compile($this->web->id);
    $routeId = strtolower($site->id);

    expect(edge_entry($payload, $routeId)['tls'])->toBe(['mode' => 'acme', 'client_ca_file' => '/etc/forest/trust/test-domain.pem'])
        ->and(edge_entry($payload, "{$routeId}-svc-web")['tls'])->toBe(['mode' => 'acme', 'client_ca_file' => '/etc/forest/trust/legacy.pem'])
        ->and(IngressConfig::originPullProtected('shop.forest.example.test'))->toBeTrue()
        ->and(IngressConfig::originPullProtected('legacy.example.test'))->toBeTrue();
});

it('refuses client_ca_file for agents without the feature and leaves compatible payloads unchanged', function () {
    config(['edge.origin_pull_client_cas' => ['shop.example.test' => '/etc/forest/trust/origin-pull.pem']]);
    $site = edge_site($this->sites, $this->org, [$this->web->id]);
    edge_domain($this->org, $site->id, 'shop.example.test', ['is_primary' => true]);
    $payload = edge_compile($this->web->id);

    expect(fn () => PayloadCompatibility::adapt('edge.caddy.apply', json_decode(json_encode($payload)), []))
        ->toThrow(InvalidCommandPayload::class, '/sites/0/tls/client_ca_file');

    $original = json_decode(json_encode($payload));
    $supported = PayloadCompatibility::adapt('edge.caddy.apply', json_decode(json_encode($payload)), ['edge.access_log', RouteCompiler::ORIGIN_PULL]);
    expect($supported)->toEqual($original)
        ->and(json_encode($supported))->toContain('client_ca_file');

    config(['edge.origin_pull_client_cas' => (object) []]);
    $plain = edge_site($this->sites, $this->org, [$this->web->id], ['slug' => 'plain']);
    edge_domain($this->org, $plain->id, 'plain.example.test', ['is_primary' => true]);
    $ordinary = json_decode(json_encode(edge_compile($this->web->id)));
    expect(PayloadCompatibility::adapt('edge.caddy.apply', json_decode(json_encode($ordinary)), ['edge.access_log']))->toEqual($ordinary);
});
