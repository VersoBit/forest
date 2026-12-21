<?php

use Forest\Deployments\Application\Actions\TriggerDeployment;
use Forest\Deployments\Domain\Enums\DeploymentStatus;
use Forest\Deployments\Domain\Enums\Trigger;
use Forest\Deployments\Domain\Models\Deployment;
use Forest\Projects\Application\Actions\LinkService;
use Forest\Projects\Contracts\ServiceKind;
use Forest\Servers\Contracts\ServerType;
use Forest\Servers\Domain\Models\Server;
use Forest\Sites\Contracts\SiteDirectory;
use Forest\Sites\Domain\Models\EnvironmentVersion;
use Forest\Sites\Domain\Models\Site;

require_once __DIR__.'/../Support/helpers.php';
require_once __DIR__.'/../../../Deployments/tests/Support/helpers.php';

/**
 * A DeployWorld whose site is placed in the default environment with the given variables as version 2.
 *
 * @param  array<string, string>  $variables
 */
function projects_deploy_world(array $variables): DeployWorld
{
    $world = deploy_world();
    $environment = projects_default_env($world->organization);
    app(LinkService::class)($environment, ServiceKind::Site, $world->site->id, 'web');

    EnvironmentVersion::query()->create([
        'site_id' => $world->site->id,
        'version' => 2,
        'variables' => $variables,
        'exposed' => ['DB_HOST'],
        'changed_keys' => [],
        'created_at' => now(),
    ]);

    return $world;
}

function projects_deploy(DeployWorld $world): Deployment
{
    $deployment = app(TriggerDeployment::class)(app(SiteDirectory::class)->find($world->site->id), Trigger::Manual);
    $world->builds->succeed();
    deploy_run_all($world->agents);

    return $deployment->refresh();
}

it('renders resolved references into the release .env and the deploy script environment', function () {
    $world = projects_deploy_world(['APP_KEY' => 'base64:k', 'DATABASE_URL' => '${{ shop.DATABASE_URL }}', 'DB_HOST' => '${{ shop.DB_HOST }}']);
    // A dedicated database server on the site's private network (DigitalOcean droplets of one credential and region).
    $vpc = ['provider' => 'digitalocean', 'provider_credential_id' => '01k6cccccccccccccccccccccc', 'region' => 'fra1'];
    $engineServer = databases_server($world->organization, ServerType::Database, $vpc);
    // Published on its private address: a site of its environment runs on another server.
    $instance = databases_instance($world->organization, 'postgresql', $engineServer, ['published_addresses' => [$engineServer->private_ipv4]]);
    Server::query()->whereIn('id', Site::query()->findOrFail($world->site->id)->serverIds())->update([...$vpc, 'private_ipv4' => '10.0.0.40']);
    [, , $engine] = projects_database($world->organization, 'shop', projects_default_env($world->organization), instance: $instance);
    $host = Server::query()->find($engine->server_id)->private_ipv4;

    $deployment = projects_deploy($world);

    $env = $world->agents->last('deploy.prepare')['payload']['env_file']['content'];

    expect($deployment->status)->toBe(DeploymentStatus::Succeeded)
        ->and($env)->toContain("DATABASE_URL=\"postgresql://shop_user:p%40ss%2Fword@{$host}:{$engine->host_port}/shop\"")
        ->toContain("DB_HOST={$host}")
        ->not->toContain('${{');

    $hooks = $world->agents->dispatched('deploy.hook');
    expect($hooks)->not->toBeEmpty()
        ->and((array) $hooks[0]['payload']['env'])->toMatchArray(['DB_HOST' => $host]);
});

it('fails the deployment with a clear error when a reference cannot be resolved', function () {
    $world = projects_deploy_world(['APP_KEY' => 'base64:k', 'DATABASE_URL' => '${{ missing.DATABASE_URL }}']);

    $deployment = projects_deploy($world);

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->error)->toContain('Unresolved variable references: DATABASE_URL: unknown service "missing" in ${{ missing.DATABASE_URL }}.')
        ->and($world->agents->dispatched('deploy.prepare'))->toBe([]);
});
