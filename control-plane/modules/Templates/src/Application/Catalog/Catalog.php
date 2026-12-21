<?php

namespace Forest\Templates\Application\Catalog;

use Forest\Templates\Domain\Template;

/**
 * The curated catalog (github.com/VersoBit/forest-templates): the synced or the baked copy, {@see CatalogLocation}.
 */
interface Catalog
{
    /**
     * @return list<Template> sorted by name
     */
    public function all(): array;

    public function find(string $slug): ?Template;
}
