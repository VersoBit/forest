<?php

namespace Forest\Sites\Infrastructure;

use Forest\Sites\Domain\Models\Site;
use Forest\Sites\Domain\Models\SiteTarget;

/**
 * The static FOREST_* variables of a site on one server (deploy scripts and site commands).
 * Ids cross the agent boundary as upper-case ULIDs, matching telemetry resource attributes.
 */
final class SiteVariables
{
    /**
     * Upper-case ULID values of FOREST_*_ID variables (e.g. FOREST_DEPLOYMENT_ID supplied by Deployments).
     *
     * @param  array<string, string>  $variables
     * @return array<string, string>
     */
    public static function normalizeIds(array $variables): array
    {
        foreach ($variables as $key => $value) {
            if (preg_match('/^FOREST_[A-Z_]*ID$/', $key) === 1 && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $value) === 1) {
                $variables[$key] = strtoupper($value);
            }
        }

        return $variables;
    }

    /**
     * @return array<string, string>
     */
    public static function for(Site $site, string $serverId): array
    {
        /** @var ?SiteTarget $target */
        $target = $site->targets->firstWhere('server_id', $serverId);
        $leader = $target?->isLeader() ?? false;

        return array_filter([
            'FOREST_SITE' => $site->slug,
            'FOREST_SITE_ID' => strtoupper($site->id),
            'FOREST_SITE_ROOT' => $site->rootPath(),
            'FOREST_SHARED_DIR' => $site->rootPath().'/shared',
            'FOREST_CURRENT_DIR' => $site->currentPath(),
            'FOREST_BRANCH' => (string) $site->branch,
            'FOREST_REPOSITORY' => (string) $site->repository,
            'FOREST_PHP' => $site->runtime->isPhp() ? $site->phpBinary() : '',
            'FOREST_PHP_VERSION' => (string) $site->php_version,
            'FOREST_NODE_VERSION' => (string) $site->node_version,
            'FOREST_SERVER_ID' => strtoupper($serverId),
            'FOREST_ROLE' => $leader ? 'leader' : 'member',
            'FOREST_IS_LEADER' => $leader ? '1' : '0',
            'FOREST_WEB_DIR' => $site->web_directory,
        ], fn (string $value) => $value !== '');
    }
}
