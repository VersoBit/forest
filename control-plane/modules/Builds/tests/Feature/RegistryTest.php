<?php

use Forest\Builds\Application\Registry;

/*
 * The built-in registry address as forest-ctl / install.sh write it: registry.<domain>, with the HTTPS port when the
 * install does not use 443 (deploy/compose.yml passes FOREST_REGISTRY_URL).
 */

it('names images and credentials after the registry host, port included', function () {
    config([
        'builds.registry.url' => 'https://registry.forest.example.com:8443/',
        'builds.registry.namespace' => 'forest',
        'builds.registry.username' => 'forest',
        'builds.registry.password' => 'secret',
    ]);
    $registry = app(Registry::class);

    expect($registry->url())->toBe('registry.forest.example.com:8443')
        ->and($registry->image('shop', '01J9ZQ4N8V2M6R0T3W5Y7B9D1F'))->toBe('registry.forest.example.com:8443/forest/shop:01j9zq4n8v2m6r0t3w5y7b9d1f')
        ->and($registry->auth())->toBe(['server' => 'registry.forest.example.com:8443', 'username' => 'forest', 'password' => 'secret']);
});

it('sends no credentials until the install has them', function () {
    config(['builds.registry.url' => 'registry.forest.local', 'builds.registry.username' => '', 'builds.registry.password' => '']);

    expect(app(Registry::class)->auth())->toBeNull();
});

it('issues a pull-only credential for exactly one repository and its image', function () {
    config([
        'builds.registry.url' => 'registry.example.com',
        'builds.registry.username' => 'forest',
        'builds.registry.password' => 'secret',
    ]);
    $registry = app(Registry::class);
    $auth = $registry->pullCredential('forest-postgres', 'registry.example.com/forest-postgres:18');
    $grant = $registry->grant($auth['username'], $auth['password']);

    expect($auth['username'])->toBe('forest-scoped')
        ->and($grant['repositories'])->toBe(['forest-postgres'])
        ->and($grant['actions'])->toBe(['pull'])
        ->and($grant['exact'])->toBeTrue()
        ->and(Registry::allowed($grant, 'repository', 'forest-postgres', ['pull', 'push']))->toBe(['pull'])
        ->and(Registry::allowed($grant, 'repository', 'forest-postgres/other', ['pull']))->toBe([])
        ->and(Registry::allowed($grant, 'repository', 'forest-postgres-custom', ['pull']))->toBe([])
        ->and($registry->pullCredential('forest-postgres', 'registry.example.com/forest-postgres@sha256:'.str_repeat('a', 64)))->not->toBeNull()
        // Only the exact repository and reference: a longer repository, another registry or another tag gets nothing.
        ->and($registry->pullCredential('forest-postgres', 'registry.example.com/forest-postgres-custom:18'))->toBeNull()
        ->and($registry->pullCredential('forest-postgres', 'registry.example.com/forest-postgres-backup:18'))->toBeNull()
        ->and($registry->pullCredential('forest-postgres', 'ghcr.io/versobit/forest-postgres:18'))->toBeNull()
        ->and($registry->pullCredential('forest-postgres', 'registry.example.com/forest-mysql:18'))->toBeNull()
        // A repository ending in a newline is not a repository name.
        ->and($registry->pullCredential("forest-postgres\n", "registry.example.com/forest-postgres\n:18"))->toBeNull()
        ->and($registry->pullCredential('Forest/Postgres', 'registry.example.com/Forest/Postgres:18'))->toBeNull()
        ->and($registry->pullCredential('', 'registry.example.com/:18'))->toBeNull();
});

it('keeps sub-repositories for build and site credentials', function () {
    config([
        'builds.registry.url' => 'registry.example.com',
        'builds.registry.username' => 'forest',
        'builds.registry.password' => 'secret',
    ]);
    $registry = app(Registry::class);
    $auth = $registry->credentials(['forest/shop'], ['push'], 60);
    $grant = $registry->grant($auth['username'], $auth['password']);

    expect($grant['exact'])->toBeFalse()
        ->and(Registry::allowed($grant, 'repository', 'forest/shop/web', ['pull', 'push']))->toBe(['push']);
});
