<?php

namespace Forest\Config\Application\Reading;

use Forest\Config\Contracts\Pointer;

/**
 * A value's place in a file: its own position and the position of the key (or `-`) that holds it.
 */
final class PositionNode
{
    /** @var array<string, PositionNode> */
    public array $children = [];

    public function __construct(
        public int $line,
        public int $column,
        public int $keyLine,
        public int $keyColumn,
    ) {}

    /**
     * @return ?array{line: int, column: int}
     */
    public function find(string $pointer, bool $key = false): ?array
    {
        $node = $this;

        foreach (Pointer::tokens($pointer) as $token) {
            $node = $node->children[$token] ?? null;

            if ($node === null) {
                return null;
            }
        }

        return $key ? ['line' => $node->keyLine, 'column' => $node->keyColumn] : ['line' => $node->line, 'column' => $node->column];
    }
}
