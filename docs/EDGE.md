# Edge ingress configuration

Operator settings for the edge's TLS origin client authentication, shared ingress fallbacks, connection-peer headers
and public-edge deployment health checks. All values are neutral examples; put site-, tenant- and host-specific maps
in your deployment's own environment file (`../custom.env` for JSON maps) rather than in the repository or panel. Each
variable must hold a top-level JSON object: `{}` is allowed for an empty map, while top-level lists (including `[]`),
malformed JSON, invalid hostnames and wrong value types are refused.

## Per-hostname origin-pull client authentication

Set `FOREST_EDGE_ORIGIN_PULL_CLIENT_CAS` to a JSON object mapping each exact or `*.wildcard` hostname to a CA bundle on
the managed server:

```sh
FOREST_EDGE_ORIGIN_PULL_CLIENT_CAS='{"shop.example.com":"/etc/forest/trust/origin-pull.pem","*.apps.example.com":"/etc/forest/trust/origin-pull-wild.pem"}'
```

The project ships no CA bundle or client certificate. Place the operator-provided CA bundle on every managed server
that terminates the protected hosts under `/etc/forest/trust/<name>.pem`; the path must match
`^/etc/forest/trust/[a-z0-9][a-z0-9-]{0,62}\.pem$`. The bundle must contain a currently valid signing Certificate
Authority certificate (`CA:TRUE` with certificate-signing usage or unrestricted key usage); a leaf certificate is not
accepted.

The control plane validates the JSON object shape, hostname keys, CA path pattern, that the route is a direct HTTPS
route (not a load-balancer backend, not TLS off, and with an available certificate), and that the server's agent
advertises the `edge.origin_pull_client_auth` feature. It compiles `sites[].tls.client_ca_file`; it does not inspect
the CA file itself because the file lives on the managed server. The agent verifies at apply time that the named CA
file exists and contains a usable signing CA certificate, failing closed before contacting Caddy. The rendered Caddy
config uses SNI-scoped `tls_connection_policies` with `require_and_verify` and a file CA, exact SNI policies before
wildcard policies, explicit ordinary-TLS policies for unprotected exact hosts that would otherwise match a wildcard
policy, and a trailing empty policy for unrelated TLS hosts. `strict_sni_host` is enabled for ordinary mTLS routes.

Wildcard map entries protect wildcard domain rows only; an explicitly unprotected exact host stays on ordinary TLS even
when a wildcard entry would match it. A domain with a `www` redirect must list both its served and redirect hostnames
with the same CA bundle (a partial pair or conflicting bundles are rejected clearly). Test domains and legacy Compose
service domains configured in the map receive the same client CA, and the deployment health probe treats a hostname as
origin-pull protected only when that exact hostname is configured.

## Shared origin fallbacks

Set `FOREST_EDGE_SHARED_ORIGIN_FALLBACKS` to a JSON object mapping an origin-pull protected canonical host to either a
non-empty list of unique bounded wildcard hosts (at least two labels below `*`) or an `any_host` object:

```sh
FOREST_EDGE_SHARED_ORIGIN_FALLBACKS='{"origin.example.com":["*.tenant.example"],"portal.example.com":{"any_host":true}}'
```

The canonical host must be a single exact domain on a direct HTTPS site route with origin-pull client authentication,
no redirect domains, no secondary Compose service, and an available certificate. Existing routed hosts, aliases and
redirects stay on their own routes. At most one fallback on an edge may use `any_host`. The server's agent must
advertise `edge.shared_origin_fallback`.

The agent clones the canonical site's handlers into a terminal fallback route (`forest-fallback-<site id>`) whose
reverse proxy uses a unique upstream handler id (`forest-fallback-upstreams-<site id>`). When a fallback is present
`strict_sni_host` is off and every normal TLS route requires SNI to equal the `Host` header; the fallback requires the
canonical SNI, excludes all known routed hosts (including aliases and wildcards), and in bounded mode matches only its
wildcard hosts. Bounded fallback hosts are added to `automatic_https.skip_certificates`; with an access log the fallback
route selects the canonical site's logger through the route-scoped `access_logger_names` variable. HTTP `:80` routes are
preserved.

