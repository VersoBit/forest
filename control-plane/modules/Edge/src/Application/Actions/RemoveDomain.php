<?php

namespace Forest\Edge\Application\Actions;

use Forest\Edge\Application\ComposeServiceDomains;
use Forest\Edge\Application\EdgeChanges;
use Forest\Edge\Domain\Models\Domain;
use Forest\Edge\Events\DomainRemoved;
use Forest\Identity\Contracts\AuditLog;
use Forest\Sites\Contracts\SiteDirectory;
use Illuminate\Support\Facades\DB;

final class RemoveDomain
{
    public function __construct(
        private readonly EdgeChanges $changes,
        private readonly AuditLog $audit,
        private readonly ComposeServiceDomains $services,
        private readonly SiteDirectory $sites,
    ) {}

    public function __invoke(Domain $domain): void
    {
        DB::transaction(function () use ($domain) {
            $domain->delete();

            if ($domain->is_primary) {
                // The next domain of the same route (the site's own, or the compose service's) becomes primary.
                $site = $this->sites->find($domain->site_id);
                $query = Domain::query()->where('site_id', $domain->site_id);
                ($site !== null ? ComposeServiceDomains::scope($query, $site, $domain->compose_service) : $query)
                    ->orderBy('created_at')->orderBy('id')->first()?->forceFill(['is_primary' => true])->save();
            }
        });

        $this->audit->record('edge.domain_removed', 'site', $domain->site_id, ['domain' => $domain->name], $domain->organization_id);

        DomainRemoved::dispatch($domain->id, $domain->site_id, $domain->organization_id, $domain->name);
        $this->changes->siteChanged($domain->site_id);
        $this->services->mirror($domain->site_id);
    }
}
