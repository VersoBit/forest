<?php

use Forest\Deployments\Application\Actions\TriggerDeployment;
use Forest\Deployments\Application\Health\SiteHealthProbe;
use Forest\Deployments\Domain\Enums\Trigger;
use Forest\Deployments\Domain\Models\Deployment;
use Forest\Deployments\Domain\Models\SiteSettings;
use Forest\Edge\Contracts\TlsMode;
use Forest\Sites\Contracts\SiteDirectory;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/../Support/helpers.php';

/**
 * Deploys through every phase and returns the (single) health check request with its client options.
 *
 * @return array{url: string, options: array<string, mixed>}
 */
function health_request(DeployWorld $world): array
{
    app(TriggerDeployment::class)(app(SiteDirectory::class)->find($world->site->id), Trigger::Manual);
    $world->builds->succeed();
    deploy_run_all($world->agents);

    $requests = $GLOBALS['deploy_http_requests'];
    expect($requests)->toHaveCount(1);

    return $requests[0];
}

it('verifies ACME certificates on the primary domain, resolved to the server', function () {
    $world = deploy_world();
    $world->edge->domains[$world->site->id] = ['shop.example.com'];

    $r = health_request($world);

    expect($r['url'])->toStartWith('https://shop.example.com/')
        ->and($r['options']['verify'])->toBeTrue()
        ->and($r['options']['curl'][CURLOPT_RESOLVE])->toBe(['shop.example.com:443:203.0.113.1']);
});

it('does not verify internal-CA or uploaded certificates', function (TlsMode $mode) {
    $world = deploy_world();
    $world->edge->domains[$world->site->id] = ['shop.internal'];
    $world->edge->domainTls['shop.internal'] = $mode;

    expect(health_request($world)['options']['verify'])->toBeFalse();
})->with([TlsMode::Internal, TlsMode::Custom]);

it('uses plain HTTP on port 80 when TLS is off', function () {
    $world = deploy_world();
    $world->edge->domains[$world->site->id] = ['intranet.lan'];
    $world->edge->domainTls['intranet.lan'] = TlsMode::Off;

    $r = health_request($world);

    expect($r['url'])->toStartWith('http://intranet.lan/')
        ->and($r['options']['curl'][CURLOPT_RESOLVE])->toBe(['intranet.lan:80:203.0.113.1']);
});

it('follows the configured TLS of hosted test domains', function () {
    $world = deploy_world(site: ['test_domain_enabled' => true]);
    $world->edge->testDomainTlsMode = TlsMode::Internal;
    config(['sites.test_domain' => 'sites.forest.test']);

    $r = health_request($world);

    expect($r['url'])->toContain('.sites.forest.test/')->and($r['options']['verify'])->toBeFalse();
});

/**
 * Deploys through every phase; returns every health check request and the deployment's final status.
 *
 * @return array{0: list<array{url: string, options: array<string, mixed>}>, 1: string}
 */
function health_requests(DeployWorld $world): array
{
    $deployment = app(TriggerDeployment::class)(app(SiteDirectory::class)->find($world->site->id), Trigger::Manual);
    $world->builds->succeed();
    deploy_run_all($world->agents);

    return [$GLOBALS['deploy_http_requests'], $deployment->refresh()->status->value];
}

it('falls back to the next domain when the primary gets no HTTP answer on the server (per-server DNS)', function () {
    $world = deploy_world();
    $world->edge->domains[$world->site->id] = ['api.18-194-183-232.sslip.io', 'api.63-182-218-247.sslip.io'];
    $GLOBALS['deploy_http'] = ['https://api.18-194-183-232.sslip.io/' => 0];

    [$requests, $status] = health_requests($world);

    expect(array_column($requests, 'url'))->toBe(['https://api.18-194-183-232.sslip.io/up', 'https://api.63-182-218-247.sslip.io/up'])
        ->and($requests[1]['options']['curl'][CURLOPT_RESOLVE])->toBe(['api.63-182-218-247.sslip.io:443:203.0.113.1'])
        ->and($status)->toBe('succeeded');
});

