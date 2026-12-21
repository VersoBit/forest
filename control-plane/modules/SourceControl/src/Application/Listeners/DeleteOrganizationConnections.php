<?php

namespace Forest\SourceControl\Application\Listeners;

use Forest\Identity\Events\OrganizationDeleted;
use Forest\SourceControl\Application\Actions\DeleteConnection;
use Forest\SourceControl\Application\Actions\DeleteGitHubApp;
use Forest\SourceControl\Domain\Models\Connection;
use Forest\SourceControl\Domain\Models\GitHubApp;
use Forest\SourceControl\Domain\Models\Push;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Tenant cleanup: registered GitHub Apps, connections, deploy keys, webhooks and the push log (provider clean-up is
 * best effort).
 */
final class DeleteOrganizationConnections implements ShouldQueue
{
    public function __construct(
        private readonly DeleteConnection $delete,
        private readonly DeleteGitHubApp $deleteApp,
    ) {}

    public function handle(OrganizationDeleted $event): void
    {
        GitHubApp::query()->where('organization_id', $event->organizationId)->each(fn (GitHubApp $app) => ($this->deleteApp)($app));
        Connection::query()->where('organization_id', $event->organizationId)->each(fn (Connection $connection) => ($this->delete)($connection));
        Push::query()->where('organization_id', $event->organizationId)->delete();
    }
}
