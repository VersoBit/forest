<?php

namespace Forest\Edge\Contracts;

use Forest\Edge\Contracts\Data\DomainData;
use Forest\Fleet\Contracts\Data\CommandHandle;

/**
 * Edge (Caddy / FrankenPHP) routing for other modules.
 */
interface EdgeRoutes
{
    /**
     * The full edge.caddy.apply payload for a server, compiled from every site routed through it
     * (sites targeting it and sites it load-balances). Always valid against the command schema.
     *
     * @return array<string, mixed>
     */
    public function compile(string $serverId): array;

    /**
     * Compile and dispatch edge.caddy.apply now. Returns null when the server already runs (or is about
     * to run) an identical config and $force is false.
     */
    public function apply(string $serverId, bool $force = false): ?CommandHandle;

    /** Queue a debounced apply for each server (coalesces bursts of changes into one command). */
    public function schedule(string ...$serverIds): void;

    /**
     * Record the upstream a site's container now listens on for a server (from the deploy.container.swap
     * result), so every later compiled config keeps it. Schedules an apply when it changed.
     */
    public function recordUpstream(string $siteId, string $serverId, string $upstream): void;

    /**
     * The edge.caddy.apply route id of a site (deploy.container.swap `edge_route_id`).
     */
    public function routeId(string $siteId): string;

    /**
     * Domains of a site's own route (primary first), or of one public service of a compose site.
     *
     * @param  ?string  $service  compose service (null / the primary service: the site's own route)
     * @return list<DomainData>
     */
    public function domainsFor(string $siteId, ?string $service = null): array;

    /**
     * TLS used for hosted test domains (<slug>.<FOREST_TEST_DOMAIN>): Auto (ACME) or Internal.
     */
    public function testDomainTls(): TlsMode;

    /**
     * Whether requests for host require an authenticated origin-pull client certificate at the edge
     * (edge.origin_pull_client_cas).
     */
    public function originPullProtected(string $host): bool;

    /**
     * Whether the server's applied edge config — or one dispatched and not settled yet — reverse-proxies the site
     * to its Octane server (Processes waits for false before stopping a switched-off Octane).
     */
    public function proxiesToOctane(string $siteId, string $serverId): bool;
}