it('never skips over an application error on the primary domain', function () {
    $world = deploy_world();
    $world->edge->domains[$world->site->id] = ['shop.example.com', 'www.shop.example.com'];
    $GLOBALS['deploy_http'] = ['https://shop.example.com/' => 500];
    SiteSettings::for(app(SiteDirectory::class)->find($world->site->id))->forceFill(['health_retries' => 1])->save();

    [$requests, $status] = health_requests($world);

    expect(array_column($requests, 'url'))->toBe(['https://shop.example.com/up'])->and($status)->toBe('failed');
});

it('checks load-balancer backends over plain HTTP when HTTPS gets no answer', function () {
    $world = deploy_world();
    $world->edge->domains[$world->site->id] = ['shop.example.com'];
    $GLOBALS['deploy_http'] = ['https://shop.example.com/' => 0];

    [$requests, $status] = health_requests($world);

    expect(array_column($requests, 'url'))->toBe(['https://shop.example.com/up', 'http://shop.example.com/up'])
        ->and($requests[1]['options']['curl'][CURLOPT_RESOLVE])->toBe(['shop.example.com:80:203.0.113.1'])
        ->and($status)->toBe('succeeded');
});

it('fails with every attempt in the message when nothing answers', function () {
    $world = deploy_world();
    $world->edge->domains[$world->site->id] = ['shop.example.com'];
    $GLOBALS['deploy_http'] = ['https://shop.example.com/' => 0, 'http://shop.example.com/' => 0];
    SiteSettings::for(app(SiteDirectory::class)->find($world->site->id))->forceFill(['health_retries' => 1])->save();

    [, $status] = health_requests($world);

    $deployment = Deployment::query()->latest('id')->firstOrFail();
    expect($status)->toBe('failed')
        ->and($deployment->error)->toContain('https://shop.example.com/')->toContain('http://shop.example.com/');
});

it('tries the private address when nothing answers on the public one (web ports closed to the internet)', function () {
    $world = deploy_world();
    $world->servers[0]->forceFill(['private_ipv4' => '10.0.0.5'])->save();
    $world->edge->domains[$world->site->id] = ['shop.example.com'];
    $GLOBALS['deploy_http'] = ['via 203.0.113.1' => 0];

    [$requests, $status] = health_requests($world);

    expect(array_column($requests, 'url'))->toBe(['https://shop.example.com/up', 'http://shop.example.com/up', 'https://shop.example.com/up'])
        ->and($requests[2]['options']['curl'][CURLOPT_RESOLVE])->toBe(['shop.example.com:443:10.0.0.5'])
        ->and($status)->toBe('succeeded');

    [$healthy, $message] = app(SiteHealthProbe::class)->probe($world->site->id, $world->servers[0]->id, ['path' => '/up']);

    expect($healthy)->toBeTrue()
        ->and($message)->toStartWith('GET https://shop.example.com/up via 10.0.0.5 (private) → 200')
        ->and($message)->toContain('via 203.0.113.1 failed');
});

it('never tries the private address after an answer on the public one', function () {
    $world = deploy_world();
    $world->servers[0]->forceFill(['private_ipv4' => '10.0.0.5'])->save();
    $world->edge->domains[$world->site->id] = ['shop.example.com'];
    $GLOBALS['deploy_http'] = ['via 203.0.113.1' => 500];

    [$healthy, $message] = app(SiteHealthProbe::class)->probe($world->site->id, $world->servers[0]->id, ['path' => '/up']);

    expect($healthy)->toBeFalse()
        ->and(array_column($GLOBALS['deploy_http_requests'], 'url'))->toBe(['https://shop.example.com/up'])
        ->and($message)->not->toContain('10.0.0.5');
});

it('fails on an application error on the private address', function () {
    $world = deploy_world();
    $world->servers[0]->forceFill(['private_ipv4' => '10.0.0.5'])->save();
    $world->edge->domains[$world->site->id] = ['shop.example.com'];
    $GLOBALS['deploy_http'] = ['via 203.0.113.1' => 0, 'via 10.0.0.5' => 500];

    [$healthy, $message] = app(SiteHealthProbe::class)->probe($world->site->id, $world->servers[0]->id, ['path' => '/up']);

    expect($healthy)->toBeFalse()
        ->and($message)->toStartWith('GET https://shop.example.com/up via 10.0.0.5 (private) → 500');
});

