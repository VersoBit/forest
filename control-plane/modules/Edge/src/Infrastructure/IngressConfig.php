<?php

namespace Forest\Edge\Infrastructure;

use RuntimeException;

/**
 * Validation of the edge's operator-configured ingress maps (environment JSON). Maps are decoded by the config
 * file; values are checked here so malformed shapes fail closed before they reach the compiler or an agent.
 */
final class IngressConfig
{
    public const CLIENT_CA_PATH = '/^\/etc\/forest\/trust\/[a-z0-9][a-z0-9-]{0,62}\.pem\z/';

    public const HOSTNAME = '/^(?=.{1,253}\z)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/';

    public const WILDCARD = '/^\*\.[a-z0-9-]+(?:\.[a-z0-9-]+)+\z/';

    public const HEADER_NAME = '/^[A-Za-z][A-Za-z0-9-]{0,63}\z/';

    public const SITE_KEY = '/^(?:\*|[a-z0-9-]+)\z/';

    /**
     * Hostname => CA bundle path on the managed server for origin-pull client authentication.
     *
     * @return array<string, string>
     */
    public static function originPullClientCas(): array
    {
        $raw = config('edge.origin_pull_client_cas', []);

        if (! is_array($raw)) {
            throw new RuntimeException('edge.origin_pull_client_cas must be a JSON object mapping hostnames to CA paths.');
        }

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
     * Whether a hostname is covered by a configured origin-pull client CA (exact or one-label wildcard).
     */
    public static function originPullProtected(string $host): bool
    {
        $cas = self::originPullClientCas();

        if (isset($cas[$host])) {
            return true;
        }

        foreach (array_keys($cas) as $key) {
            if (! str_starts_with($key, '*.')) {
                continue;
            }

            $suffix = substr($key, 1);

            if (str_ends_with($host, $suffix)) {
                $label = substr($host, 0, strlen($host) - strlen($suffix));

                if ($label !== '' && ! str_contains($label, '.')) {
                    return true;
                }
            }
        }

        return false;
    }
}
