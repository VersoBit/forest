<?php

namespace Forest\Functions\Application\Listeners;

use Forest\Functions\Application\FunctionStore;
use Forest\Sites\Events\SiteDeleted;

final class ForgetDeletedFunction
{
    public function __construct(private readonly FunctionStore $functions) {}

    public function handle(SiteDeleted $event): void
    {
        $this->functions->forget($event->siteId);
    }
}
