<?php

return [
    // Curated catalog (github.com/VersoBit/forest-templates): <slug>/{template.yaml, compose.yaml, icon.svg?}. The image bakes
    // the release pinned in templates.lock into /opt/forest/templates (FOREST_TEMPLATES_PATH); a `bootstrap` pin ships an
    // empty catalog until the first release. In a checkout, tools/fetch-templates.sh fills ../templates (git-ignored).
    'catalog_path' => env('FOREST_TEMPLATES_PATH', base_path('../templates')),

    // Published catalog (VersoBit/forest-templates releases: catalog.json + catalog.tar.gz), fetched hourly by templates:sync
    // into synced_path; served when newer than the baked copy. Empty: only the baked catalog.
    'remote_url' => rtrim((string) env('FOREST_TEMPLATES_URL', 'https://github.com/VersoBit/forest-templates/releases/latest/download'), '/'),
    'synced_path' => env('FOREST_TEMPLATES_SYNCED_PATH', storage_path('app/templates')),
    'max_archive_bytes' => 20 * 1024 * 1024,
    'max_extracted_bytes' => 100 * 1024 * 1024,

    // Parsed catalog cache; the key includes the files' modification times, so edits are picked up.
    'cache_ttl' => (int) env('FOREST_TEMPLATES_CACHE_TTL', 3600),

    // Custom (organization) templates.
    'max_bytes' => 256 * 1024,          // template.yaml + compose.yaml, each
    'max_custom_per_organization' => 200,

    // Import from URL: https only, public addresses only (SSRF guard), no redirects to anywhere else.
    'fetch' => [
        'timeout' => 10,
        'max_redirects' => 3,
    ],
];
