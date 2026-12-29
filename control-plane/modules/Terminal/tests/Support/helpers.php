<?php

use Forest\Fleet\Contracts\Data\CommandHandle;
use Forest\Identity\Domain\Models\Organization;
use Forest\Servers\Domain\Models\Server;
use Forest\Sites\Contracts\BuildMode;
use Forest\Sites\Contracts\Data\LaravelSettings;
use Forest\Sites\Contracts\Framework;
use Forest\Sites\Contracts\SiteRuntime;
use Forest\Sites\Contracts\TargetRole;
use Forest\Sites\Contracts\TargetStatus;
use Forest\Sites\Domain\Models\Site;
use Forest\Sites\Domain\Models\SiteTarget;
use Forest\Terminal\Domain\Models\TerminalSession;
use Forest\Terminal\Infrastructure\RelayTokens;
use Tests\Support\FakeAgentGateway;

require_once __DIR__.'/../../../../tests/Support/FakeAgentGateway.php';

function terminal_server(Organization $organization, array $attributes = []): Server
{
    return Server::factory()->create(['organization_id' => $organization->id, 'name' => 'web-1', ...$attributes]);
}

/**
 * Open a session through the HTTP endpoint as the authenticated user.
 */
function terminal_open(Server $server, array $data = []): TerminalSession
{
    test()->post("/terminal/servers/{$server->id}/sessions", $data)->assertRedirect();

    return TerminalSession::query()->latest('id')->firstOrFail();
}

/**
 * @return array{handle: CommandHandle, payload: array<string, mixed>, timeout: int}
 */
function terminal_open_command(FakeAgentGateway $agents): array
{
    return $agents->last('terminal.open');
}

/**
 * @param  list<Server>  $servers  the first is the leader
 * @param  array<string, mixed>  $attributes
 */
function terminal_site(Organization|string $organization, array $servers, array $attributes = []): Site
{
    $site = Site::query()->create([
        'organization_id' => $organization instanceof Organization ? $organization->id : $organization,
        'name' => 'Shop',
        'slug' => 'shop',
        'runtime' => SiteRuntime::FrankenPhp,
        'build_mode' => BuildMode::Native,
        'framework' => Framework::Laravel,
        'php_version' => '8.4',
        'web_directory' => 'public',
        'unix_user' => 'shop',
        'isolated' => true,
        'deploy_script' => '$FOREST_FETCH',
        'laravel' => new LaravelSettings,
        ...$attributes,
    ]);

    foreach (array_values($servers) as $index => $server) {
        SiteTarget::query()->create([
            'site_id' => $site->id,
            'server_id' => $server->id,
            'role' => $index === 0 ? TargetRole::Leader : TargetRole::Member,
            'status' => TargetStatus::Ready,
        ]);
    }

    return $site->load('targets');
}

/** Verified claims of a relay token. */
function relay_claims(string $token): array
{
    [$body, $signature] = explode('.', $token);
    expect($signature)->toBe(rtrim(strtr(base64_encode(hash_hmac('sha256', $body, app(RelayTokens::class)->key(), true)), '+/', '-_'), '='));

    return json_decode(base64_decode(strtr($body, '-_', '+/')), true);
}
