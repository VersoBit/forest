<?php

namespace Forest\SourceControl\Application\Jobs;

use Forest\SourceControl\Contracts\Exceptions\SourceControlException;
use Forest\SourceControl\Domain\Models\Connection;
use Forest\SourceControl\Infrastructure\Providers\GitHubClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Re-list a GitHub App installation's repositories after access changed on GitHub, so pickers and the
 * repository count are current.
 */
final class RefreshInstallationRepositories implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public string $connectionId) {}

    public function handle(GitHubClient $github): void
    {
        $connection = Connection::query()->find($this->connectionId);

        if (! $connection || ! $connection->isApp() || $connection->status !== 'active') {
            return;
        }

        try {
            $github->installationRepositories($connection, fresh: true);
        } catch (SourceControlException) {
            // Listed again on the next picker load.
        }
    }
}
