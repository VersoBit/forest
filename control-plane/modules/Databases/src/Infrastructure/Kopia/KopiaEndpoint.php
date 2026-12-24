<?php

namespace Forest\Databases\Infrastructure\Kopia;

use Forest\Databases\Domain\Models\StorageProvider;
use Forest\Databases\Infrastructure\ObjectStorage\ObjectStore;
use Forest\Kernel\Network\EndpointGuard;
use Forest\Kernel\Network\EndpointRefused;
use RuntimeException;

/**
 * Converts a StorageProvider into Kopia S3 connection parameters (host[:port] without scheme, disable_tls, region,
 * bucket) and checks the URL through EndpointGuard before control-plane CLI invocations.
 */
final class KopiaEndpoint
{
    /**
     * @return array{endpoint: string, region: ?string, bucket: string, disable_tls: bool, url: string}
     */
    public static function fromProvider(StorageProvider $provider, bool $guard = true): array
    {
        $url = rtrim((string) ($provider->endpoint ?: ObjectStore::endpointFor($provider->driver, $provider->region)), '/');

        if ($guard) {
            $allowPrivate = (bool) config('databases.allow_private_endpoints', false)
                && ! (bool) config('controlplane.managed', false);

            try {
                app(EndpointGuard::class)->check($url, $allowPrivate);
            } catch (EndpointRefused $e) {
                throw new RuntimeException($e->getMessage(), 0, $e);
            }
        }

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = (string) ($parts['host'] ?? '');
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        if ($host === '') {
            throw new RuntimeException("Storage provider \"{$provider->name}\" has no valid endpoint host.");
        }

        return [
            'endpoint' => $host.$port,
            'region' => $provider->region !== '' ? $provider->region : null,
            'bucket' => $provider->bucket,
            'disable_tls' => $scheme === 'http',
            'url' => $url,
        ];
    }
}