Blue/green upstream swaps update the primary route, every numeric TLS group sibling (`<route id>-<n>`) and each marked
fallback upstream handler in one atomic Caddy load and persist the result to `bootstrap.json`. Sibling discovery only
accepts compiler site route ids with numeric group suffixes on the same edge server's Forest listeners (`forest` and
`forest_http`, in either direction) and with a matching access logger when routed hosts are logged, so compose `-svc-`
routes, function mounts, other listeners and independent similarly named routes are untouched. If persistence fails,
the running config and the previous `bootstrap.json` are restored with a bounded independent recovery context;
recovery errors are reported. Any covered fallback route without the swap marker is refused rather than partially
swapped.

## Connection-peer request headers

Set `FOREST_EDGE_PEER_HEADERS` to a JSON object mapping an exact site id (lowercase, or `*` for all sites; exact wins)
to an HTTP header name:

```sh
FOREST_EDGE_PEER_HEADERS='{"01j9z8y7x6w5v4t3s2r1q0p9na":"X-Forwarded-Peer","*":"X-Edge-Peer"}'
```

Header names must match `^[A-Za-z][A-Za-z0-9-]{0,63}$` (no whitespace, colons or trailing newlines). The value is set
to `{http.request.remote.host}` on reverse-proxy handlers, overwriting any inbound value with Caddy's immediate
connection peer while preserving other request headers. It applies to reverse-proxied site handlers (including Laravel
Octane and function sites), Compose service handlers, load-balancer fronts and cloned fallback handlers.

## Deployment health checks behind origin-pull auth

Deployment health checks normally probe the server's public or private address directly. When the primary host is
configured in `FOREST_EDGE_ORIGIN_PULL_CLIENT_CAS`, a direct probe cannot present the proxy's client certificate: the
control plane instead requests `https://<host><path>?forest_probe=<24 hex>` through the public edge with strict TLS
verification, no redirects, no direct-IP override, `User-Agent: Forest-HealthCheck/1`, and `Cache-Control: no-cache`.
A single-target origin-pull site can be probed this way even when the server has no assigned probe IP; non-origin-pull
sites still report the missing-address error and multi-server sites fail closed with a clear error because a public
origin-pull route cannot attest an individual server. Explicit exact hosts remain on the ordinary direct probe even
when a wildcard entry exists in the origin-pull map.

Optional Cloudflare Access service-token headers (`CF-Access-Client-Id` and `CF-Access-Client-Secret`) can accompany
the public-edge probe through `FOREST_HEALTH_ACCESS_HOST`, `FOREST_HEALTH_ACCESS_CLIENT_ID` and
`FOREST_HEALTH_ACCESS_CLIENT_SECRET`. They are sent only when the requested host exactly equals the configured host and
both credentials are non-empty. Credentials are never added to error messages. These values default to unset and must
be injected only into the deployment worker (for example the Horizon worker) via your private installation `.env` and
the deployment Compose configuration; standalone deployments must likewise scope them to the worker, not to web
workers. Health-check paths must start with `/` and cannot introduce a different host, fragment or control character.

## Capability rollout

Upgrade server agents before enabling either ingress env map:

1. Upgrade the agent so its facts include `edge.origin_pull_client_auth` and `edge.shared_origin_fallback`.
2. Add the JSON maps to the operator environment (`../custom.env`) and apply the edge configuration.
3. Confirm the compiled config applies on the managed server, where the CA bundles exist under `/etc/forest/trust/`.

If the map is configured for a server whose agent lacks the feature, compile fails closed instead of sending fields
the agent would reject. Dispatch also fails closed: queuing an `edge.caddy.apply` payload that uses `client_ca_file`,
`shared_fallback_hosts` or `shared_fallback_any_host` for an agent missing the corresponding feature throws
`InvalidCommandPayload` before creating the command, even if compilation was bypassed or the agent downgraded or
re-enrolled between compile and dispatch. These protected fields are never stripped and no weakened command is queued.
Peer headers compile into the existing `sites[].request_headers` field (available to agents with `fn.v1`) and need no
new feature; ordinary routes without protected fields remain compatible with older agents. Older control planes ignore
the added health-check configuration.
