<?php

use Forest\Fleet\Application\PayloadCompatibility;
use Forest\Fleet\Contracts\AgentGateway;
use Forest\Fleet\Contracts\Exceptions\InvalidCommandPayload;
use Forest\Fleet\Domain\Models\Command;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/helpers.php';

beforeEach(function () {
    config(['fleet.ca_path' => sys_get_temp_dir().'/forest-ca-test']);
    [, $this->organization] = memberOf();
});

function compat_payload(): array
{
    return [
        'sites' => [
            ['id' => 'shop', 'domains' => ['shop.test'], 'kind' => 'static', 'root' => '/srv/shop', 'access_log' => 'shop'],
            ['id' => 'api', 'domains' => ['api.test'], 'kind' => 'static', 'root' => '/srv/api'],
        ],
    ];
}

function compat_protected_edge_payload(bool $fallback = false): array
{
    $site = [
        'id' => 'origin', 'domains' => ['origin.example.test'], 'kind' => 'static', 'root' => '/srv/origin',
        'tls' => ['mode' => 'acme', 'client_ca_file' => '/etc/forest/trust/origin.pem'],
    ];

    if ($fallback) {
        $site['shared_fallback_hosts'] = ['*.tenant.example.test'];
    }

    return ['sites' => [$site]];
}

it('strips optional fields an agent does not list in its features', function () {
    $serverId = strtolower((string) Str::ulid());
    fleet_enroll($this->organization->id, $serverId);

    $handle = app(AgentGateway::class)->dispatch($serverId, 'edge.caddy.apply', compat_payload());
    $sent = json_decode(Command::query()->findOrFail($handle->id)->payload, true);

    expect($sent['sites'][0])->not->toHaveKey('access_log')
        ->and($sent['sites'][0]['id'])->toBe('shop')
        ->and($sent['sites'][1])->toBe(['id' => 'api', 'domains' => ['api.test'], 'kind' => 'static', 'root' => '/srv/api']);

    $handle = app(AgentGateway::class)->dispatch($serverId, 'telemetry.configure', ['log_sources' => [['path' => '/x/*.log', 'kind' => 'app', 'multiline' => 'laravel']]]);
    expect(json_decode(Command::query()->findOrFail($handle->id)->payload, true)['log_sources'])->toBe([['path' => '/x/*.log']]);

    $handle = app(AgentGateway::class)->dispatch($serverId, 'telemetry.configure', ['sites' => [['slug' => 'shop', 'site_id' => '01JSQTE000000000000000000A', 'unix_user' => 'shop', 'runtime' => 'php-fpm']]]);
    expect(json_decode(Command::query()->findOrFail($handle->id)->payload, true)['sites'])->toBe([['slug' => 'shop', 'site_id' => '01JSQTE000000000000000000A']]);
});

it('keeps them for agents that support the feature', function () {
    $serverId = strtolower((string) Str::ulid());
    fleet_enroll($this->organization->id, $serverId, ['features' => ['edge.access_log', 'telemetry.log_kind', 'telemetry.workloads', 'telemetry.workloads.shared']]);

    $handle = app(AgentGateway::class)->dispatch($serverId, 'edge.caddy.apply', compat_payload());
    expect(json_decode(Command::query()->findOrFail($handle->id)->payload, true)['sites'][0]['access_log'])->toBe('shop');

    $handle = app(AgentGateway::class)->dispatch($serverId, 'telemetry.configure', ['log_sources' => [['path' => '/x/*.log', 'kind' => 'app', 'multiline' => 'laravel']]]);
    expect(json_decode(Command::query()->findOrFail($handle->id)->payload, true)['log_sources'][0])->toBe(['path' => '/x/*.log', 'kind' => 'app', 'multiline' => 'laravel']);

    $handle = app(AgentGateway::class)->dispatch($serverId, 'telemetry.configure', ['sites' => [['slug' => 'shop', 'site_id' => '01JSQTE000000000000000000A', 'unix_user' => 'shop', 'runtime' => 'php-fpm']]]);
    expect(json_decode(Command::query()->findOrFail($handle->id)->payload, true)['sites'][0])->toBe(['slug' => 'shop', 'site_id' => '01JSQTE000000000000000000A', 'unix_user' => 'shop', 'runtime' => 'php-fpm']);
});

