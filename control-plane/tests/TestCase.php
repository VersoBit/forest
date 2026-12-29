<?php

namespace Tests;

use Closure;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        self::ensureTestKek();
        self::ensureTestRegistryKey();

        parent::setUp();

        // Feature tests must not depend on a compiled frontend build.
        $this->withoutVite();
    }

    /**
     * The tests' key-encryption key (phpunit.xml: FOREST_KEK_PATH), created once and shared by parallel
     * processes: link() never replaces a file another process created first.
     */
    private static function ensureTestKek(): void
    {
        self::ensureKeyFile('FOREST_KEK_PATH', fn () => random_bytes(32));
    }

    /** The registry token key (phpunit.xml: FOREST_REGISTRY_TOKEN_KEY), shared the same way. */
    private static function ensureTestRegistryKey(): void
    {
        self::ensureKeyFile('FOREST_REGISTRY_TOKEN_KEY', function (): string {
            openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]), $pem);

            return $pem;
        });
    }

    private static function ensureKeyFile(string $env, Closure $contents): void
    {
        $path = (string) (getenv($env) ?: '');

        if ($path === '' || is_file($path)) {
            return;
        }

        if (! is_dir(dirname($path))) {
            @mkdir(dirname($path), 0700, true);
        }
        $tmp = $path.'.'.getmypid().'.tmp';
        file_put_contents($tmp, $contents());
        chmod($tmp, 0600);
        @link($tmp, $path);
        @unlink($tmp);
    }
}
