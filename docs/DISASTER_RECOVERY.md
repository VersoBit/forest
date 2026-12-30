# Disaster recovery

Two things can be lost: the **control plane host** (the panel, its database, the Fleet CA, the keys) and an
**application server** (the sites, databases and volumes on it). This runbook covers both, what a backup holds,
the emergency kit, and the drills that prove it works.

## 1. Set it up first

On the control plane host, as root:

```bash
forest-ctl dr setup
```

It asks for (or takes as flags, see `forest-ctl dr setup --help`):

- an S3-compatible bucket: endpoint (`https://s3.eu-central-1.amazonaws.com`, `https://<account>.r2.cloudflarestorage.com`,
  …), bucket, region, key prefix (default `forest`), access key and secret key. Use a bucket of its own, in another
  provider or region than the control plane, with keys that can `PutObject`, `GetObject` and `ListBucket` there
  only. Secrets come from files (`--secret-key-file`, `--passphrase-file`) or the terminal, never the command line;
- a **DR passphrase** (12+ characters). Every uploaded backup is encrypted and authenticated with it (see "Backup
  format" below). Without it a backup can't be restored, so store it in your password manager, apart from the host;
- the schedule: every 6 hours by default (`--every 1|2|3|4|6|8|12|24`), and a monthly restore drill (`--drill monthly|off`).

It tests the bucket (writes `.forest-dr-check`, lists the prefix), stores the settings in `/opt/forest/dr/dr.env`
(directory `0700`, file `0600`, root only: never mounted into a container and never in a backup), and installs:

| Unit | Runs |
| --- | --- |
| `forest-backup.timer` → `forest-backup.service` | `forest-ctl backup --upload --scheduled` every N hours (persistent, 10 min jitter) |
| `forest-drill.timer` → `forest-drill.service` | `forest-ctl dr drill --scheduled` on the 1st of each month |

Then take a first backup and prove it:

```bash
forest-ctl backup --upload
forest-ctl dr drill
forest-ctl dr status
```

Until DR is configured, the panel's owners and admins (of the operator organization, see below) see a banner
("Remind me in 30 days" hides it for 30 days), a checklist item on the Projects page, and a weekly
`dr.not_configured` alert; `forest-ctl doctor` warns. Settings → Disaster recovery shows the last backup, its age and
size, the last drill and the commands; the configuration itself stays on the host. The panel reads
`/opt/forest/state/dr.json`, which forest-ctl writes and which holds no secrets.

Alerts (route them in Settings → Alert rules, group "Disaster recovery"):

| Type | When |
| --- | --- |
| `dr.not_configured` | weekly until `dr setup` ran |
| `dr.backup_failed` | a scheduled backup failed (once per failure) |
| `dr.backup_missing` | no backup for twice the schedule; cleared by the next backup |
| `dr.drill_failed` | a restore drill failed (once per drill) |

The **operator organization** is recorded by install.sh as `FOREST_DR_ORGANIZATION` in `.env` (the first admin's
organization). Unset, an install with a single organization uses it and one with several shows nobody the control
plane's DR: set `FOREST_DR_ORGANIZATION=<organization id or slug>` in `.env` and run `forest-ctl up`. Members of
other organizations never see the control plane's DR.

## 2. What is in a backup

`forest-ctl backup` writes `/opt/forest/backups/forest-backup-<UTC time>[-label].fdr` (with the DR passphrase), or
`….tar` without one (older `….tar.gz` backups still restore locally):

| Part | Why |
| --- | --- |
| `db.dump` | the database (`pg_dump -Fc`): servers, sites, users, the Fleet CA key, every secret (sealed under the KEK) |
| `forest-ca` volume | the Fleet CA certificate and the agent API certificate: agents trust only this CA |
| `edge-pki` volume | the edge's client certificate for the agent API |
| `app-storage`, `caddy-data` volumes | app files (rebuildable build artifacts in `forest/artifacts` are excluded unless `--include-artifacts` / `dr setup --include-artifacts` is set); ACME account and certificates |
| `registry-data` volume | only with `--include-registry` / `dr setup --include-registry` (images can be rebuilt) |
| `env`, `custom.env` | `APP_KEY`, database and Redis passwords, every setting |
| `secrets/kek`, `secrets/kek.previous` | the key-encryption key, **only in an encrypted backup**: there it is wrapped by the DR passphrase |
| `manifest` | Forest version, image digests, volumes, KEK id(s), row counts of the main tables, Docker version |

An unencrypted (local) backup leaves the KEK and the KMS / Vault credentials out and says so; it never leaves the
host (`--upload` refuses it). Uploads go to `s3://<bucket>/<prefix>/<name>.fdr`. The host keeps the newest
`FOREST_BACKUP_KEEP` (14).

**The bucket.** Use one for the control plane alone, with:

- **versioning** on, or better **object lock** (compliance or governance mode, a retention of at least a month): a
  stolen key or a compromised host can then neither delete nor overwrite the backups you need;
- a **lifecycle rule** expiring old objects (and old versions) after your retention, at least 30 days;
- keys for the control plane that can `PutObject`, `GetObject` and `ListBucket` on the prefix, nothing else.

### Backup format

`.fdr` is `FOREST-DR-BACKUP 3`: the archive is encrypted with AES-256-CBC (`openssl enc`, key from PBKDF2-SHA256 with
600 000 iterations and a random salt), then authenticated with HMAC-SHA256 over a seven-line header and the whole
ciphertext. The MAC key is `HMAC(PBKDF2(passphrase, mac_salt), "forest-dr-mac-v3")`, with a salt of its own that must
differ from the ciphertext's (encrypt-then-MAC, standard tools only, the same on every supported OS). The header binds
the backup's name and creation time and is parsed strictly by line position. A restore first copies the file into a
private directory and reads only that copy (a file swapped meanwhile can't slip past the check), checks the MAC
before anything is decrypted or unpacked, and prints the backup's creation time and age, warning when it is older
than twice the backup schedule (newer backups deleted?); a missing or wrong MAC, a wrong passphrase, or a name that doesn't match the bucket object
(a renamed or replayed backup) is a hard error, and the manifest inside must say `encrypted=1` and name the same
backup. From the bucket only `.fdr` objects are considered: a plaintext or old-format object someone dropped there is
ignored. Backups from before this format (`.tar.gz.enc`, no MAC) and unencrypted ones restore from local files only,
with a warning.

A restore never takes from the backup's `.env` which images run or how: this host's `FOREST_VERSION`,
`FOREST_IMAGE_PREFIX`, `FOREST_REPO`, `FOREST_DEPLOY_SOURCE`, `FOREST_PULL`, `FOREST_EDGE_SUBNET` and `COMPOSE_PROFILES` are
kept, and `COMPOSE_*` / `DOCKER_*` lines of the backup are dropped. A backup made by a newer Forest than this host's is
refused (install that version first, or `--force`). backup, restore, update and drill run one at a time
(`/opt/forest/.ctl.lock`): the timers wait, a command run by hand while another runs stops with a message.

## 3. The emergency kit

Keep, **off the host and apart from the backups**:

1. the DR passphrase;
2. the bucket's endpoint, name, region, prefix and a key that can read it;
3. `forest-ctl kek export <file>` (the KEK on its own; needed only for unencrypted backups, but cheap insurance).
   Export it again after every `forest-ctl kek rotate`.

With 1 and 2 a lost control plane comes back from the latest upload. Nothing in the bucket can be decrypted without 1.

## 4. The control plane host is lost

1. **Get a new VPS** (Ubuntu 22.04/24.04/26.04 or Debian 12, 2+ GB RAM).
2. **Point DNS at it:** the panel domain, `agents.<domain>`, `registry.<domain>` (and `grafana.<domain>`) — the same
   names as before. Agents keep calling `agents.<domain>`, so keep that name. (With `--skip-dns-check` you can
   install first and move DNS after.)
3. **Install with `--restore-from`**, same domain and e-mail:

   ```bash
   export FOREST_BACKUP_S3_ENDPOINT=https://s3.eu-central-1.amazonaws.com FOREST_BACKUP_S3_BUCKET=acme-forest-dr \
          FOREST_BACKUP_S3_REGION=eu-central-1 FOREST_BACKUP_S3_ACCESS_KEY=AKIA…
   curl -fsSL https://raw.githubusercontent.com/VersoBit/forest/main/deploy/install.sh | sudo -E bash -s -- \
     --domain forest.example.com --email you@example.com --restore-from s3://latest
   ```

   That uses the unpinned raw `main` installer. For the key-pinned release script (which verifies `SHA256SUMS.sig`),
   use `https://github.com/VersoBit/forest/releases/download/<version>/install.sh` instead.

   What isn't in the environment (the secret key, the DR passphrase) is asked on the terminal without echo.
   `s3://forest-backup-20261010T060000Z-scheduled` restores a named backup instead of the latest. Install the same
   release as before or a newer one (`--version`): migrations bring an older dump forward, never back.

   The installer installs Docker and the release, pulls the images, then runs `forest-ctl restore s3://… --yes`:
   download, SHA-256 check, decrypt, then the backup's `.env`, KEK, database, Fleet CA, edge PKI and volumes
   replace the fresh install's (this host's version and source settings are kept). Only after the restore
   succeeded does it run `forest-ctl dr setup` with the same bucket and passphrase, so the schedule resumes —
   never earlier: a timer that ran on an empty install would upload it as the newest backup.
4. **Check:** `forest-ctl doctor`, `forest-ctl dr status`, then the panel: servers come back online on their own within
   a minute or two (their agents' mTLS certificates are signed by the restored Fleet CA; nothing is re-enrolled).
5. Writes after the backup are gone: deployments, settings and new secrets since then. Redeploy what changed.

Without the installer (an existing Forest install, e.g. a standby host): `forest-ctl restore s3://latest --yes` with
the `FOREST_BACKUP_S3_*` / `FOREST_BACKUP_PASSPHRASE` variables in the environment, or after `forest-ctl dr setup`.
With a backup file instead of the bucket: `forest-ctl restore <file> --yes`. An unencrypted backup has no KEK: import
it first (`forest-ctl kek import <kit> --force`); restore refuses otherwise.

## 5. An application server is lost

Servers → the lost server → **This server is gone…** (owners and admins; `recovery.servers`).

1. **Pick a replacement**: any other active server of the organization. For a new machine, create it first (Servers →
   New server, through a provider or with the install command), wait until it is active, then come back. A server
   that needs attention can be reprovisioned from its page; the recovery waits for it.
2. **Read the dry run**: every database container with each database's latest restorable backup and the **data
   loss** (time since that backup; "all data" when there is none), every volume the same way, the services that ran
   there, and the domains: which ones Forest moves (Cloudflare zones it manages) and which need a DNS change by hand.
   Nothing changes yet.
3. **Confirm** by typing the lost server's name. The steps then run in order; each one starts when the one before it
   finished, and the page follows them live:

   | Step | What happens |
   | --- | --- |
   | Replacement server | waits until it is active |
   | Move services | each site / compose stack / function gets the replacement instead of the lost server (the leader moves too); it is prepared there, edge routes and Forest-managed DNS records follow; nothing is deployed yet |
   | Restore databases | each container is recreated on the replacement — same name and DNS name (`forest-db-<id>`), password, settings, limits, users and schedules; a new data volume and host port — then each database is restored from its latest backup |
   | Restore volumes | each volume's latest backup goes into a volume of the same name on the replacement; its attachments move to it |
   | Redeploy services | every service that had been deployed is redeployed onto the restored data |
   | Domains | Forest-managed records are checked; the others are listed with the replacement's address |

   A failed item stops the recovery at its step; fix the cause (e.g. install the PHP version a site needs on the
   replacement) and **Retry** the step: only what failed runs again.
4. Afterwards delete the lost server in Forest (its rows for the old volumes go with it), and the machine at its
   provider if it still exists.

Not automatic: databases or volumes whose backups use **your own age key** (they need your identity — restore them
from the Databases / Volumes page; the wizard marks them "Your turn"), and DNS records Forest doesn't manage.
Point-in-time recovery: a database container with PITR on (and keys Forest holds) comes back at the **latest point of
its shipped log**: the container is recreated with shipping off (its empty log never joins the history), a PITR
restore of the newest base and every segment after it is made on the replacement and swapped in (it takes over the
name, DNS name, databases and users; the empty placeholder is retired, delete it once you checked), then PITR is
turned on again with a new base. Its data loss in the dry run is the PITR lag, the time since the last shipped
segment; otherwise it is the latest backup's age.

**The lost server must really be gone.** The wizard refuses while its agent reported within the last 10 minutes
(`FOREST_RECOVERY_LOST_AFTER_MINUTES`): moving databases off a server that still writes to them forks their data. When
the recovery starts, the lost server's agent is **revoked**: if the machine comes back, its agent can't reconnect, so
nothing is sent to it and its old containers never interfere (they keep running there until you delete the machine).
To use that machine again, delete the server in Forest and add it anew.

### Readiness

**Disaster recovery readiness** (⌘K → "Disaster recovery readiness", or `/recovery/readiness`) scores each project:
every database backed up (backups are always encrypted), on a schedule and proven by a restore drill, PITR on for
production SQL databases, every volume backed up on a schedule. Each gap links to where it is fixed.

## 6. Drills

- **Control plane:** `forest-ctl dr drill` (monthly from `forest-drill.timer` when enabled). It downloads the latest
  upload (or `--local` for the newest local backup, `--backup <file>` for one), decrypts it, and restores it into a
  throwaway compose project `forest-drill` in `/opt/forest/drill`: its own `.env`, secrets, volumes, network and edge
  subnet (`10.213.78.0/24`, `FOREST_DRILL_SUBNET`), ports 18080/18443, this host's images. Only postgres, valkey and
  the control plane run — no edge, workers or scheduler, so nothing in it talks to your servers or sends mail. It
  checks that the control plane starts on the data (migrations run), that `migrate:status` has nothing pending,
  that `forest:keys:check` unwraps every data key with the backup's KEK, that the row counts match the manifest, and
  that the Fleet CA is there; then removes the project, its volumes and directory, whatever the outcome. The result
  goes to `state/dr.json` (the panel, `dr.drill_failed`). It needs about 1.5 GB of free memory while it runs.
- **Databases and volumes:** restore drills per backup schedule (Databases → Backups, Volumes → Backups), on another
  server when one is set. They feed the readiness score.
- **Once a year, for real:** restore the control plane onto a scratch VPS with `--restore-from` (firewalled off, or
  with its agent API unreachable, so the real agents keep talking to the real control plane), and run "This server
  is gone" for a staging server.
