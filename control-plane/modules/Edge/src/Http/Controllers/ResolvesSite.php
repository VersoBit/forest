<?php

namespace Forest\Edge\Http\Controllers;

use Forest\Identity\Contracts\CurrentOrganization;
use Forest\Identity\Contracts\OrganizationAccess;
use Forest\Projects\Contracts\ProjectDirectory;
use Forest\Projects\Contracts\ServiceKind;
use Forest\Sites\Contracts\Data\SiteData;
use Forest\Sites\Contracts\SiteDirectory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

trait ResolvesSite
{
    /**
     * The site of the current organization, 404 when it belongs elsewhere or the user may not view edge settings.
     */
    protected function site(Request $request, string $siteId, ?string $permission = null): SiteData
    {
        $site = app(SiteDirectory::class)->find($siteId);
        $access = app(OrganizationAccess::class);

        abort_if(
            $site === null
            || $site->organizationId !== app(CurrentOrganization::class)->id()
            || ! $access->can($request->user(), $site->organizationId, 'edge.view'),
            404,
        );

        if ($permission !== null) {
            $access->authorize($request->user(), $site->organizationId, $permission);
        }

        return $site;
    }

    /** A fetch() from the canvas service panel (JSON), as opposed to a browser / Inertia visit. */
    protected function wantsPanelJson(Request $request): bool
    {
        return $request->wantsJson() && $request->header('X-Inertia') === null;
    }

    /** The classic Domains / Routing pages moved into the panel's Settings → Networking section. */
    protected function toNetworking(SiteData $site): RedirectResponse
    {
        $panel = app(ProjectDirectory::class)->serviceUrl(ServiceKind::Site, $site->id, 'settings');

        return redirect($panel !== null ? "{$panel}/networking" : '/projects');
    }
}
