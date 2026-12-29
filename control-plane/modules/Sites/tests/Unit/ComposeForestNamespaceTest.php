<?php

use Forest\Sites\Infrastructure\Compose\YamlComposeInspector;

/*
 * A compose file never reaches into Forest's own containers, networks or labels: database containers sit on the
 * environment networks (forest-env-*), their secrets and spec hashes on forest.* labels.
 */

function compose_errors(string $yaml): array
{
    return (new YamlComposeInspector)->parse($yaml)->errors;
}

it('refuses Forest networks, whatever they are called in the file', function (string $networks) {
    $errors = compose_errors("services:\n  app:\n    image: nginx\n    networks: [db]\nnetworks:\n{$networks}");

    expect(implode(' ', $errors))->toContain("Forest's networks are not available to compose files");
})->with([
    'external by key' => "  forest-env-01hzyenv000000000000000001:\n    external: true\n",
    'external by name' => "  db:\n    external: true\n    name: forest-env-01hzyenv000000000000000001\n",
    'legacy external name' => "  db:\n    external:\n      name: forest-edge\n",
    'legacy external empty map' => "  forest-env-01hzyenv000000000000000001:\n    external: {}\n",
    'empty name with external true' => "  forest-edge:\n    name: \"\"\n    external: true\n",
    'empty name with legacy external name' => "  db:\n    name: \"\"\n    external:\n      name: forest-edge\n",
    'safe key with legacy external name' => "  safe:\n    name: \"\"\n    external:\n      name: forest-edge\n",
    'empty legacy external name by key' => "  forest-env-01hzyenv000000000000000001:\n    external:\n      name: \"\"\n",
    'own network named like one' => "  db:\n    name: forest-env-01hzyenv000000000000000001\n",
]);

it('refuses network_mode naming a Forest network, whatever the case', function (string $mode) {
    expect(implode(' ', compose_errors("services:\n  app:\n    image: nginx\n    network_mode: {$mode}\n")))
        ->toContain("Forest's networks are not available to compose files");
})->with([
    'underscore' => 'forest_backend',
    'hyphen' => 'forest-edge',
    'environment network' => 'forest-env-01hzyenv000000000000000001',
    'uppercase' => 'FOREST-env-123',
]);

it('allows non-Forest networks and built-in network modes', function (string $yaml) {
    expect(compose_errors($yaml))->toBe([]);
})->with([
    'empty name falls back to safe key' => "services:\n  app:\n    image: nginx\n    networks: [safe]\nnetworks:\n  safe:\n    name: \"\"\n    external: true\n",
    'legacy external with empty name falls back to safe key' => "services:\n  app:\n    image: nginx\nnetworks:\n  safe:\n    external:\n      name: \"\"\n",
    'non-Forest external network' => "services:\n  app:\n    image: nginx\n    networks: [proxy]\nnetworks:\n  proxy:\n    external:\n      name: traefik_proxy\n",
    'network_mode none' => "services:\n  app:\n    image: nginx\n    network_mode: none\n",
    'network_mode bridge' => "services:\n  app:\n    image: nginx\n    network_mode: bridge\n",
    'network_mode default' => "services:\n  app:\n    image: nginx\n    network_mode: default\n",
    'network_mode service of this file' => "services:\n  app:\n    image: nginx\n  sidecar:\n    image: busybox\n    network_mode: service:app\n",
]);

it('refuses namespaces of containers outside the stack, and service: names that are not in it', function () {
    expect(implode(' ', compose_errors("services:\n  app:\n    image: nginx\n    network_mode: container:forest-db-01hzyinst00000000000000001\n")))->toContain("shares another container's namespace")
        ->and(implode(' ', compose_errors("services:\n  app:\n    image: nginx\n    pid: container:abc\n")))->toContain("shares another container's namespace")
        ->and(implode(' ', compose_errors("services:\n  app:\n    image: nginx\n    network_mode: service:forest-db\n")))->toContain('names no service of this file')
        ->and(compose_errors("services:\n  app:\n    image: nginx\n  sidecar:\n    image: busybox\n    network_mode: service:app\n"))->toBe([]);
});

it('refuses forest.* labels set by the file, except the leader command and the environment network opt-out', function () {
    expect(implode(' ', compose_errors("services:\n  app:\n    image: nginx\n    labels:\n      forest.db.instance: 01hzyinst00000000000000001\n")))->toContain("sets Forest's labels (forest.db.instance)")
        ->and(implode(' ', compose_errors("services:\n  app:\n    image: nginx\n    labels: [\"forest.managed=true\"]\n")))->toContain('forest.managed')
        ->and(implode(' ', compose_errors("services:\n  app:\n    image: nginx\nvolumes:\n  data:\n    labels: {forest.volume.id: x}\n")))->toContain("Volume data sets Forest's labels")
        ->and(compose_errors("services:\n  app:\n    image: nginx\n    labels:\n      forest.deploy.leader_command: php artisan migrate --force\n      com.example.team: web\n"))->toBe([])
        ->and(compose_errors("services:\n  sandbox:\n    image: nginx\n    labels:\n      forest.environment_network: none\n"))->toBe([]);
});

it('refuses the control plane\'s volumes and volumes_from Forest containers', function (string $yaml, string $error) {
    expect(implode(' ', compose_errors($yaml)))->toContain($error);
})->with([
    'external by key' => ["services:\n  app:\n    image: nginx\n    volumes: [forest_pg-data:/data]\nvolumes:\n  forest_pg-data:\n    external: true\n", "Forest's own volumes are not available"],
    'external by name' => ["services:\n  app:\n    image: nginx\n    volumes: [db:/data]\nvolumes:\n  db:\n    external: true\n    name: forest_pg-data\n", 'Volume db is forest_pg-data'],
    'legacy external name' => ["services:\n  app:\n    image: nginx\n    volumes: [ca:/ca]\nvolumes:\n  ca:\n    external:\n      name: forest_forest-ca\n", 'Volume ca is forest_forest-ca'],
    'named like one' => ["services:\n  app:\n    image: nginx\n    volumes: [v:/v]\nvolumes:\n  v:\n    name: forest-vol-1\n", 'Volume v is forest-vol-1'],
    'volumes_from' => ["services:\n  app:\n    image: nginx\n    volumes_from: ['container:forest-postgres-1:ro']\n", "mounts a Forest container's volumes"],
]);

it('keeps volumes that only look alike', function () {
    expect(compose_errors("services:\n  app:\n    image: nginx\n    volumes: [forest:/data, forestdata:/x]\n    volumes_from: [db]\n  db:\n    image: postgres\nvolumes:\n  forest: {}\n  forestdata:\n    name: forestdata\n"))->toBe([]);
});
