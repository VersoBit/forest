<?php

use Forest\Config\Application\Actions\ApproveRun;
use Forest\Config\Application\Runs\RiskSet;
use Forest\Config\Domain\Models\ConfigRun;
use Forest\Config\Domain\Models\ConfigSource;
use Forest\Identity\Contracts\Role;
use Forest\Projects\Application\Actions\LinkService;
use Forest\Projects\Contracts\ServiceKind;
use Forest\Projects\Domain\Models\Environment;
use Forest\SourceControl\Contracts\Data\CommitData;
use Forest\SourceControl\Events\PushReceived;

require_once __DIR__.'/../../../Deployments/tests/Support/helpers.php';
require_once __DIR__.'/../../../Projects/tests/Support/helpers.php';

final class ConfigWorld
{
    public function __construct(
        public DeployWorld $deploy,
        public Environment $environment,
        public ConfigSource $source,
    ) {}

    /** Put forest.yaml in the fake repository (every ref, or one ref). */
    public function file(string $yaml, ?string $ref = null): void
    {
        if ($ref === null) {
            $this->deploy->sourceControl->files['forest.yaml'] = $yaml;
        } else {
            $this->deploy->sourceControl->filesByRef[$ref]['forest.yaml'] = $yaml;
        }
    }

    /**
     * A verified push of $sha to $branch.
     *
     * @param  ?list<string>  $paths  the files the push changed (null: unknown)
     */
    public function push(string $sha, string $branch = 'main', ?array $paths = null): void
    {
        PushReceived::dispatch($this->deploy->organization->id, $this->source->source_connection_id, 'github', 'acme/shop', $branch,
            new CommitData($sha, "Commit {$sha}", 'Ada', 'ada@example.com'), 'ada', str_repeat('0', 39).'1', $paths);
    }

    /** Finish every build and agent command (deployments run to the end). */
    public function settle(): void
    {
        for ($i = 0; $i < 5; $i++) {
            foreach ($this->deploy->builds->builds as $id => $build) {
                if (! $build['status']->isTerminal()) {
                    $this->deploy->builds->succeed((string) $id);
                }
            }

            deploy_run_all($this->deploy->agents);
        }
    }
}

/**
 * A deployable site ("Shop", service `web`) in the default project's production environment, on web-1, with an
 * enabled config source on acme/shop.
 *
 * @param  array<string, mixed>  $site
 */
function config_world(array $site = [], int $servers = 1, bool $experimental = true, Role $role = Role::Owner, bool $actingAs = true): ConfigWorld
{
    $deploy = deploy_world($servers, ['push_to_deploy' => true, ...$site], $role, $actingAs);
    $environment = projects_default_env($deploy->organization);
    app(LinkService::class)($environment, ServiceKind::Site, $deploy->site->id, 'web');

    $source = ConfigSource::query()->create([
        'organization_id' => $deploy->organization->id,
        'project_id' => $environment->project_id,
        'source_connection_id' => array_key_first($deploy->sourceControl->connections),
        'repository' => 'acme/shop',
        'path' => 'forest.yaml',
        'enabled' => true,
        'experimental' => $experimental,
    ]);

    return new ConfigWorld($deploy, $environment, $source);
}

function config_sha(string $char): string
{
    return str_repeat($char, 40);
}

/** Approve a run as shown now (its stored plan's hash). */
function config_approve(ConfigRun $run, string $userId, ?string $comment = null): string
{
    return app(ApproveRun::class)($run, $userId, config_plan_hash($run), $comment);
}

function config_plan_hash(ConfigRun|string $run): string
{
    $run = is_string($run) ? ConfigRun::query()->findOrFail($run) : $run->refresh();

    return RiskSet::hash((array) ($run->plan['changes'] ?? []));
}
