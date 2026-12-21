<?php

namespace Forest\Builds\Contracts;

/**
 * The built-in image registry, for modules that run images from it (database images a server pulls). Only short-lived,
 * repository-scoped pull credentials are exposed: the operator credential stays inside Builds.
 */
interface ImageRegistry
{
    /** The registry host, without a scheme, or an empty string when none is configured. */
    public function url(): string;

    /**
     * Pull-only credentials for exactly $repository when $image is an image of it in this registry
     * (<url>/<repository>:tag or <url>/<repository>@sha256:…). Null when the registry is not configured, the image
     * belongs to another repository (including one sharing a prefix) or no credential can be issued.
     *
     * @return ?array{server: string, username: string, password: string}
     */
    public function pullCredential(string $repository, string $image): ?array;
}
