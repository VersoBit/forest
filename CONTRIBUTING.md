# Contributing to Forest

Thank you for contributing to Forest. Keep changes focused, reuse the repository's canonical shared primitives instead of duplicating helpers, and run the local guardrails before opening a pull request.

## Canonical Shared Primitives

Reuse these shared primitives rather than introducing module-local copies:

- **Frontend (`control-plane/resources/js/`)**
  - `@/lib/http.ts` — `requestJson`, `httpFetch`, `csrfHeaders`, `HttpError`, `errorMessage`, `xsrfCookieName`, `inertiaHttpOptions`. Do not read `meta[name="csrf-token"]` or set `X-CSRF-TOKEN` directly in modules, and do not redeclare `requestJson`, `apiFetch`, or `csrfHeaders`.
  - `@/lib/utils.ts` — `cn`, `formatBytes`. Do not redeclare `formatBytes` in modules (intentional IEC formatting in `Terminal` uses `formatIecBytes`).
- **Control-plane PHP (`control-plane/modules/`)**
  - `Forest\Kernel\Support\Aws\SigV4Signer` — canonical AWS SigV4 signing/presigning helper (do not add duplicate `SigV4Signer` or `SigV4Presigner` classes).
  - `Forest\Identity\Contracts\ChecksOrganizationAccess` — shared organization access policy checks.
  - `Forest\Kernel\Support\{BinaryChecksums,DueScheduleClaimer,BackupRetention,CpuArch,PayloadHash,AssetPath}` — shared checksum, schedule claiming, retention, CPU architecture normalization, payload hashing, and asset path validation helpers.
  - `Forest\Databases\Contracts\{DrillOutcome,DrillMetadata}` — canonical restore-drill result and metadata types.
- **Go agent (`agent/`)**
  - Prefer Go standard library helpers (`slices`, `maps`, `min`, `max`, `cmp.Or`) over hand-rolled loops or helpers.
  - `agent/internal/{archive,drillutil,presign}` — shared archive extraction, restore-drill helpers, and presigned upload utilities.
  - `cmd/forest-db` dependency allowlist: `cmd/forest-db internal/dbhelper internal/sqlnorm internal/version`. Keep `cmd/forest-db` strictly within this allowlist unless you also update `.github/workflows/db-images.yml` and `.github/workflows/agent.yml`.
- **Test infrastructure**
  - `Tests\Support\{FakeAgentGateway,FakeAgentDirectory}` — shared control-plane agent test doubles (do not add `RecordingAgentGateway` files under `modules/*/tests`).
  - `deploy/tests/lib/harness.sh` — shared shell test harness for deploy/host script tests.

## Module Boundaries

Control-plane architecture rules are enforced by `control-plane/tests/Architecture/ModuleBoundariesTest.php`:

- `Forest\Kernel` must never import any `Forest\<Module>` namespace.
- A module (`Forest\<Module>`) may import only `Forest\Kernel\*` and other modules' `Contracts` and `Events` — never another module's `Domain`, `Application`, `Infrastructure`, or `Http` layers.
- `app/` glue code must not reach into module private layers.
- Synchronous broadcast events (`ShouldBroadcastNow`) must also implement `ShouldRescue`.

## Brand Hygiene

Run `./tools/check-brand.sh` from the repository root before committing. No tracked path or file content may introduce legacy product-name tokens outside the permitted `NOTICE` files and exact attribution lines.

## Commit & Release Ownership

AI-assisted and AI-generated contributions are welcome, but contributors are expected to review and take full ownership of the changes they submit. Do not add `Co-authored-by:` bot or AI attribution trailers to commit messages. All releases must be human-reviewed and human-owned.

## Local Guardrails

Run the checks relevant to the areas you changed:

```bash
# Brand hygiene (repo root)
./tools/check-brand.sh

# Go agent
cd agent
test -z "$(gofmt -l .)"
go vet ./...
golangci-lint run ./...
go test -race ./...

# Control-plane PHP
cd control-plane
./vendor/bin/pint --test --parallel
./vendor/bin/pest tests/Architecture
./vendor/bin/pest

# Control-plane frontend
cd control-plane
bun run lint:check
bun run format:check
bun run types
bun run test
```
