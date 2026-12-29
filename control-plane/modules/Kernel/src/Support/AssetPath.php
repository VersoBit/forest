<?php

namespace Forest\Kernel\Support;

/**
 * A relative repository path without ".", ".." or empty segments, backslashes or control characters (any other
 * name is fine). Same rule as forest-builder and the agent's docker.compose.* assets.
 */
final class AssetPath
{
    public static function isValid(string $path): bool
    {
        if ($path === '' || strlen($path) > 512 || str_starts_with($path, '/') || str_contains($path, '\\') || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }
}