it('checks a server without a public address on its private one', function () {
    $world = deploy_world();
    $world->servers[0]->forceFill(['ipv4' => null, 'private_ipv4' => '10.0.0.5'])->save();
    $world->edge->domains[$world->site->id] = ['shop.example.com'];

    [$healthy, $message] = app(SiteHealthProbe::class)->probe($world->site->id, $world->servers[0]->id, ['path' => '/up']);

    expect($healthy)->toBeTrue()
        ->and($GLOBALS['deploy_http_requests'][0]['options']['curl'][CURLOPT_RESOLVE])->toBe(['shop.example.com:443:10.0.0.5'])
        ->and($message)->toContain('via 10.0.0.5 (private)');
});

it('never falls back to the private address in managed mode (a custom server reports it)', function () {
    config(['controlplane.managed' => true]);
    $world = deploy_world();
    $world->servers[0]->forceFill(['private_ipv4' => '10.0.0.5'])->save();
    $world->edge->domains[$world->site->id] = ['shop.example.com'];
    $GLOBALS['deploy_http'] = ['via 203.0.113.1' => 0];

    [$healthy, $message] = app(SiteHealthProbe::class)->probe($world->site->id, $world->servers[0]->id, ['path' => '/up']);

    expect($healthy)->toBeFalse()
        ->and($message)->not->toContain('10.0.0.5');
});

function health_header(array $request, string $name): array
{
    foreach ($request['headers'] as $key => $values) {
        if (strcasecmp($key, $name) === 0) {
            return array_values((array) $values);
        }
    }

    return [];
}

function origin_pull_world(string $host = 'shop.example.com'): DeployWorld
{
    $world = deploy_world();
    config(['edge.origin_pull_client_cas' => [$host => '/etc/forest/trust/origin-pull.pem']]);
    $world->edge->domains[$world->site->id] = [$host];
    $world->servers[0]->forceFill(['private_ipv4' => '10.0.0.5'])->save();

    return $world;
}

it('checks origin-pull protected hosts through the public edge with strict TLS and a cache-busting probe', function () {
    $world = origin_pull_world();

    [$requests, $status] = health_requests($world);

    expect($status)->toBe('succeeded')
        ->and($requests)->toHaveCount(1)
        ->and($requests[0]['url'])->toMatch('#^https://shop\.example\.com/up\?forest_probe=[0-9a-f]{24}$#')
        ->and($requests[0]['options'])->not->toHaveKey('curl')
        ->and($requests[0]['options']['verify'])->toBeTrue()
        ->and($requests[0]['options']['allow_redirects'] ?? false)->toBeFalse()
        ->and(health_header($requests[0], 'User-Agent'))->toBe(['Forest-HealthCheck/1'])
        ->and(health_header($requests[0], 'Cache-Control'))->toBe(['no-cache'])
        ->and(health_header($requests[0], 'CF-Access-Client-Id'))->toBe([])
        ->and(health_header($requests[0], 'CF-Access-Client-Secret'))->toBe([]);
});

it('appends the cache-busting probe param after an existing query string', function () {
    $world = origin_pull_world();
    $GLOBALS['deploy_http_requests'] = [];

    [$healthy, $message] = app(SiteHealthProbe::class)->probe($world->site->id, $world->servers[0]->id, ['path' => '/up?check=1']);

    expect($healthy)->toBeTrue()
        ->and($GLOBALS['deploy_http_requests'][0]['url'])->toMatch('#^https://shop\.example\.com/up\?check=1&forest_probe=[0-9a-f]{24}$#')
        ->and($message)->toContain('via public edge → 200');
});

it('fails closed for origin-pull routes on multi-server sites', function () {
    $world = deploy_world(servers: 2);
    config(['edge.origin_pull_client_cas' => ['shop.example.com' => '/etc/forest/trust/origin-pull.pem']]);
    $world->edge->domains[$world->site->id] = ['shop.example.com'];
    SiteSettings::for(app(SiteDirectory::class)->find($world->site->id))->forceFill(['health_retries' => 1])->save();

    [$requests, $status] = health_requests($world);

    expect($requests)->toBe([])
        ->and($status)->toBe('failed')
        ->and(Deployment::query()->latest('id')->firstOrFail()->error)->toContain('A public origin-pull route cannot attest an individual server in a multi-server site.');

    [$healthy, $message] = app(SiteHealthProbe::class)->probe($world->site->id, $world->servers[0]->id, ['path' => '/up']);
    expect($healthy)->toBeFalse()
        ->and($message)->toBe('A public origin-pull route cannot attest an individual server in a multi-server site.');
});

