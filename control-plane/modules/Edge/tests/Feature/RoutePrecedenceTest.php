<?php

use Forest\Edge\Contracts\TlsMode;
use Forest\Sites\Contracts\SiteRuntime;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/helpers.php';

beforeEach(function () {
    ['sites' => $this->sites, 'servers' => $this->servers, 'agents' => $this->agents] = edge_fakes();
    $this->org = (string) Str::ulid();
    $this->web = edge_server($this->servers, $this->org, ['privateIpv4' => '10.0.0.2']);
});

it('orders exact host routes before wildcard routes, then by route id', function () {
    $wildA = edge_site($this->sites, $this->org, [$this->web->id], ['id' => 'wild-a', 'runtime' => SiteRuntime::Static]);
    edge_domain($this->org, $wildA->id, '*.wild-a.example.test', ['is_primary' => true, 'tls_mode' => TlsMode::Internal]);
    $wildB = edge_site($this->sites, $this->org, [$this->web->id], ['id' => 'wild-b', 'runtime' => SiteRuntime::Static]);
    edge_domain($this->org, $wildB->id, '*.wild-b.example.test', ['is_primary' => true, 'tls_mode' => TlsMode::Internal]);
    $exactB = edge_site($this->sites, $this->org, [$this->web->id], ['id' => 'exact-b', 'runtime' => SiteRuntime::Static]);
    edge_domain($this->org, $exactB->id, 'b.example.test', ['is_primary' => true, 'tls_mode' => TlsMode::Internal]);
    $exactA = edge_site($this->sites, $this->org, [$this->web->id], ['id' => 'exact-a', 'runtime' => SiteRuntime::Static]);
    edge_domain($this->org, $exactA->id, 'a.example.test', ['is_primary' => true, 'tls_mode' => TlsMode::Internal]);

    $payload = edge_compile($this->web->id);

    expect(array_column($payload['sites'], 'id'))->toBe(['exact-a', 'exact-b', 'wild-a', 'wild-b'])
        ->and(array_map(fn ($entry) => $entry['domains'][0], $payload['sites']))->toBe(['a.example.test', 'b.example.test', '*.wild-a.example.test', '*.wild-b.example.test'])
        ->and(json_encode($payload))->toBe(json_encode(edge_compile($this->web->id)));
});

it('separates exact and wildcard domains of one site into their own TLS groups', function () {
    $site = edge_site($this->sites, $this->org, [$this->web->id], ['id' => 'mixed', 'runtime' => SiteRuntime::Static]);
    edge_domain($this->org, $site->id, 'mixed.example.test', ['is_primary' => true, 'tls_mode' => TlsMode::Internal]);
    edge_domain($this->org, $site->id, '*.mixed.example.test', ['tls_mode' => TlsMode::Internal]);

    $payload = edge_compile($this->web->id);

    expect(array_column($payload['sites'], 'id'))->toBe(['mixed', 'mixed-1'])
        ->and($payload['sites'][0])->toMatchArray(['domains' => ['mixed.example.test'], 'tls' => ['mode' => 'internal']])
        ->and($payload['sites'][1])->toMatchArray(['domains' => ['*.mixed.example.test'], 'tls' => ['mode' => 'internal']]);
});
