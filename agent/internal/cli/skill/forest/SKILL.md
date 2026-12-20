---
name: forest
description: Operate a Forest (github.com/VersoBit/forest) self-hosted deployment platform through the `forest` CLI, the forest.yaml config-as-code file and the /api/v1 HTTP API. Use when the user wants to deploy, roll back or inspect sites, functions, compose apps, templates or database containers on Forest; write, validate, plan or apply a forest.yaml; manage Forest secrets or a site's .env; read site logs; open consoles; run network diagnostics; run commands, untrusted code or another agent in a disposable Forest sandbox (`forest sandbox`, `forest mcp`); or script Forest with an API token. Not for administering the control-plane host itself (that is `forest-ctl`, run as root on the host).
---

# Forest

Forest is a self-hosted Railway/Forge-style platform: a Laravel **control plane** (the panel and `/api/v1`), a Go
**agent** on every server, and the **`forest` CLI** that talks to `/api/v1` with a bearer token. Projects hold
environments; environments hold services (sites, compose stacks, functions, databases, Redis/Valkey).

Three ways to drive it, in order of preference for an agent:

1. **`forest` CLI** with `--json`: covers deploys, rollbacks, releases, `.env`, logs, functions, database containers,
   config as code, secrets, consoles, network tools and sandboxes. Every command is in
   [references/cli.md](references/cli.md).
2. **`forest.yaml`** (config as code): the declarative way to describe a project's units and environments, applied on
   push or with `forest apply`. Schema and fields: [references/config.md](references/config.md).
3. **HTTP API** (`/api/v1`, `Authorization: Bearer <token>`): for what the CLI lacks (creating sites, projects,
   template deploys, access logs, server checks). Endpoints: [references/api.md](references/api.md).

Step-by-step recipes: [references/workflows.md](references/workflows.md). **Before anything destructive, read
[references/safety.md](references/safety.md).**

## Ground rules

- **Never print, log or echo secrets.** Not tokens, not `.env` contents, not secret values, not database passwords.
  Don't run `forest env pull` to stdout or `cat ~/.config/forest/credentials.json`; don't pass tokens with `--token` on
  a command line that ends up in shell history or a transcript — use `FOREST_TOKEN` from the environment.
- **Ask the human before destructive or irreversible actions**: deleting a database container (especially with
  `--delete-volume`), `forest apply --allow-destroy`, approving a risky config run, deleting or overwriting secrets,
  `forest env push` (replaces the whole `.env`), rollbacks in production, packet captures, anything on the
  control-plane host (`forest-ctl restore`, `kek rotate`). Show the exact command first. Details in safety.md.
- **Read before you write.** `forest sites show X --json`, `forest plan`, `forest validate`, `forest drift` are free;
  look at the current state before changing it.
- **Prefer `--json`** for anything you parse. It prints the API's data as is (for `deploy --wait` the streamed
  output goes to stderr and the final deployment JSON to stdout; `forest logs --json` is NDJSON, one entry per line).
- **Use exit codes**, not text matching: `0` ok, `1` error, `2` usage, `3` deployment failed, `4` newer function
  version (`fn deploy`), `5` invalid forest.yaml, `6` waits for an approval (`apply`, `approve`), `7` drifted
  (`drift`). `forest net` tools exit with the tool's own code, `124` when stopped by their timeout.
- **You are not on a terminal.** Without a TTY the CLI never prompts: commands that would ask need an explicit flag
  (`--yes`, `--confirm NAME`) or read stdin. Only add `--yes` after the human agreed to that specific action.

## Setup and authentication

Check first: `forest version` and `forest whoami --json` (user, organization, role, and the token's name and
abilities). If `forest` is missing, ask the human to install it (`curl -fsSL https://raw.githubusercontent.com/VersoBit/forest/main/deploy/install-cli.sh | sh`).

Credentials resolve in this order: flags (`--url`, `--token`) > env (`FOREST_URL`, `FOREST_TOKEN`) > the stored file
`<config dir>/credentials.json` (`FOREST_CONFIG_DIR`, else `~/Library/Application Support/forest` on macOS,
`$XDG_CONFIG_HOME/forest` or `~/.config/forest` on Linux; mode 0600).

