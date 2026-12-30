# Agent Guidelines

High-signal repository conventions for coding agents working on Forest. Follow these rules on every change to avoid duplicating primitives or breaking CI guardrails.

## Canonical Primitives (Reuse, Do Not Reimplement)

- **Frontend (`control-plane/modules/**/*.{ts,tsx}`)**
  - HTTP & CSRF: import `requestJson`, `httpFetch`, `csrfHeaders`, `HttpError`, `errorMessage` from `@/lib/http.ts`. Never read `meta[name="csrf-token"]`, set `'X-CSRF-TOKEN'` manually, or declare local `requestJson` / `apiFetch` / `csrfHeaders` helpers (enforced by `control-plane/eslint.config.js`).
  - Formatting & classnames: import `formatBytes` and `cn` from `@/lib/utils.ts`. Never redeclare `formatBytes` in modules (use `formatIecBytes` only for intentional IEC formatting as in `Terminal`).
- **Control-plane PHP (`control-plane/modules/`)**
  - AWS SigV4: use `Forest\Kernel\Support\Aws\SigV4Signer`. Never add another `SigV4Signer` or `SigV4Presigner` class.
  - Org policy checks: use `Forest\Identity\Contracts\ChecksOrganizationAccess`.
  - Kernel support helpers: use `Forest\Kernel\Support\{BinaryChecksums,DueScheduleClaimer,BackupRetention,CpuArch,PayloadHash,AssetPath}`. Never add another `PayloadHash` class.
  - Database drills: use `Forest\Databases\Contracts\{DrillOutcome,DrillMetadata}`.
- **Go Agent (`agent/`)**
  - Use Go stdlib `slices`, `maps`, `min`, `max`, `cmp.Or` rather than custom equivalents.
  - Reuse `agent/internal/{archive,drillutil,presign}` for archive handling, restore-drill logic, and presigned uploads.
  - Respect the `cmd/forest-db` dependency allowlist (`cmd/forest-db internal/dbhelper internal/sqlnorm internal/version`) checked by `.github/workflows/agent.yml`.
- **Test Infrastructure**
  - Control-plane fakes: use `Tests\Support\{FakeAgentGateway,FakeAgentDirectory}`. Never add `RecordingAgentGateway` files under `modules/*/tests`.
  - Deploy shell tests: source `deploy/tests/lib/harness.sh`.

## Module Boundaries

Enforced by `control-plane/tests/Architecture/ModuleBoundariesTest.php`:

- `Forest\Kernel` must never import `Forest\<Module>`.
- Modules may import only `Forest\Kernel\*` and other modules' `Contracts` and `Events` (never another module's `Domain`, `Application`, `Infrastructure`, or `Http`).
- `app/` glue must not reach into module private layers.

## Brand Hygiene

- Never introduce historical product-name tokens anywhere in file paths, code, comments, or docs.
- Always verify with `./tools/check-brand.sh` from the repository root.

## Commit & Release Ownership

- AI-generated and AI-committed code is welcome, but the human contributor is expected to review and take full ownership of the work.
- Do not add `Co-authored-by:` bot or AI attribution trailers to commit messages.
- Releases must be human-reviewed and human-owned: coding agents must not cut, tag, or publish releases without explicit human review and sign-off.

## Pre-Commit Verification

Run the applicable guardrails before committing:

- Brand check: `./tools/check-brand.sh`
- Go agent (`agent/`): `golangci-lint run ./...` (config: `agent/.golangci.yml`), `go vet ./...`, `go test -race ./...`
- Control-plane PHP (`control-plane/`): `./vendor/bin/pint --test --parallel`, `./vendor/bin/pest tests/Architecture`
- Control-plane frontend (`control-plane/`): `bun run lint:check` (or `npm run lint:check`), `bun run format:check`, `bun run types`