it('sends both Cloudflare Access headers only for the exact host and a nonempty pair', function () {
    $world = origin_pull_world();
    $probe = app(SiteHealthProbe::class);

    config(['deployments.health_access' => ['host' => 'shop.example.com', 'client_id' => 'access-id-123', 'client_secret' => 'access-secret-456']]);
    $GLOBALS['deploy_http_requests'] = [];
    [$healthy] = $probe->probe($world->site->id, $world->servers[0]->id, ['path' => '/up']);
    expect($healthy)->toBeTrue()
        ->and(health_header($GLOBALS['deploy_http_requests'][0], 'CF-Access-Client-Id'))->toBe(['access-id-123'])
        ->and(health_header($GLOBALS['deploy_http_requests'][0], 'CF-Access-Client-Secret'))->toBe(['access-secret-456']);

    // One credential missing: neither header is sent.
    config(['deployments.health_access' => ['host' => 'shop.example.com', 'client_id' => 'access-id-123', 'client_secret' => '']]);
    $GLOBALS['deploy_http_requests'] = [];
    [$healthy] = $probe->probe($world->site->id, $world->servers[0]->id, ['path' => '/up']);
    expect($healthy)->toBeTrue()
        ->and(health_header($GLOBALS['deploy_http_requests'][0], 'CF-Access-Client-Id'))->toBe([])
        ->and(health_header($GLOBALS['deploy_http_requests'][0], 'CF-Access-Client-Secret'))->toBe([]);

    // A different host never receives the credentials.
    config(['deployments.health_access' => ['host' => 'other.example.com', 'client_id' => 'access-id-123', 'client_secret' => 'access-secret-456']]);
    $GLOBALS['deploy_http_requests'] = [];
    [$healthy] = $probe->probe($world->site->id, $world->servers[0]->id, ['path' => '/up']);
    expect($healthy)->toBeTrue()
        ->and(health_header($GLOBALS['deploy_http_requests'][0], 'CF-Access-Client-Id'))->toBe([]);
});

it('checks a compose public service through the public edge when its primary domain uses origin pull', function () {
    $world = deploy_world(site: [
        'runtime' => 'compose', 'build_mode' => 'docker', 'framework' => 'docker', 'php_version' => null,
        'compose_source' => 'inline', 'compose_file' => null, 'deploy_script' => '', 'app_port' => 3000,
        'test_domain_enabled' => false,
        'public_services' => [
            ['service' => 'app', 'port' => 8080, 'domain' => null, 'host_port' => 3000, 'health_check_path' => '/up'],
            ['service' => 'admin', 'port' => 9000, 'domain' => null, 'host_port' => 3001, 'health_check_path' => '/admin-up'],
        ],
    ]);
    config(['edge.origin_pull_client_cas' => ['admin.example.com' => '/etc/forest/trust/origin-pull.pem']]);
    $world->edge->domains[$world->site->id] = ['app.example.com'];
    $world->edge->domains[$world->site->id.':admin'] = ['admin.example.com'];
    $GLOBALS['deploy_http_requests'] = [];

    [$healthy, $message] = app(SiteHealthProbe::class)->probe($world->site->id, $world->servers[0]->id, ['path' => '/up']);

    expect($healthy)->toBeTrue()
        ->and($GLOBALS['deploy_http_requests'])->toHaveCount(2)
        ->and($GLOBALS['deploy_http_requests'][1]['url'])->toMatch('#^https://admin\.example\.com/admin-up\?forest_probe=[0-9a-f]{24}$#')
        ->and($GLOBALS['deploy_http_requests'][1]['options'])->not->toHaveKey('curl')
        ->and($GLOBALS['deploy_http_requests'][1]['options']['verify'])->toBeTrue()
        ->and($message)->toContain('[admin] GET https://admin.example.com/admin-up?forest_probe=')
        ->and($message)->toContain('via public edge → 200');
});

