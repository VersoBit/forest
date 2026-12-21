<?php

namespace Forest\SourceControl\Infrastructure\Providers;

use Forest\SourceControl\Contracts\ProviderType;
use Illuminate\Contracts\Container\Container;

class ProviderClients
{
    public function __construct(private readonly Container $container) {}

    public function for(ProviderType $provider): ProviderClient
    {
        return $this->container->make(match ($provider) {
            ProviderType::GitHub => GitHubClient::class,
            ProviderType::GitLab => GitLabClient::class,
            ProviderType::Bitbucket => BitbucketClient::class,
            ProviderType::Custom => CustomGitClient::class,
        });
    }
}
