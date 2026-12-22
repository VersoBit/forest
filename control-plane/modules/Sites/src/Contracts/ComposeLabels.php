<?php

namespace Forest\Sites\Contracts;

/** Parse map and list labels consistently when inspecting and deploying a stack. */
final class ComposeLabels
{
    public const ENVIRONMENT_NETWORK = 'forest.environment_network';

    /** @return array<string, string> */
    public static function parse(mixed $labels): array
    {
        if (! is_array($labels)) {
            return [];
        }

        if (! array_is_list($labels)) {
            return array_map(fn ($value) => is_scalar($value) ? (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value) : '', array_combine(array_map('strval', array_keys($labels)), $labels));
        }

        $map = [];

        foreach ($labels as $label) {
            [$key, $value] = array_pad(explode('=', (string) $label, 2), 2, '');
            $map[$key] = $value;
        }

        return $map;
    }
}
