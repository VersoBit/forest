<?php

return [
    // ACME account e-mail / directory passed to every edge.caddy.apply (Caddy defaults when empty).
    'acme_email' => env('FOREST_ACME_EMAIL'),
    'acme_ca' => env('FOREST_ACME_CA'),

    // TLS for hosted test domains (<slug>.<FOREST_TEST_DOMAIN>): "acme" or "internal" (local / private setups).
    'test_domain_tls' => env('FOREST_TEST_DOMAIN_TLS', 'acme'),

    // Generated domains for new sites: <label>.<ip-with-dashes>.<suffix>, resolved by a wildcard DNS service to the IP
    // in the name (no DNS setup; Let's Encrypt HTTP-01 works). "sslip.io" (default), "nip.io", your own sslip.io-style
    // server's domain, or "off". Organizations can pick another provider in Settings → Domains.
    'generated_domain_suffix' => env('FOREST_GENERATED_DOMAIN_SUFFIX', 'sslip.io'),

    // Live DNS checks for custom domains: "doh" (DNS-over-HTTPS JSON API; bypasses the host's resolver cache, so a new
    // record shows up as soon as it is published) or "system" (the control plane's resolver).
    'dns' => [
        'resolver' => env('FOREST_DNS_RESOLVER', 'doh'),
        'doh_url' => env('FOREST_DNS_DOH_URL', 'https://cloudflare-dns.com/dns-query'),
        'timeout_seconds' => 3,
    ],

    // Debounce window: bursts of changes within this many seconds collapse into one apply per server.
    'apply_delay_seconds' => (int) env('FOREST_EDGE_APPLY_DELAY', 2),

    // Per-hostname client certificate authentication at the TLS origin (e.g. Cloudflare Authenticated Origin Pulls):
    // a JSON map of exact or *.wildcard hostnames to the CA bundle path on the managed server
    // (/etc/forest/trust/<name>.pem). Empty by default.
    'origin_pull_client_cas' => json_decode((string) env('FOREST_EDGE_ORIGIN_PULL_CLIENT_CAS', '{}'), false, 512, JSON_THROW_ON_ERROR),

    // Shared ingress fallbacks: a JSON map of an origin-pull protected canonical hostname to the bounded wildcard hosts
    // it answers for (["*.tenant.example"]) or {"any_host": true}. Empty by default.
    'shared_origin_fallbacks' => json_decode((string) env('FOREST_EDGE_SHARED_ORIGIN_FALLBACKS', '{}'), false, 512, JSON_THROW_ON_ERROR),

    // Request header carrying Caddy's immediate connection peer ({http.request.remote.host}) to reverse-proxied app
    // handlers: a JSON map of exact site id (or "*") to header name. Exactly keyed entries win over "*". Empty by
    // default.
    'peer_headers' => json_decode((string) env('FOREST_EDGE_PEER_HEADERS', '{}'), false, 512, JSON_THROW_ON_ERROR),

    // Function sites: Caddy proxies them to the server's function gateway (forest-fn-gateway), which routes by the
    // X-Forest-Function header and starts instances on demand.
    'function_gateway' => '127.0.0.1:7070',

    // Octane sites: how long the edge retries connecting to Octane (it restarts on every deploy) before a 502.
    'octane_try_duration_seconds' => 30,

    // Cloudflare rate limits: seconds a change waits for another one in the same zone (the entry point is read, then
    // replaced as a whole) before giving up.
    'cloudflare_lock_wait' => 15,

    // Cloudflare Tunnel (Settings → Cloudflare → Servers): the cloudflared release servers run, pinned by checksum.
    'cloudflared' => [
        'version' => env('FOREST_CLOUDFLARED_VERSION', '2026.12.2'),
        'url' => env('FOREST_CLOUDFLARED_URL', 'https://github.com/cloudflare/cloudflared/releases/download/{version}/cloudflared-linux-{arch}'),
        'sha256' => [
            'amd64' => env('FOREST_CLOUDFLARED_SHA256_AMD64', '758796d8fdea3c095a6899865e50a7a80b99d12d63a6e0e881ac14dcb1da51c2'),
            'arm64' => env('FOREST_CLOUDFLARED_SHA256_ARM64', '4dcab96c353485a9b7f3919c2762f2875560553469460c821a696b6f16e2d947'),
        ],
    ],

    'apply_timeout_seconds' => 120,
    'cert_install_timeout_seconds' => 60,
];
