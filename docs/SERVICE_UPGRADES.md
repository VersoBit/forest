# Control-plane service upgrades

This release moves four third-party images used by the control-plane stack and the standalone observability stack:

| Service | Previous | Upgraded | Volume |
|---|---|---|---|
| Distribution Registry | `registry:2.8.3` | `registry:3.1.4` | `registry-data` |
| Tempo | `grafana/tempo:2.10.11` | `grafana/tempo:3.1.2` | `tempo-data` |
| Grafana | `grafana/grafana:13.2.8` | `grafana/grafana:13.4.0` | `grafana-data` |
| Valkey | `valkey/valkey:9.1.5-alpine` | `valkey/valkey:9.2.2-alpine` | `valkey-data` |

All four keep their existing named volumes; there is no volume conversion step. Upgrade during a maintenance window
after taking a backup (below). The compose files, `tempo.yaml`, and Grafana provisioning in the release already carry
every required change.

## Pre-flight and backups

```bash
# Control-plane backup (include the built-in registry's images so its volume is captured too).
sudo forest-ctl backup --include-registry

# Grafana and Tempo state are not part of forest-ctl backup: snapshot them if a data rollback may be needed.
sudo docker run --rm -v forest_grafana-data:/data:ro -v "$PWD":/backup alpine:3.20 \
  tar czf /backup/grafana-data-pre-upgrade.tar.gz -C /data .
sudo docker run --rm -v forest_tempo-data:/data:ro -v "$PWD":/backup alpine:3.20 \
  tar czf /backup/tempo-data-pre-upgrade.tar.gz -C /data .
```

For a standalone observability stack (`observability/compose.yml`, project `forest-observability`), the volume names
are `forest-observability_grafana-data` and `forest-observability_tempo-data`.

Record the installed version (`sudo forest-ctl status`) and the previous release tag. `forest-ctl update` keeps the
previous release's Forest images and deploy files on the host for rollback; third-party images are never pruned by
Forest, so the previous tags can be pulled again if they were removed.

## Upgrade and verification

### Control-plane stack

```bash
sudo forest-ctl update --version <release>
sudo forest-ctl status
sudo forest-ctl doctor
sudo forest-ctl registry status
```

`forest-ctl update` pulls the new images, recreates the changed services (including `registry`, `valkey`, and, with
`--observability`, `tempo` and `grafana`) and reloads mounted config files such as `tempo.yaml` and Grafana's
provisioning directory. Check the service logs for startup errors and verify that:
- `forest-ctl registry status` reports the registry answering its token-auth check;
- a docker-mode build still pushes and a server still pulls its image by digest;
- with `--observability`, the `tempo` container is running and Grafana shows the `Metrics`, `Loki` and `Tempo`
  datasources, the six dashboards in folder *Forest*, and the seven forest alert rules.

### Standalone observability stack

```bash
cd observability
# .env from .env.example must set GRAFANA_ADMIN_PASSWORD and FOREST_OTLP_TOKEN
docker compose --profile victoriametrics pull tempo grafana
docker compose --profile victoriametrics up -d
FOREST_OTLP_TOKEN=<token> GRAFANA_ADMIN_PASSWORD=<password> ./smoke-test.sh
```

### Isolated smoke tests

The same checks can run in disposable stacks without touching a live installation:

```bash
cd observability && ./smoke-test.sh --stack all   # VictoriaMetrics and Mimir, unique project/volumes/loopback ports
deploy/tests/registry-smoke.sh                    # Registry 2.8.3 -> 3.1.4 auth, digest retention, rollback, GC path
deploy/tests/valkey-smoke.sh                      # Valkey 9.1.5 -> 9.2.2 AOF/RDB persistence and workflows
```

`smoke-test.sh --stack` creates its own compose project, network, named volumes and free loopback ports, and tears
down only that project; it waits `FOREST_SMOKE_ALERT_EVAL_WAIT` seconds (default 65, `0` skips) before checking the
unfiltered Grafana alerting logs for template errors. The registry and Valkey smoke tests likewise use unique
names/volumes and clean up on exit. Each script skips when Docker (and the extra tools it names) is unavailable.

## Distribution Registry `2.8.3` -> `3.1.4`

**Configuration schema.** Forest configures the registry through environment variables only, and those names are
unchanged in Distribution 3: `REGISTRY_STORAGE_DELETE_ENABLED`, `REGISTRY_HTTP_RELATIVEURLS`, `REGISTRY_LOG_LEVEL`,
`REGISTRY_AUTH=token`, `REGISTRY_AUTH_TOKEN_{REALM,SERVICE,ISSUER,ROOTCERTBUNDLE}`, and
`REGISTRY_HTTP_DEBUG_ADDR`. Distribution 3 moved the image's default config file from
`/etc/docker/registry/config.yml` to `/etc/distribution/config.yml`; `forest-ctl registry gc` now passes the new path
to `garbage-collect`. The loopback debug listener still serves `/debug/health` at `127.0.0.1:5001`, and the registry
still runs with a read-only root filesystem, `tmpfs /tmp`, all capabilities dropped and `no-new-privileges`.

