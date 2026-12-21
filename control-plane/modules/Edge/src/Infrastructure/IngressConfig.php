<?php

namespace Forest\Edge\Infrastructure;

use RuntimeException;

/**
 * Validation of the edge's operator-configured ingress maps (environment JSON). Maps are decoded as JSON objects by
 * the config file; values are checked here so malformed shapes fail closed before they reach the compiler or an agent.
 */
final class IngressConfig
{
    public const CLIENT_CA_PATH = '/^\/etc\/forest\/trust\/[a-z0-9][a-z0-9-]{0,62}\.pem\z/';

    public const HOSTNAME = '/^(?=.{1,253}\z)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/';

    public const WILDCARD = '/^\*\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/';

    public const HEADER_NAME = '/^[A-Za-z][A-Za-z0-9-]{0,63}\z/';

    public const SITE_KEY = '/^(?:\*|[a-z0-9-]+)\z/';

    /**
     * Hostname => CA bundle path on the managed server for origin-pull client authentication.
     *
     * @return array<string, string>
     */
    public static function originPullClientCas(): array
    {
        $raw = self::map(config('edge.origin_pull_client_cas', (object) []), 'edge.origin_pull_client_cas');
        $out = [];

        foreach ($raw as $host => $path) {
            if (! is_string($host) || ! (preg_match(self::HOSTNAME, $host) === 1 || preg_match(self::WILDCARD, $host) === 1)) {
                throw new RuntimeException('edge.origin_pull_client_cas has an invalid hostname key.');
            }

            if (! is_string($path) || preg_match(self::CLIENT_CA_PATH, $path) !== 1) {
                throw new RuntimeException("edge.origin_pull_client_cas entry for {$host} must be a CA path under /etc/forest/trust/.");
            }

            $out[$host] = $path;
        }

        return $out;
    }

    /**
     * Canonical origin-pull protected host => bounded wildcard hosts (or any_host).
     *
     * @return array<string, array{hosts: ?list<string>, any_host: bool}>
     */
    public static function sharedOriginFallbacks(): array
    {
        $raw = self::map(config('edge.shared_origin_fallbacks', (object) []), 'edge.shared_origin_fallbacks');
        $out = [];

        foreach ($raw as $host => $spec) {
            if (! is_string($host) || preg_match(self::HOSTNAME, $host) !== 1) {
                throw new RuntimeException('edge.shared_origin_fallbacks has an invalid canonical hostname key.');
            }

            if (is_object($spec)) {
                $spec = get_object_vars($spec);
            }

            if (! is_array($spec)) {
                throw new RuntimeException("edge.shared_origin_fallbacks entry for {$host} must be a list of wildcard hosts or {\"any_host\": true}.");
            }

            if (array_is_list($spec)) {
                if ($spec === []) {
                    throw new RuntimeException("edge.shared_origin_fallbacks entry for {$host} must list at least one wildcard host.");
                }

                $hosts = [];
                $seen = [];

                foreach ($spec as $item) {
                    if (! is_string($item) || preg_match(self::WILDCARD, $item) !== 1) {
                        throw new RuntimeException("edge.shared_origin_fallbacks entry for {$host} has an invalid wildcard host.");
                    }

                    if (isset($seen[$item])) {
                        throw new RuntimeException("edge.shared_origin_fallbacks entry for {$host} lists {$item} more than once.");
                    }

                    $seen[$item] = true;
                    $hosts[] = $item;
                }

                $out[$host] = ['hosts' => $hosts, 'any_host' => false];

                continue;
            }

            if (array_keys($spec) === ['any_host'] && ($spec['any_host'] ?? null) === true) {
                $out[$host] = ['hosts' => null, 'any_host' => true];

                continue;
            }

            throw new RuntimeException("edge.shared_origin_fallbacks entry for {$host} must list wildcard hosts or {\"any_host\": true}.");
        }

        return $out;
    }

    /**
     * Exact site id (or "*") => request header name set to the edge connection peer.
     *
     * @return array<string, string>
     */
    public static function peerHeaders(): array
    {
        $raw = self::map(config('edge.peer_headers', (object) []), 'edge.peer_headers');
        $out = [];

        foreach ($raw as $site => $header) {
            if (! is_string($site) || preg_match(self::SITE_KEY, $site) !== 1) {
                throw new RuntimeException('edge.peer_headers keys must be "*" or a lowercase site id.');
            }

            if (! is_string($header) || preg_match(self::HEADER_NAME, $header) !== 1) {
                throw new RuntimeException("edge.peer_headers entry for {$site} must be a valid HTTP header name.");
            }

            $out[$site] = $header;
        }

        return $out;
    }

    /**
     * Whether this exact hostname requires an origin-pull client CA. Wildcard entries only protect wildcard domain rows
     * (whose name is that wildcard); explicit exact hosts stay ordinary TLS even under a configured wildcard entry,
     * matching the compiler and agent policy exemption.
     */
    public static function originPullProtected(string $host): bool
    {
        return array_key_exists($host, self::originPullClientCas());
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $raw, string $name): array
    {
        if (is_object($raw)) {
            return get_object_vars($raw);
        }

        if (! is_array($raw) || $raw === [] || array_is_list($raw)) {
            throw new RuntimeException("{$name} must be a JSON object (use {} for an empty map).");
        }

        return $raw;
    }
}
