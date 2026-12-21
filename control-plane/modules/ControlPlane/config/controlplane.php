<?php

return [
    // The release this panel runs: the image's FOREST_VERSION, else /opt/forest/VERSION (written at image build).
    'version' => env('FOREST_VERSION'),
    'version_file' => env('FOREST_VERSION_FILE', '/opt/forest/VERSION'),

    // Managed multi-tenant install (strangers sign up): verified emails, no operator-only escape hatches.
    'managed' => (bool) env('FOREST_MANAGED', false),

    // Release check: GitHub's latest (non-draft, non-pre-release) release of this repository, every 6 h.
    'update_check' => (bool) env('FOREST_UPDATE_CHECK', true),
    'repository' => env('FOREST_REPO', 'VersoBit/forest'),

    /*
    | The host channel (forest-ctl ≥ v0.23): the panel writes request.json here (rw mount), forest-host.service on the
    | host runs the allow-listed action and writes status.json and <id>.log back. No directory: the feature is off.
    */
    'host_channel_dir' => env('FOREST_HOST_CHANNEL_DIR', '/forest/host'),

    // A request.json the host has not picked up after this long is stale: a new request may replace it.
    'stale_after_minutes' => (int) env('FOREST_HOST_REQUEST_STALE_MINUTES', 15),

    // Managed multi-tenant mode: domain ownership verification is required before a custom domain is
    // activated on the edge. Self-hosted installs leave this false (default).
    'managed' => (bool) env('FOREST_MANAGED', false),
];
