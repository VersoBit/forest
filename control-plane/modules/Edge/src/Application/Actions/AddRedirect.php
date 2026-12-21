<?php

namespace Forest\Edge\Application\Actions;

use Forest\Edge\Application\EdgeChanges;
use Forest\Edge\Domain\Models\Redirect;
use Forest\Identity\Contracts\AuditLog;
use Forest\Sites\Contracts\Data\SiteData;

final class AddRedirect
{
    public function __construct(
        private readonly EdgeChanges $changes,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @param  ?string  $service  public service of a compose site (null: every route of the site)
     */
    public function __invoke(SiteData $site, string $from, string $to, int $status, ?string $service = null): Redirect
    {
        $redirect = Redirect::query()->create([
            'site_id' => $site->id,
            'compose_service' => $service,
            'from' => $from,
            'to' => $to,
            'status' => $status,
            'position' => (int) Redirect::query()->where('site_id', $site->id)->max('position') + 1,
        ]);

        $this->audit->record('edge.redirect_added', 'site', $site->id, array_filter(['from' => $from, 'to' => $to, 'status' => $status, 'service' => $service]), $site->organizationId);
        $this->changes->siteChanged($site->id);

        return $redirect;
    }
}