it('sends query insights only to agents with database observability', function () {
    $document = fn () => json_decode('{"instance":{"id":"01hzyinst00000000000000001","query_insights":true},"password":"x"}');

    foreach (['db.instance.create', 'db.instance.update'] as $type) {
        expect((array) PayloadCompatibility::adapt($type, $document(), [])->instance)->not->toHaveKey('query_insights')
            ->and(PayloadCompatibility::adapt($type, $document(), ['db.observability'])->instance->query_insights)->toBeTrue();
    }

    $apply = fn () => json_decode('{"instance":{"id":"01hzyinst00000000000000001","query_insights":true},"apply_query_insights":true,"password":"x"}');
    expect((array) PayloadCompatibility::adapt('db.instance.update', $apply(), []))->not->toHaveKey('apply_query_insights')
        ->and(PayloadCompatibility::adapt('db.instance.update', $apply(), ['db.observability'])->apply_query_insights)->toBeTrue();
});

it('refuses protected edge payloads for unsupported agents at dispatch without queueing a weakened command', function () {
    $serverId = strtolower((string) Str::ulid());
    fleet_enroll($this->organization->id, $serverId);

    expect(fn () => app(AgentGateway::class)->dispatch($serverId, 'edge.caddy.apply', compat_protected_edge_payload()))
        ->toThrow(InvalidCommandPayload::class, 'edge.origin_pull_client_auth')
        ->and(fn () => app(AgentGateway::class)->dispatch($serverId, 'edge.caddy.apply', compat_protected_edge_payload(true)))
        ->toThrow(InvalidCommandPayload::class, 'edge.origin_pull_client_auth');
    expect(Command::query()->count())->toBe(0);

    $fallbackServerId = strtolower((string) Str::ulid());
    fleet_enroll($this->organization->id, $fallbackServerId, ['features' => ['edge.origin_pull_client_auth']]);

    expect(fn () => app(AgentGateway::class)->dispatch($fallbackServerId, 'edge.caddy.apply', compat_protected_edge_payload(true)))
        ->toThrow(InvalidCommandPayload::class, 'edge.shared_origin_fallback');
    expect(Command::query()->count())->toBe(0);
});

it('keeps protected edge payloads intact for capable agents and ordinary routes compatible', function () {
    $serverId = strtolower((string) Str::ulid());
    fleet_enroll($this->organization->id, $serverId, ['features' => ['edge.access_log', 'edge.origin_pull_client_auth', 'edge.shared_origin_fallback']]);

    $protected = compat_protected_edge_payload(true);
    $handle = app(AgentGateway::class)->dispatch($serverId, 'edge.caddy.apply', $protected);
    expect(json_decode(Command::query()->findOrFail($handle->id)->payload, true))
        ->toEqual($protected)
        ->and(json_decode(Command::query()->findOrFail($handle->id)->payload, true)['sites'][0]['tls']['client_ca_file'])
        ->toBe('/etc/forest/trust/origin.pem')
        ->and(json_decode(Command::query()->findOrFail($handle->id)->payload, true)['sites'][0]['shared_fallback_hosts'])
        ->toBe(['*.tenant.example.test']);

    $plainServerId = strtolower((string) Str::ulid());
    fleet_enroll($this->organization->id, $plainServerId, ['features' => ['edge.access_log']]);
    $plain = ['sites' => [['id' => 'plain', 'domains' => ['plain.test'], 'kind' => 'static', 'root' => '/srv/plain']]];
    $handle = app(AgentGateway::class)->dispatch($plainServerId, 'edge.caddy.apply', $plain);
    expect(json_decode(Command::query()->findOrFail($handle->id)->payload, true))->toEqual($plain);
});
