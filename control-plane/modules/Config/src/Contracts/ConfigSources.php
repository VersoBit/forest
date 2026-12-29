<?php

namespace Forest\Config\Contracts;

/**
 * Whether a project follows a forest.yaml. Deployments asks it so push-to-deploy leaves those sites to Config.
 */
interface ConfigSources
{
    /** The site is a service of a project with an enabled config source. */
    public function managesSite(string $siteId): bool;
}
