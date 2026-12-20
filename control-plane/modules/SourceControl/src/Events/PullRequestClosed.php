<?php

namespace Forest\SourceControl\Events;

use Forest\SourceControl\Contracts\Data\PullRequestData;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A verified delivery: a pull request was merged, or closed without merging (Bitbucket: declined).
 */
final class PullRequestClosed
{
    use Dispatchable;

    public function __construct(
        public string $organizationId,
        public string $connectionId,
        public string $provider,
        public PullRequestData $pullRequest,
        public bool $merged,
    ) {}
}
