<?php

namespace Forest\Kernel\Support;

/**
 * Reads a binary's `.sha256` sidecar (a 64-hex digest, optionally followed by the file name) when it is at least as
 * fresh as the binary, falling back to hashing the binary itself.
 */
final class BinaryChecksums
{
    public static function forFile(string $file): ?string
    {
        $sidecar = "{$file}.sha256";

        if (is_file($sidecar) && filemtime($sidecar) >= filemtime($file)) {
            $sum = strtolower(trim(explode(' ', (string) file_get_contents($sidecar))[0]));

            if (preg_match('/^[a-f0-9]{64}$/', $sum) === 1) {
                return $sum;
            }
        }

        return hash_file('sha256', $file) ?: null;
    }
}
