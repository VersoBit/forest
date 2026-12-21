<?php

namespace Forest\Databases\Application;

use Forest\Builds\Contracts\ImageRegistry;
use Forest\Databases\Domain\Models\DatabaseInstance;

/**
 * Scoped pull credentials for an instance's image when its major has an explicit registry override pointing at the
 * built-in registry (FOREST_DB_IMAGE_REGISTRY_<ENGINE>_<MAJOR> equal to FOREST_REGISTRY_URL). The default registry,
 * even when it is the built-in one, and any image that is not exactly the expected reference get nothing: the credential
 * is never issued implicitly.
 */
final class ImagePullCredentials
{
    public function __construct(private readonly ImageRegistry $registry) {}

    /**
     * @return ?array{server: string, username: string, password: string}
     */
    public function forInstance(DatabaseInstance $instance): ?array
    {
        $registry = $instance->engine->registryOverride($instance->version);

        if ($registry === null || $registry !== $this->registry->url()
            || $instance->image !== $instance->engine->imageIn($registry, $instance->version)) {
            return null;
        }

        return $this->registry->pullCredential($instance->engine->repository(), $instance->image);
    }
}
