<?php

namespace Forest\Edge\Application\Actions;

use Forest\Edge\Application\CertificateInstaller;
use Forest\Edge\Application\EdgeChanges;
use Forest\Edge\Application\Jobs\SyncCloudflareDns;
use Forest\Edge\Domain\Models\Certificate;
use Forest\Edge\Domain\Models\LoadBalancer;
use Forest\Identity\Contracts\AuditLog;

final class RemoveLoadBalancer
{
    public function __construct(
        private readonly EdgeChanges $changes,
        private readonly CertificateInstaller $certificates,
        private readonly AuditLog $audit,
    ) {}

    public function __invoke(LoadBalancer $balancer): void
    {
        $balancer->delete();

        $this->audit->record('edge.load_balancer_removed', 'site', $balancer->site_id, ['server_id' => $balancer->server_id], $balancer->organization_id);

        foreach (Certificate::query()->where('site_id', $balancer->site_id)->get() as $certificate) {
            $this->certificates->sync($certificate);
        }

        $this->changes->siteChanged($balancer->site_id, [$balancer->server_id]);
        SyncCloudflareDns::site($balancer->site_id);
    }
}