- **Human at the keyboard**: they run `forest login --url https://forest.example.com` (browser device flow: a code,
  an approval page; `--no-browser` prints the link). Don't run it yourself unless they ask; it waits for their
  approval in a browser.
- **Agent / CI**: the human creates an API token in the panel (**Settings → API tokens**) with only the abilities
  needed, and exports `FOREST_URL` and `FOREST_TOKEN`. Or stores it: `printf '%s\n' "$FOREST_TOKEN" | forest login
  --url "$FOREST_URL" --token-stdin`.
- A token belongs to one organization. A request is allowed only when the token has the ability **and** the user's
  role grants it. `403` means one of them is missing: report it, don't work around it.

## Core workflows

### Inspect

```bash
forest whoami --json
forest servers list --json            # status: only "active" servers are deploy targets
forest sites list --json               # id, slug, domain, runtime, status, branch
forest sites show shop --json          # sites take an id or slug; servers an id or (unique) name
forest releases shop --json            # current release first ("active": true)
forest db list --json                  # database containers
forest fn list --json                  # functions
```

### Deploy and roll back a site

```bash
forest deploy shop --wait              # streams output; exit 3 if the deployment failed
forest deploy shop --branch develop --wait
forest deploy shop --json              # returns at once: {id, status, url, ...}; status may be "waiting" while servers prepare
forest rollback shop --wait            # previous release; --release <id> for a specific one (ask first in production)
```

On failure (exit 3): read the streamed output, then `forest logs shop --since 30m --level error`. Don't redeploy in a
loop; fix the cause.

### Environment variables and secrets

- A site's `.env`: `forest env pull shop --file .env.shop` (written 0600; never to stdout in a transcript), edit,
  `forest env push shop --file .env.shop`, then redeploy. **push replaces every variable** — always pull, edit, push.
- Secrets for `${{ secrets.NAME }}` references (forest.yaml or site variables): value from stdin, never an argument.

```bash
forest secret list -p shop --json                                  # names and versions, never values
printf '%s' "$VALUE" | forest secret set STRIPE_SECRET -p shop     # creates, or adds a version
forest secret set STRIPE_SECRET -p shop -e staging < value.txt     # environment scope
```

Get the value from the human or their secret manager (e.g. `op read … | forest secret set NAME -p shop`); never
invent or echo it.

### Config as code (`forest.yaml`)

```bash
forest init --stdout --yes             # preview a forest.yaml detected from the code (writes nothing)
forest init --yes                      # write it (refuses to overwrite; --force replaces)
forest validate                        # offline schema/merge/reference checks; exit 5 if invalid
forest plan -p shop -e production      # + create, ~ update, - delete, ! risky
forest apply -p shop -e production --wait   # exit 6 if it waits for an approval
forest runs list -p shop --json
forest drift -p shop -e production     # exit 7 if drifted
forest config export shop -e production -o forest.yaml   # adopt a running project
```

Project: `-p` (id or name), else `FOREST_PROJECT`, else `.forest/project.json` (written by `forest init` when a project
is picked). Environment: `-e`, else the one whose `branch` is the current git branch. Always `validate` and `plan`
before `apply`, and show the plan to the human. Risky changes wait for an approval by someone with
`config.approve`: let the human approve (`forest approve <run>` or the dashboard) unless they explicitly told you to.

### Logs and diagnostics

```bash
forest logs shop --since 1h --limit 200 --json      # NDJSON; levels: trace, debug, info, warn, error, fatal
forest logs shop --level error --since 24h
forest fn logs hooks --since 1h
forest net http https://api.example.com/health --site shop     # curl -v timing from where the site runs
forest net dns db.internal --server web-1 --type A
forest net tcp 10.0.0.5 5432 --site shop                      # can the site reach host:port?
```

`forest net` and `forest console` need Admin-level abilities (`network.tools`, `terminal.open`) and are audited.
Access logs (per-request status/latency) are only in the API: `GET /api/v1/sites/{site}/access-logs`.

### Functions

```bash
forest fn pull hooks ./hooks           # code + .forest-function.json (the base version)
# edit files
forest fn deploy hooks ./hooks -m "Add /health" --wait   # exit 4: someone deployed after your base: pull and merge
forest fn invoke hooks /health
forest fn versions hooks && forest fn rollback hooks 3 --wait
```

