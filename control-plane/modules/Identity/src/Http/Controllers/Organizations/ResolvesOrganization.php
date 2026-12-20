<?php

namespace Forest\Identity\Http\Controllers\Organizations;

use Forest\Identity\Contracts\CurrentOrganization;
use Forest\Identity\Domain\Models\Organization;

trait ResolvesOrganization
{
    protected function organization(): Organization
    {
        return Organization::query()->findOrFail(app(CurrentOrganization::class)->requireId());
    }
}
