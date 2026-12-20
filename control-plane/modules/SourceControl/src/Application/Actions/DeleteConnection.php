<?php

namespace Forest\SourceControl\Application\Actions;

use Forest\Identity\Contracts\AuditLog;
use Forest\SourceControl\Contracts\Exceptions\SourceControlException;
use Forest\SourceControl\Contracts\SourceControlGateway;
use Forest\SourceControl\Domain\Models\Connection;
use Forest\SourceControl\Domain\Models\DeployKey;
use Forest\SourceControl\Domain\Models\Webhook;
use Forest\SourceControl\Events\ConnectionDeleted;
use Forest\SourceControl\Infrastructure\GitHubApp\GitHubAppResolver;
use Forest\SourceControl\Infrastructure\Providers\GitHubAppTokens;
use Forest\SourceControl\Infrastructure\Providers\GitHubClient;

/**
 * Disconnect: best-effort removal of webhooks and deploy keys at the provider (GitHub App connections: uninstall
 * the app from the account), then delete everything.
 */
final class DeleteConnection
{
    public function __construct(
        private readonly SourceControlGateway $gateway,
        private readonly AuditLog $audit,
        private readonly GitHubAppResolver $apps,
        private readonly GitHubAppTokens $tokens,
    ) {}

    public function __invoke(Connection $connection, bool $cleanUpProvider = true): void
    {
        if ($cleanUpProvider) {
            // The connection goes: pinned webhooks (previews) too.
            $connection->webhooks()->update(['pinned' => false]);
            $connection->webhooks()->get()->each(fn (Webhook $webhook) => $this->gateway->removeWebhook($connection->id, $webhook->repository));
            $connection->deployKeys()->get()->each(fn (DeployKey $key) => $this->gateway->removeDeployKey($key->id));

            if ($connection->isApp() && $connection->status !== 'disconnected' && ($app = $this->apps->forConnection($connection))) {
                try {
                    $this->tokens->deleteInstallation($app, $connection->installationId());
                } catch (SourceControlException) {
                    // Best effort: the installation may already be gone.
                }
            }
        }

        if ($connection->isApp()) {
            GitHubClient::forgetRepositories($connection->id);
        }

        $connection->delete();

        $this->audit->record('source_control.disconnected', 'source_control_connection', $connection->id, [
            'provider' => $connection->provider->value,
            'name' => $connection->name,
        ], $connection->organization_id);

        ConnectionDeleted::dispatch($connection->id, $connection->organization_id, $connection->provider->value);
    }
}