### Sandboxes (disposable machines for risky or untrusted work)

A sandbox is a throwaway Linux machine on one of the organization's servers, isolated by gVisor: root inside, but
nothing it does reaches the server, its sites or private networks (no cloud metadata, no host, no other sandboxes).
It has a time limit (default 1 h) and its files are gone when it is killed or expires. **Prefer a sandbox for
anything destructive, untrusted or experimental** (an install script from the internet, an upgrade you're unsure
about, code you were asked to run), and kill it when you're done.

```bash
forest sandbox create --image node:22 --name try-upgrade --ttl 30m --json    # waits until it runs; ids or names work below
forest sandbox exec try-upgrade -- "npm i -g some-tool && some-tool --version"   # one argument: sh -lc; exit code is the command's
forest sandbox cp ./script.sh sbx:try-upgrade:/root/script.sh
forest sandbox exec try-upgrade -- bash /root/script.sh
forest sandbox cp sbx:try-upgrade:/root/result.json ./result.json
forest sandbox kill try-upgrade
```

`exec` waits at most 120 s (`--timeout`); start longer jobs in the background (`nohup … > /tmp/job.log 2>&1 &`) and
poll the log. Output is capped at 256 KB per stream; files at 5 MB (no directories: tar them). Network: `internet`
(default; public internet only), `none`, or `allowlist --allow HOST`. Abilities: `sandboxes.view`, `sandboxes.use`.

**Snapshot before a risky step, fork to try approaches in parallel.** A snapshot freezes a sandbox (disk, memory,
running processes) and it keeps running; a fork is a new sandbox that continues from a snapshot. A named snapshot is a
reusable template. Kill the forks you don't keep.

```bash
forest sandbox snapshot try-upgrade --name before-upgrade       # waits until ready
forest sandbox fork before-upgrade -n 3 --name attempt --ttl 30m # attempt-1 … attempt-3, each from that moment
forest sandbox create --from before-upgrade --idle-pause 10m     # a single one; idle pause = paused when unused
forest sandbox snapshots                                         # list; `snapshots rm <snapshot>…` deletes
forest sandbox pause try-upgrade; forest sandbox resume try-upgrade  # exec and cp also resume a paused sandbox
forest sandbox db try-upgrade pg-main/shop                       # copy a database of the same server into /workspace/db/
```

`--from` takes the snapshot's image, size and network (no `--image`, `--cpus`, `--memory`, `--disk`, `--network`,
`--server`, `--repo`). Paused sandboxes keep their memory and time limit. A database copy is a dump (`.dump` for
PostgreSQL, `.sql` for MySQL/MariaDB); prefer staging or demo data, and it needs the backup-download ability on the
instance.

**MCP**: `forest mcp` is a stdio MCP server with the same operations as tools (`sandbox_create`, `sandbox_exec`,
`sandbox_read_file`, `sandbox_write_file`, `sandbox_list_files`, `sandbox_list`, `sandbox_extend`, `sandbox_kill`,
`sandbox_snapshot`, `sandbox_fork`, `sandbox_pause`, `sandbox_resume`, `sandbox_list_snapshots`),
using the CLI's login. Claude Code: `claude mcp add forest -- forest mcp`. Recipes: workflows.md §11.

## When the CLI can't do it

Use the API with `curl` and the same token (send `Accept: application/json`; responses are `{"data": …}`; `422`
carries `errors`). Examples: create a site (`POST /api/v1/sites`), create a project (`POST /api/v1/projects`),
deploy a template (`POST /api/v1/projects/{project}/{environment}/templates/{slug}/deploy`), DNS check
(`GET /api/v1/dns/check`). See [references/api.md](references/api.md). Database backups, restores, schedules, volume
backups and most server management have **no token API**: they are dashboard actions (or `backups:` in forest.yaml);
tell the human what to click instead of guessing an endpoint.

## Reporting back

Say what you ran, the result (deployment id and status, run id and plan summary, exit code), and links the API
returned (`url` on deployments and config runs). Never paste secrets, tokens or `.env` content into the report.
