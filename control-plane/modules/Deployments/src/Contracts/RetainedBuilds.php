<?php

namespace Forest\Deployments\Contracts;

/**
 * Build ids that must keep their artifacts regardless of per-site count or age retention: builds referenced by a
 * pending or active release, or by a queued / waiting / building / deploying deployment.
 */
interface RetainedBuilds
{
    /**
     * @return list<string>
     */
    public function protectedBuildIds(?string $siteId = null): array;
}
