<?php

namespace Forest\Sites\Contracts;

/**
 * Deploy script vocabulary (ARCHITECTURE §5). Scripts are bash; Deployments expands the macros into
 * the matching deploy.* steps and exports the variables before running each section.
 */
final class DeployScript
{
    /** @var array<string, string> macro => what Deployments runs in its place */
    public const MACROS = [
        'FOREST_FETCH' => 'Download and unpack the built release into $FOREST_RELEASE_DIR and link shared paths',
        'FOREST_ACTIVATE' => 'Atomically point current/ at the new release (barrier across all servers)',
        'FOREST_RESTART_PROCS' => 'Restart queue workers, Horizon, daemons and FrankenPHP workers for the site',
    ];

    /** @var array<string, string> variable => description */
    public const VARIABLES = [
        'FOREST_SITE' => 'Site slug',
        'FOREST_SITE_ID' => 'Site id',
        'FOREST_SITE_ROOT' => 'Site root, e.g. /srv/forest/sites/shop',
        'FOREST_SHARED_DIR' => 'Shared directory (.env, storage, shared paths)',
        'FOREST_CURRENT_DIR' => 'The current symlink',
        'FOREST_RELEASE_DIR' => 'Directory of the release being deployed',
        'FOREST_RELEASE_ID' => 'Release id',
        'FOREST_DEPLOYMENT_ID' => 'Deployment id',
        'FOREST_TRIGGER' => 'What started the deployment: push, manual, api, rollback',
        'FOREST_COMMIT' => 'Commit SHA',
        'FOREST_COMMIT_AUTHOR' => 'Commit author',
        'FOREST_COMMIT_MESSAGE' => 'Commit message (first line)',
        'FOREST_BRANCH' => 'Branch',
        'FOREST_REPOSITORY' => 'Repository',
        'FOREST_PHP' => 'PHP CLI binary for the site PHP version',
        'FOREST_PHP_VERSION' => 'Site PHP version',
        'FOREST_NODE_VERSION' => 'Site Node version',
        'FOREST_SERVER_ID' => 'Server the script runs on',
        'FOREST_ROLE' => 'leader or member',
        'FOREST_IS_LEADER' => '1 on the leader (run migrations there), 0 elsewhere',
        'FOREST_WEB_DIR' => 'Web directory relative to the release',
    ];

    /**
     * Macros the script references.
     *
     * @return list<string>
     */
    public static function macrosIn(string $script): array
    {
        return array_values(array_filter(array_keys(self::MACROS), fn (string $macro) => preg_match('/\$\{?'.$macro.'\b/', $script) === 1));
    }
}