it('keeps an exact host ordinary under a wildcard origin-pull configuration', function () {
    $world = deploy_world();
    config(['edge.origin_pull_client_cas' => ['*.wild.example.com' => '/etc/forest/trust/origin-pull.pem']]);
    $world->edge->domains[$world->site->id] = ['api.wild.example.com'];
    $GLOBALS['deploy_http_requests'] = [];

    [$healthy, $message] = app(SiteHealthProbe::class)->probe($world->site->id, $world->servers[0]->id, ['path' => '/up']);

    expect($healthy)->toBeTrue()
        ->and($GLOBALS['deploy_http_requests'])->toHaveCount(1)
        ->and($GLOBALS['deploy_http_requests'][0]['options']['curl'][CURLOPT_RESOLVE])->toBe(['api.wild.example.com:443:203.0.113.1'])
        ->and($message)->not->toContain('via public edge');
});

it('checks a single-target origin-pull route through the public edge without a server probe IP', function () {
    $world = deploy_world();
    $world->servers[0]->forceFill(['ipv4' => null, 'private_ipv4' => null])->save();
    config(['edge.origin_pull_client_cas' => ['shop.example.com' => '/etc/forest/trust/origin-pull.pem']]);
    $world->edge->domains[$world->site->id] = ['shop.example.com'];
    $GLOBALS['deploy_http_requests'] = [];

    [$healthy, $message] = app(SiteHealthProbe::class)->probe($world->site->id, $world->servers[0]->id, ['path' => '/up']);

    expect($healthy)->toBeTrue()
        ->and($GLOBALS['deploy_http_requests'])->toHaveCount(1)
        ->and($GLOBALS['deploy_http_requests'][0]['url'])->toMatch('#^https://shop\.example\.com/up\?forest_probe=[0-9a-f]{24}$#')
        ->and($GLOBALS['deploy_http_requests'][0]['options'])->not->toHaveKey('curl')
        ->and($GLOBALS['deploy_http_requests'][0]['options']['verify'])->toBeTrue()
        ->and($message)->toContain('via public edge → 200');

    // Non-AOP sites keep the NO_ADDRESS refusal when the server has no probe IP.
    config(['edge.origin_pull_client_cas' => (object) []]);
    $GLOBALS['deploy_http_requests'] = [];
    [$healthy, $message] = app(SiteHealthProbe::class)->probe($world->site->id, $world->servers[0]->id, ['path' => '/up']);

    expect($healthy)->toBeFalse()
        ->and($message)->toBe(SiteHealthProbe::NO_ADDRESS)
        ->and($GLOBALS['deploy_http_requests'])->toBe([]);
});

it('keeps multi-server refusal for origin-pull routes without a server probe IP', function () {
    $world = deploy_world(servers: 2);
    foreach ($world->servers as $server) {
        $server->forceFill(['ipv4' => null, 'private_ipv4' => null])->save();
    }
    config(['edge.origin_pull_client_cas' => ['shop.example.com' => '/etc/forest/trust/origin-pull.pem']]);
    $world->edge->domains[$world->site->id] = ['shop.example.com'];
    $GLOBALS['deploy_http_requests'] = [];

    [$healthy, $message] = app(SiteHealthProbe::class)->probe($world->site->id, $world->servers[0]->id, ['path' => '/up']);

    expect($healthy)->toBeFalse()
        ->and($message)->toBe(SiteHealthProbe::ORIGIN_PULL_MULTI_SERVER)
        ->and($GLOBALS['deploy_http_requests'])->toBe([]);
});

it('validates the AOP health path and never exposes credentials in errors', function () {
    $world = origin_pull_world();
    config(['deployments.health_access' => ['host' => 'shop.example.com', 'client_id' => 'access-id-123', 'client_secret' => 'super-secret-token']]);
    $probe = app(SiteHealthProbe::class);

    foreach (['@evil.example/up', '/up#fragment', '/up\\evil', "bad\n"] as $bad) {
        $GLOBALS['deploy_http_requests'] = [];
        [$healthy, $message] = $probe->probe($world->site->id, $world->servers[0]->id, ['path' => $bad]);

        expect($healthy)->toBeFalse()
            ->and($message)->toContain('Invalid health check path')
            ->and($message)->not->toContain('super-secret-token')
            ->and($GLOBALS['deploy_http_requests'])->toBe([]);
    }

    Http::fake(fn () => throw new ConnectionException('failed with super-secret-token and access-id-123'));
    [$healthy, $message] = $probe->probe($world->site->id, $world->servers[0]->id, ['path' => '/up']);

    expect($healthy)->toBeFalse()
        ->and($message)->not->toContain('super-secret-token')
        ->and($message)->not->toContain('access-id-123')
        ->and($message)->toContain('[redacted]');
});
