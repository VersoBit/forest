<?php

use Forest\Edge\Infrastructure\IngressConfig;
use Forest\Processes\Contracts\OctaneRouting;
use Forest\Sites\Contracts\ComposeSource;
use Forest\Sites\Contracts\Data\ComposeConfig;
use Forest\Sites\Contracts\Data\LaravelSettings;
use Forest\Sites\Contracts\Data\PublicService;
use Forest\Sites\Contracts\OctaneServer;
use Forest\Sites\Contracts\SiteRuntime;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/helpers.php';

beforeEach(function () {
    ['sites' => $this->sites, 'servers' => $this->servers, 'agents' => $this->agents] = edge_fakes();
    $this->org = (string) Str::ulid();
    $this->web = edge_server($this->servers, $this->org, ['privateIpv4' => '10.0.0.2']);
    config(['edge.peer_headers' => (object) []]);
});

it('sets the peer header per exact site and wildcard, overwriting inbound values upstream', function () {
    config(['edge.peer_headers' => ['*' => 'X-Edge-Peer', 'shop' => 'X-Shop-Peer']]);

    $shop = edge_site($this->sites, $this->org, [$this->web->id], ['id' => 'shop', 'slug' => 'shop', 'runtime' => SiteRuntime::Node, 'appPort' => 3000]);
    edge_domain($this->org, $shop->id, 'shop.example.test', ['is_primary' => true]);
    $api = edge_site($this->sites, $this->org, [$this->web->id], ['id' => 'api', 'slug' => 'api', 'runtime' => SiteRuntime::Node, 'appPort' => 3001]);
    edge_domain($this->org, $api->id, 'api.example.test', ['is_primary' => true]);

    $payload = edge_compile($this->web->id);

    expect(edge_entry($payload, 'shop')['request_headers'])->toBe(['X-Shop-Peer' => '{http.request.remote.host}'])
        ->and(edge_entry($payload, 'api')['request_headers'])->toBe(['X-Edge-Peer' => '{http.request.remote.host}']);
});

it('preserves other request headers on functions and Octane handlers', function () {
    app()->instance(OctaneRouting::class, new class implements OctaneRouting
    {
        public function listeningPort(string $siteId, string $serverId): ?int
        {
            return 8123;
        }
    });
    config(['edge.peer_headers' => ['fn' => 'X-Forest-Peer', 'shop' => 'X-Forest-Peer']]);

    $fn = edge_site($this->sites, $this->org, [$this->web->id], ['id' => 'fn', 'slug' => 'hello-fn', 'runtime' => SiteRuntime::Function]);
    edge_domain($this->org, $fn->id, 'fn.example.test', ['is_primary' => true]);

    $octane = edge_site($this->sites, $this->org, [$this->web->id], [
        'id' => 'shop', 'slug' => 'shop', 'laravel' => new LaravelSettings(octane: true, octaneServer: OctaneServer::FrankenPhp, octanePort: 8123),
    ]);
    edge_domain($this->org, $octane->id, 'shop.example.test', ['is_primary' => true]);

    $payload = edge_compile($this->web->id);
    $fnEntry = edge_entry($payload, 'fn');
    expect($fnEntry['request_headers'])->toBe([
        'X-Forest-Function' => 'hello-fn',
        'X-Forest-Client-IP' => '{http.vars.client_ip}',
        'X-Forest-Peer' => '{http.request.remote.host}',
    ]);

    $octaneEntry = edge_entry($payload, 'shop');
    expect($octaneEntry['kind'])->toBe('reverse_proxy')
        ->and($octaneEntry['try_duration_s'])->toBe(30)
        ->and($octaneEntry['request_headers'])->toBe(['X-Forest-Peer' => '{http.request.remote.host}']);
});

