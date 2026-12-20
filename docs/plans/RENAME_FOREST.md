# Forest naming and first release

`VersoBit/forest`, `VersoBit/forest-apm-laravel` and `VersoBit/forest-templates` share the identifiers below.
Forest uses its own environment variables, headers, paths, commands and packages from its first release.
The installers target fresh deployments and do not migrate installations under older product names.
`tools/check-brand.sh` checks tracked paths and contents, allowing historical names only in the two notices and
the specified credit lines.

## What was renamed

Everything that carried the product name, in one mechanical pass followed by hand fixes:

| Area | New names |
|---|---|
| PHP | namespaces `Forest\…` (all modules, `packages/apm-laravel`), `ForestNavigation`, `ForestAdjustments`, `ForestPlaceholders`, Artisan `forest:*` |
| Go | module `github.com/VersoBit/forest/agent`; binaries `forest`, `forest-agent`, `forest-builder`, `forest-db`, `forest-relay`, `forest-restore`, `forest-caddy` |
| UI | `resources/js/components/forest`, `lib/forest.ts`, Inertia prop `forest`, storage keys `forest:*`, logo/wordmark, `APP_NAME=Forest` |
| Control-plane install | compose project/volumes `forest`, Postgres db/user `forest`, `/opt/forest`, `forest-ctl`, `FOREST_*` env, `forest-deploy.tar.gz` |
| Managed servers | `/etc/forest`, `/var/lib/forest`, `/run/forest`, `/var/log/forest`, `/srv/forest/sites`, Linux user `forest`, units `forest-agent`, `forest-edge`, `forest-firewall`, `forest-fn-gateway`, `forest-cloudflared`, `forest-builder`, `forest-host`, slice `forestcp.slice`, nft `table inet forest`, `wg-forest` |
| Protocol | `X-Forest-*` headers, User-Agent `forest-agent/<v>`, health check `Forest-HealthCheck/1`, schema `$id` `https://raw.githubusercontent.com/VersoBit/forest/main/contracts/agent-protocol/…` |
| User contracts | `FOREST_*` env injected into apps/hooks/functions, `$FOREST_FETCH/ACTIVATE/RESTART_PROCS`, `${{ forest.* }}` template placeholders, `forest-fn-*` runtimes, `.forestignore`, `.forest-function.json`, CLI config `~/.config/forest`, skills `skills/forest` |
| Telemetry | `forest.*` OTLP attributes, `forest_*` labels, Grafana folder UIDs `forest-org-<ulid>`, dashboard UIDs `forest-*` |
| Packages | `versobit/forest-apm-laravel`, `@versobit/forest-apm-node` |
| Release | `ghcr.io/versobit/forest-{control-plane,builder,edge,fn-bun,fn-node,fn-deno,fn-python,fn-go}` and `ghcr.io/versobit/forest-{postgres,mysql,mariadb,redis,valkey}`, assets `forest-agent-*`, `forest-builder-*`, `forest-{linux,darwin}-*`, `forest-deploy.tar.gz`, `forest-ctl`, `install.sh`, `install-cli.sh` |

## Method

1. A one-off script rewrote file contents and renamed paths (`git mv`, deepest first), skipping `vendor/`,
   `node_modules/` and binaries. Ordered, case-preserving token map: the Go module path →
   `github.com/VersoBit/forest/agent`; repositories → `VersoBit/forest`, `VersoBit/forest-apm-laravel`,
   `VersoBit/forest-templates` (`versobit/forest*` for GHCR); public URLs → GitHub raw/releases/docs URLs; schema
   `$id`s → `https://raw.githubusercontent.com/VersoBit/forest/main/contracts/…`; then UPPER / Title / lower case.
2. Static brand assets and template catalogs: the template URL defaults to
   `https://github.com/VersoBit/forest-templates/releases/latest/download`; `templates.lock` pins `bootstrap none`
   until the first catalog release exists, and both `control-plane/Dockerfile` and `tools/fetch-templates.sh` ship
   an empty catalog for `bootstrap` while keeping strict SHA-256 verification for release versions.
3. Hand fixes and length checks:
   - `FOREST_ICONS_URL` defaults to an empty string. Only a valid HTTP(S) base URL without credentials adds its
     origin to `connect-src` and `img-src`.
   - `agent/internal/cli/release-signing.pub` holds the placeholder comment until maintainers configure signing.
     The installers and `forest-ctl` start with `RELEASE_PUBKEY=""`. Before publishing its images, `release.yml`
     verifies the signing secret and committed public key form a matching Ed25519 pair. The database image
     workflow runs independently.
   - Username/length limits: Grafana folder UIDs `forest-org-<ulid>` are 11 + 26 = 37 characters (limit 40,
     covered by `GrafanaTest`); `wg-forest` is 9 characters (limit 15, covered by `netcfg` tests); isolated site
     Linux users reserve the `forest` prefix and stay within 32 characters (covered by `CreateSiteTest`). The
     host-engine Redis/Valkey hashed unix users from older releases were removed in v0.10.0 when databases moved
     into containers; `Engine::reservedNames()` reserves `default` and `forest` for Redis/Valkey users (tested).
   - Legacy mirror targets and the old organization-move helper were removed; the APM mirror workflow targets
     `VersoBit/forest-apm-laravel` with the contracted commit and tag messages.
4. Installer URLs are GitHub raw URLs
   (`https://raw.githubusercontent.com/VersoBit/forest/main/deploy/install.sh` and
   `https://raw.githubusercontent.com/VersoBit/forest/main/deploy/install-cli.sh`). These are the unpinned scripts
   from `main`: they carry no release signing key and trust `SHA256SUMS` unsigned (while still checking release asset
   checksums and image digests). The per-tag release assets carry copies of `install.sh`, `install-cli.sh` and
   `forest-ctl` pinned to the tag and to the release signing key, so those verify `SHA256SUMS.sig`.

## First release plan (post-merge)

1. Generate VersoBit's Forest Ed25519 release key pair, commit the public key to
   `agent/internal/cli/release-signing.pub` (replacing the placeholder comment), and add the private key PEM as the
   repository secret `FOREST_RELEASE_SIGNING_KEY`. The release workflow's preflight verifies the pair matches and
   fails closed before publishing until this is done.
2. Enable GitHub Actions in `VersoBit/forest` and tag the first `VersoBit/forest` release (`vX.Y.Z`). Confirm the
   release publishes `ghcr.io/versobit/forest-*` images, signed `SHA256SUMS`, binaries and `forest-deploy.tar.gz`.
3. Enable GitHub Actions in `VersoBit/forest-templates` and publish the first catalog release
   (`catalog.json` + `catalog.tar.gz`, version tag).
4. Pin `VersoBit/forest/templates.lock` to that catalog release version and SHA-256 (replacing `bootstrap none`).
5. Make the new GHCR packages **public** after the first release workflow run, and verify installs pull
   anonymously from `ghcr.io/versobit/forest-*`.

Before publishing a Laravel APM tag (`apm-laravel-vX.Y.Z`), configure `APM_LARAVEL_MIRROR_KEY` with a deploy key
granted write access to `VersoBit/forest-apm-laravel`. The mirror workflow copies the package at the tagged commit.