**Storage layout.** Distribution 3 keeps the `docker/registry/v2` filesystem layout, so an existing `registry-data`
volume is read and written in place. Tests confirm that an image pushed under 2.8.3 is still readable by its original
digest after replacing the container with 3.1.4, new tags keep the digest, `garbage-collect --delete-untagged --dry-run`
works with `/etc/distribution/config.yml`, and rolling back to 2.8.3 on the same volume still reads what 3.1.4 wrote.

**Scoped token authentication.** The control-plane token server contract is unchanged (operator credentials get the
requested access; scoped credentials are limited to their repositories/sub-repositories and actions). Distribution 3
replaced `docker/libtrust` with `go-jose/go-jose`, which looks up the signing key in the `rootcertbundle` certificate
by its **RFC 7638 JWK thumbprint** and rejects a token whose `kid` header is a Distribution 2 libtrust key id. The
control plane now computes that thumbprint in `Builds\Application\Registry`. A 3.1.4 registry with the old control-plane
token issuer answers `401 invalid_token`; 2.8.3 likewise rejects a JWK-thumbprint token. **Upgrade or roll back the
control plane and registry together**, as `forest-ctl update` does; never change only the registry image tag.
Docker Engine 29 / containerd 2.4 first attempts an OAuth `POST` to the token realm and falls back to the v2 `GET`
token request with basic auth when that route answers `405` (Laravel's registry token route is `GET` only).

**Rollback.**

```bash
sudo forest-ctl update --version <previous-release>
sudo forest-ctl registry status
```

That restores the previous control-plane image (which issues the libtrust `kid`) together with the previous compose
file (`registry:2.8.3`). The same `registry-data` volume remains valid; no data conversion or image restore is needed.
If registry garbage collection ran under 3.1.4, layers it deleted are gone as usual, but remaining manifests/tags stay
readable by 2.8.3.

## Tempo `2.10.11` -> `3.1.2`

**Configuration schema.** Tempo 3 removes the ingester and compactor components and the
`metrics_generator.traces_storage` field. In monolithic mode (`target: all`, the default here), the live-store, backend
scheduler and backend worker run in-process; no Kafka is needed. `observability/tempo/tempo.yaml` is updated to:
- remove the `ingester`, `compactor` and `metrics_generator.traces_storage` blocks;
- keep the OTLP receivers, local `storage.trace.{wal,local}` paths under `/var/tempo`, span-metrics processor
  dimensions/buckets, remote write and scoped `overrides.defaults.metrics_generator.processors`;
- set `backend_worker.compaction.block_retention` to `${FOREST_TRACES_RETENTION:-360h}` (the previous
  `compactor.compaction.block_retention` default);
- set explicit loopback gRPC addresses for the in-process querier worker and backend scheduler/worker on port `9095`.

The mounted `tempo.yaml` is replaced by the deploy bundle; on an `forest-ctl` update the mounted-config drift check
recreates Tempo, or run `sudo forest-ctl reload-configs` after editing it by hand. Tempo 3.1 writes new blocks as
vParquet5 by default (existing 2.x blocks, including RF3 blocks, remain readable).

**Storage and data.** `tempo-data` keeps `/var/tempo/wal` and `/var/tempo/blocks`; Tempo 3 reads existing 2.x blocks
automatically (including RF3 blocks). The live-store and backend worker create their own subdirectories under the
same volume. Tempo 3.1 writes new blocks as vParquet5 with replication factor 1 (RF1), and Tempo's upstream migration
guide notes there is no in-place downgrade for a 3.x deployment.

**Rollback.** Stop Tempo, restore the previous release's compose file/`tempo.yaml` and `tempo:2.10.11`, and start it
on the same `tempo-data` volume (the previous release's bundle is kept by `forest-ctl update`; a manual bundle must be
restored before `up`). The old querier filters RF1 blocks by default in 2.10.11, so traces written by 3.1.2 return
404 after a plain downgrade; they do become readable by trace ID if the old `tempo.yaml` is given
`query_frontend.rf1_after` set to a timestamp before the blocks (verified on a disposable volume), but validate
TraceQL search and queries after any rollback. Older 2.x blocks stay readable. If trace history must be guaranteed
intact, restore the `tempo-data-pre-upgrade.tar.gz` snapshot instead.

**Operator note.** Tempo 3.1.2 logs a startup warning about an unowned file entry during WAL replay (the WAL `blocks`
subdirectory in this layout) and, while idle, an upstream `error calling scheduler ... no jobs found` line every
15 seconds plus a Prometheus remote-write WAL-replay error on a fresh volume. They do not affect trace ingest,
TraceQL queries or span-metrics remote write (verified by `smoke-test.sh`).

## Grafana `13.2.8` -> `13.4.0`

**Provisioning.** The provisioned datasources (`Metrics`, `Loki`, `Tempo`), the six dashboards in folder *Forest* and
the seven Grafana-managed alert rules load unchanged in Grafana 13.4.0, and all three built-in datasource health
endpoints (`/api/datasources/uid/{forest-metrics,forest-loki,forest-tempo}/health`) return `status: OK`.
`observability/grafana/provisioning/plugins/forest.yaml` is an explicit empty plugin-app list inside the read-only
`/etc/grafana/provisioning` mount so the provisioning loader does not log a missing-directory error. Both the
standalone `observability/compose.yml` stack (and the simulation, which includes it) and the deployment
`deploy/compose.yml` observability profile set `GF_PLUGINS_PREINSTALL_DISABLED=true`,
`GF_PLUGINS_PREINSTALL_AUTO_UPDATE=false` and `GF_ANALYTICS_CHECK_FOR_PLUGIN_UPDATES=false` by default, so Grafana does
not download Drilldown/Advisor/Pyroscope apps or check for plugin updates on an internal network;
`FOREST_GRAFANA_PREINSTALL_DISABLED=false` (and the matching `FOREST_GRAFANA_PREINSTALL_AUTO_UPDATE` /
`FOREST_GRAFANA_PLUGIN_UPDATE_CHECK` settings) restores the stock behaviour. The provisioning/plugin loggers emit no
warnings or errors; the smoke test checks all six dashboards, seven rules, three datasource health endpoints, a
Grafana datasource-proxied Tempo trace query, and after a full 1m alert-evaluation interval that no
`ngalert.state.manager` template expansion errors were logged. Alert summary templates guard missing `$values.A` and
missing `$labels` with `{{ with ... }}...{{ else }}...{{ end }}`: no-data evaluations render readable summaries
(`unknown (no data)`, `unknown site`, `Queue unknown queue ... has no data`) instead of `can't convert <nil>`, while
real zero values still render as `0%` / `0s` / `0`.

**Unrelated startup logs (recorded verbatim).** On a fresh `grafana-data` volume, Grafana 13.4.0 logs nine warnings at
its stock `warn` level, none of them from provisioning or plugins: one `settings` deprecation notice for the stock
`[security]x_xss_protection` setting, and eight migrator warnings that already-executed migrations were not recorded
in the migration log (`alert_configuration`, `dashboard_public_config` x2, `file`, `file_meta`,
`cloud_migration_snapshot_partition`, `secret_encrypted_value` and `resource_version`). Logs are not filtered or
hidden; existing volumes may show a different migration-warning set.

**Rollback.** The tested 13.2.8 -> 13.4.0 -> 13.2.8 sequence on the same `grafana-data` volume starts healthy and keeps
all six dashboards. Grafana database migrations are not guaranteed reversible in general, so restore the
`grafana-data-pre-upgrade.tar.gz` snapshot instead if a downgrade fails. Provisioning files are declarative and are
re-applied from `/opt/forest/observability/grafana/` on start.

## Valkey `9.1.5-alpine` -> `9.2.2-alpine`

**Persistence and workloads.** The compose command, environment knobs (`FOREST_VALKEY_APPENDONLY`,
`FOREST_VALKEY_APPENDFSYNC`, `FOREST_VALKEY_MAXMEMORY`, `FOREST_VALKEY_MAXMEMORY_POLICY`), password and volume are
unchanged. Tests cover the exact compose setup (AOF everysec + RDB snapshots) plus isolated AOF-only and RDB-only
volumes:
- 9.1.5 data restores on 9.2.2 after container replacement, for AOF, RDB and both;
- Horizon-style queues (lists plus delayed/reserved sorted sets), cache and session TTLs, rate limits, locks, Lua
  `EVAL` queue pop and Reverb-style pub/sub all work before and after replacement;
- data written by 9.2.2 survives a second 9.2.2 replacement on the same volume;
- rolling back to 9.1.5 on the same volume still reads data written by 9.2.2.

**Upgrade / rollback.** `forest-ctl update` recreates the `valkey` container with the new image on the existing
`valkey-data` volume; Horizon, Reverb, cache and session clients reconnect automatically (a brief pause during the
replacement is expected). Do not delete the volume and do not flush it. To roll back, restore the previous release
(`forest-ctl update --version <previous-release>`) or start `valkey/valkey:9.1.5-alpine` with the same command and
volume; no AOF/RDB conversion is required.
