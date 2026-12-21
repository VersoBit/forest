<?php

namespace Forest\Sites\Infrastructure;

use Forest\Sites\Application\Actions\CreateSite;
use Forest\Sites\Application\Actions\DeleteSite;
use Forest\Sites\Application\Actions\DuplicateSite;
use Forest\Sites\Application\OctanePorts;
use Forest\Sites\Contracts\Data\CreatedSite;
use Forest\Sites\Contracts\Data\SitePlacement;
use Forest\Sites\Contracts\SecretVariables;
use Forest\Sites\Contracts\SiteFactory;
use Forest\Sites\Domain\Models\Site;
use Forest\Sites\Http\Requests\StoreSiteRequest;
use Forest\Volumes\Contracts\ServiceVolumes;
use Forest\Volumes\Contracts\VolumeMounts;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ActionSiteFactory implements SiteFactory
{
    public function create(string $organizationId, ?string $userId, array $data, ?SitePlacement $placement = null): CreatedSite
    {
        $validated = Validator::make($data, StoreSiteRequest::rulesFor($organizationId), StoreSiteRequest::errorMessages())->validate();

        $create = app(CreateSite::class);
        $site = $create($organizationId, $userId, $validated, $placement);

        return new CreatedSite($site->toData(), array_values($create->warnings));
    }

    public function duplicate(string $siteId, array $overrides = [], ?SitePlacement $placement = null, ?string $userId = null): CreatedSite
    {
        $source = Site::query()->find($siteId) ?? throw ValidationException::withMessages(['site_id' => 'Unknown site.']);

        if (isset($overrides['name'])) {
            $rules = StoreSiteRequest::rulesFor($source->organization_id);
            Validator::make($overrides, ['name' => $rules['name']], StoreSiteRequest::errorMessages())->validate();
        }

        $create = app(CreateSite::class);
        $site = (new DuplicateSite($create, app(OctanePorts::class), app(ServiceVolumes::class), app(VolumeMounts::class), app(SecretVariables::class)))($source, $overrides, $placement, $userId);

        return new CreatedSite($site->toData(), array_values($create->warnings));
    }

    public function delete(string $siteId, array $deleteVolumeIds = [], ?string $actorId = null): void
    {
        if ($site = Site::query()->find(strtolower($siteId))) {
            app(DeleteSite::class)($site, deleteVolumeIds: $deleteVolumeIds, actorId: $actorId);
        }
    }
}