it('sets the peer header on every public compose service handler', function () {
    config(['edge.peer_headers' => ['*' => 'X-Edge-Peer']]);

    $site = edge_site($this->sites, $this->org, [$this->web->id], [
        'id' => 'stack', 'slug' => 'stack', 'runtime' => SiteRuntime::Compose, 'appPort' => 3000,
        'compose' => new ComposeConfig(ComposeSource::Inline, null, [
            new PublicService('web', 80, null, 3000, null),
            new PublicService('admin', 9000, null, 3001, null),
        ]),
    ]);
    edge_domain($this->org, $site->id, 'stack.example.test', ['is_primary' => true]);
    edge_domain($this->org, $site->id, 'admin.example.test', ['is_primary' => true, 'compose_service' => 'admin']);

    $payload = edge_compile($this->web->id);

    expect(edge_entry($payload, 'stack')['request_headers'])->toBe(['X-Edge-Peer' => '{http.request.remote.host}'])
        ->and(edge_entry($payload, 'stack-svc-admin')['request_headers'])->toBe(['X-Edge-Peer' => '{http.request.remote.host}']);
});

it('adds the peer header to the canonical handler cloned by a shared fallback', function () {
    config([
        'edge.origin_pull_client_cas' => ['origin.example.test' => '/etc/forest/trust/origin-pull.pem'],
        'edge.shared_origin_fallbacks' => ['origin.example.test' => ['*.tenant.example.test']],
        'edge.peer_headers' => ['origin' => 'X-Origin-Peer'],
    ]);
    edge_agent_features([$this->web->id => ['edge.origin_pull_client_auth', 'edge.shared_origin_fallback']]);

    $site = edge_site($this->sites, $this->org, [$this->web->id], ['id' => 'origin', 'slug' => 'origin', 'runtime' => SiteRuntime::Node, 'appPort' => 3000]);
    edge_domain($this->org, $site->id, 'origin.example.test', ['is_primary' => true]);

    $entry = edge_entry(edge_compile($this->web->id), 'origin');
    expect($entry['shared_fallback_hosts'])->toBe(['*.tenant.example.test'])
        ->and($entry['request_headers'])->toBe(['X-Origin-Peer' => '{http.request.remote.host}']);
});

it('leaves handlers unchanged without peer headers', function () {
    $site = edge_site($this->sites, $this->org, [$this->web->id], ['id' => 'api', 'slug' => 'api', 'runtime' => SiteRuntime::Node, 'appPort' => 3000]);
    edge_domain($this->org, $site->id, 'api.example.test', ['is_primary' => true]);

    expect(edge_entry(edge_compile($this->web->id), 'api'))->not->toHaveKey('request_headers');
});

it('rejects malformed peer header configuration', function (mixed $value, string $message) {
    config(['edge.peer_headers' => $value]);
    $site = edge_site($this->sites, $this->org, [$this->web->id], ['runtime' => SiteRuntime::Node, 'appPort' => 3000]);
    edge_domain($this->org, $site->id, 'shop.example.test', ['is_primary' => true]);

    expect(fn () => edge_compile($this->web->id))->toThrow(RuntimeException::class, $message);
})->with([
    'string' => ['{"*":"X-Peer"}', 'JSON object'],
    'uppercase key' => [['Shop' => 'X-Peer'], 'site id'],
    'bad key' => [['shop id' => 'X-Peer'], 'site id'],
    'literal key' => [['*x' => 'X-Peer'], 'site id'],
    'trailing newline' => [['shop' => "X-Peer\n"], 'valid HTTP header name'],
    'leading digit' => [['shop' => '1Peer'], 'valid HTTP header name'],
    'leading hyphen' => [['shop' => '-Peer'], 'valid HTTP header name'],
    'space' => [['shop' => 'X Peer'], 'valid HTTP header name'],
    'colon' => [['shop' => 'X-Peer: value'], 'valid HTTP header name'],
    'too long' => [['shop' => str_repeat('A', 65)], 'valid HTTP header name'],
    'empty' => [['shop' => ''], 'valid HTTP header name'],
    'numeric value' => [['shop' => 1], 'valid HTTP header name'],
    'empty list top level' => [[], 'JSON object'],
    'list top level' => [['X-Peer'], 'JSON object'],
    'null top level' => [null, 'JSON object'],
]);

it('accepts an empty JSON object map for peer headers', function () {
    config(['edge.peer_headers' => (object) []]);

    expect(IngressConfig::peerHeaders())->toBe([]);
});
