#!/usr/bin/env bash
# Smoke test for the Valkey upgrade (9.1.5-alpine -> 9.2.2-alpine) using the deploy/compose.yml
# valkey-server command (AOF everysec + RDB snapshots, requirepass, noeviction) and hardened flags:
#   - application data survives container replacement on the same volume in the compose setup (AOF+RDB):
#     Horizon-style queues/lists, reserved/delayed sorted sets, cache TTLs, sessions, rate limits/locks,
#     plus Reverb-style pub/sub and post-restart queue consumption;
#   - AOF-only (no RDB) and RDB-only (no AOF) volumes each restore data written by 9.1.5 after replacing
#     the container with 9.2.2-alpine;
#   - a rollback to 9.1.5-alpine still reads data written by 9.2.2-alpine on the same volume.
# Unique container/volume names and no published ports; everything is removed on exit.
# Needs Docker (skipped without it).
#   deploy/tests/valkey-smoke.sh
set -euo pipefail

fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
pass() { printf 'ok - %s\n' "$*"; }
if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then echo "skip - no docker"; exit 0; fi

work="$(mktemp -d "${TMPDIR:-/tmp}/forest-valkey-smoke.XXXXXX")"
suffix="$$$RANDOM"
password="valkey-smoke-$suffix-secret"
main_name="forest-vs-main-$suffix"; main_vol="forest-vs-main-$suffix-data"
aof_name="forest-vs-aof-$suffix"; aof_vol="forest-vs-aof-$suffix-data"
rdb_name="forest-vs-rdb-$suffix"; rdb_vol="forest-vs-rdb-$suffix-data"

cleanup() {
  for c in "$main_name" "$aof_name" "$rdb_name"; do docker rm -f "$c" >/dev/null 2>&1 || true; done
  for v in "$main_vol" "$aof_vol" "$rdb_vol"; do docker volume rm "$v" >/dev/null 2>&1 || true; done
  rm -rf "$work"
}
trap cleanup EXIT
for v in "$main_vol" "$aof_vol" "$rdb_vol"; do docker volume create "$v" >/dev/null; done

vcli() { # vcli CONTAINER ARGS...
  local c="$1"; shift
  docker exec "$c" valkey-cli --no-auth-warning -a "$password" "$@"
}

start_valkey() { # start_valkey NAME VOLUME IMAGE APPENDONLY APPENDFSYNC [valkey-server args...]
  local name="$1" vol="$2" image="$3" appendonly="$4" appendfsync="$5"; shift 5
  docker rm -f "$name" >/dev/null 2>&1 || true
  # Same command line as deploy/compose.yml's valkey service (the saved snapshots are passed as args).
  docker run -d --name "$name" --cap-drop ALL --security-opt no-new-privileges:true \
    -v "$vol:/data" \
    -e REDISCLI_AUTH="$password" \
    -e FOREST_VALKEY_APPENDONLY="$appendonly" \
    -e FOREST_VALKEY_APPENDFSYNC="$appendfsync" \
    -e FOREST_VALKEY_MAXMEMORY=128mb \
    -e FOREST_VALKEY_MAXMEMORY_POLICY=noeviction \
    "$image" sh -c 'exec valkey-server --requirepass "$REDISCLI_AUTH" --appendonly "$FOREST_VALKEY_APPENDONLY" --appendfsync "$FOREST_VALKEY_APPENDFSYNC" "$@" --maxmemory "$FOREST_VALKEY_MAXMEMORY" --maxmemory-policy "$FOREST_VALKEY_MAXMEMORY_POLICY"' sh "$@" >/dev/null
  local out state
  for _ in $(seq 1 80); do
    out="$(vcli "$name" PING 2>/dev/null || true)"
    [ "$out" = PONG ] && return 0
    state="$(docker container inspect -f '{{.State.Running}}' "$name" 2>/dev/null || true)"
    if [ "$state" != true ]; then break; fi
    sleep 0.2
  done
  docker logs "$name" 2>&1 | tail -20 >&2 || true
  fail "valkey ($image) did not become ready on $name"
}

replace_with() { # replace_with NAME IMAGE APPENDONLY APPENDFSYNC [args...]
  local name="$1" image="$2" appendonly="$3" appendfsync="$4"; shift 4
  local vol
  case "$name" in
    "$main_name") vol="$main_vol" ;;
    "$aof_name") vol="$aof_vol" ;;
    "$rdb_name") vol="$rdb_vol" ;;
    *) fail "unknown volume for $name" ;;
  esac
  docker stop --time 30 "$name" >/dev/null 2>&1 || true
  docker rm -f "$name" >/dev/null 2>&1 || true
  start_valkey "$name" "$vol" "$image" "$appendonly" "$appendfsync" "$@"
}

expect() { # expect LABEL ACTUAL WANT
  [ "$2" = "$3" ] || fail "$1: got '$2', want '$3'"
}
expect_contains() { # expect_contains LABEL HAYSTACK NEEDLE
  grep -qF -- "$3" <<<"$2" || fail "$1: '$3' not in '$2'"
}
expect_version() { # expect_version NAME VERSION
  local info; info="$(vcli "$1" INFO server | tr -d '\r')"
  expect_contains "valkey-server version on $1" "$info" "valkey_version:$2"
}

force_bgsave() { # force_bgsave NAME
  local name="$1" info
  vcli "$name" BGSAVE >/dev/null || fail "BGSAVE failed on $name"
  for _ in $(seq 1 75); do
    info="$(vcli "$name" INFO persistence | tr -d '\r')"
    if grep -q '^rdb_bgsave_in_progress:0' <<<"$info" && grep -q '^rdb_last_bgsave_status:ok' <<<"$info"; then
      docker exec "$name" sh -c 'test -s /data/dump.rdb' || fail "BGSAVE on $name left no /data/dump.rdb"
      return 0
    fi
    sleep 0.2
  done
  fail "BGSAVE did not finish on $name: ${info:-<none>}"
}

seed_workload() { # seed_workload NAME
  local n="$1"
  vcli "$n" RPUSH forest:queues:default job-a job-b job-c >/dev/null
  vcli "$n" ZADD forest:queues:default:delayed 100 job-d 200 job-e >/dev/null
  vcli "$n" ZADD forest:queues:default:reserved 50 job-r >/dev/null
  vcli "$n" SET forest:cache:product:1 '{"id":1,"name":"smoke"}' EX 3600 >/dev/null
  vcli "$n" HSET forest:session:sess1 user_id 7 csrf tok1 >/dev/null
  vcli "$n" EXPIRE forest:session:sess1 3600 >/dev/null
  vcli "$n" INCR forest:ratelimit:api >/dev/null
  vcli "$n" EXPIRE forest:ratelimit:api 3600 >/dev/null
  vcli "$n" SET forest:lock:deploy owner1 NX PX 60000 >/dev/null
}

verify_workload() { # verify_workload NAME LABEL
  local n="$1" label="$2" got
  expect "$label queue list" "$(vcli "$n" LRANGE forest:queues:default 0 -1 | tr '\n' ' ')" 'job-a job-b job-c '
  expect "$label delayed score" "$(vcli "$n" ZSCORE forest:queues:default:delayed job-d)" '100'
  expect "$label reserved score" "$(vcli "$n" ZSCORE forest:queues:default:reserved job-r)" '50'
  expect "$label cache" "$(vcli "$n" GET forest:cache:product:1)" '{"id":1,"name":"smoke"}'
  got="$(vcli "$n" TTL forest:cache:product:1)"
  if ! [[ "$got" =~ ^[0-9]+$ ]] || ! [ "$got" -gt 0 ]; then fail "$label cache TTL: $got"; fi
  expect "$label session user" "$(vcli "$n" HGET forest:session:sess1 user_id)" '7'
  expect "$label session csrf" "$(vcli "$n" HGET forest:session:sess1 csrf)" 'tok1'
  got="$(vcli "$n" TTL forest:session:sess1)"
  if ! [[ "$got" =~ ^[0-9]+$ ]] || ! [ "$got" -gt 0 ]; then fail "$label session TTL: $got"; fi
  expect "$label rate limit" "$(vcli "$n" GET forest:ratelimit:api)" '1'
  expect "$label lock" "$(vcli "$n" GET forest:lock:deploy)" 'owner1'
  got="$(vcli "$n" PTTL forest:lock:deploy)"
  if ! [[ "$got" =~ ^[0-9]+$ ]] || ! [ "$got" -gt 0 ]; then fail "$label lock PTTL: $got"; fi
}

test_pubsub() { # test_pubsub NAME
  local n="$1" out="$work/pubsub.out" pid published=0
  rm -f "$out"
  (timeout 5 docker exec "$n" valkey-cli --no-auth-warning -a "$password" --csv SUBSCRIBE forest:reverb >"$out" 2>&1) &
  pid=$!
  for _ in $(seq 1 40); do
    published="$(vcli "$n" PUBLISH forest:reverb broadcast-payload || true)"
    [ "$published" = 1 ] && break
    sleep 0.1
  done
  sleep 0.2
  kill "$pid" 2>/dev/null || true
  wait "$pid" 2>/dev/null || true
  expect "Reverb pub/sub subscribers" "$published" 1
  expect_contains "Reverb pub/sub message" "$(cat "$out")" 'broadcast-payload'
}

# --- 1. Compose configuration (AOF everysec + RDB snapshots): replace 9.1.5 -> 9.2.2 -> 9.2.2 --------
start_valkey "$main_name" "$main_vol" valkey/valkey:9.1.5-alpine yes everysec --save 900 1 --save 300 100
expect_version "$main_name" 9.1.5
seed_workload "$main_name"
force_bgsave "$main_name"
docker exec "$main_name" sh -c 'test -d /data/appendonlydir && ls /data/appendonlydir | grep -q .' \
  || fail "9.1.5 did not create the appendonlydir AOF files"
pass "9.1.5 writes Horizon-style queues, cache/session TTLs, locks and both AOF and RDB files"

replace_with "$main_name" valkey/valkey:9.2.2-alpine yes everysec --save 900 1 --save 300 100
expect_version "$main_name" 9.2.2
verify_workload "$main_name" "after 9.1.5 -> 9.2.2"
test_pubsub "$main_name"
expect "queue LPOP after replacement" "$(vcli "$main_name" LPOP forest:queues:default)" 'job-a'
expect "queue EVAL LPOP after replacement" "$(vcli "$main_name" EVAL "return redis.call('lpop', KEYS[1])" 1 forest:queues:default)" 'job-b'
expect "queue length after consuming two jobs" "$(vcli "$main_name" LLEN forest:queues:default)" '1'
pass "9.2.2 reads the AOF+RDB volume: queues, cache, sessions, rate limits, locks and pub/sub work"

vcli "$main_name" SET forest:cache:written-by-9.2 'yes' >/dev/null
vcli "$main_name" RPUSH forest:queues:default job-f >/dev/null
vcli "$main_name" HSET forest:session:sess2 user_id 8 >/dev/null
force_bgsave "$main_name"
replace_with "$main_name" valkey/valkey:9.2.2-alpine yes everysec --save 900 1 --save 300 100
expect_version "$main_name" 9.2.2
expect "container replacement: cache written by 9.2" "$(vcli "$main_name" GET forest:cache:written-by-9.2)" 'yes'
expect "container replacement: queue" "$(vcli "$main_name" LRANGE forest:queues:default 0 -1 | tr '\n' ' ')" 'job-c job-f '
expect "container replacement: session" "$(vcli "$main_name" HGET forest:session:sess2 user_id)" '8'
pass "data written by 9.2.2 survives another container replacement on the same volume"

# Rollback to 9.1.5 on the same volume: the formats it wrote are still readable by 9.2, and 9.2's files load there.
replace_with "$main_name" valkey/valkey:9.1.5-alpine yes everysec --save 900 1 --save 300 100
expect_version "$main_name" 9.1.5
expect "rollback to 9.1.5: cache" "$(vcli "$main_name" GET forest:cache:written-by-9.2)" 'yes'
expect "rollback to 9.1.5: session" "$(vcli "$main_name" HGET forest:session:sess2 user_id)" '8'
pass "rolling back to 9.1.5 on the same volume still reads data written by 9.2.2"

# --- 2. AOF-only (no RDB saves): 9.1.5 writes, 9.2.2 restores from AOF --------------------------------
start_valkey "$aof_name" "$aof_vol" valkey/valkey:9.1.5-alpine yes always --save ""
vcli "$aof_name" SET forest:aof:key 'written-by-9.1' >/dev/null
vcli "$aof_name" RPUSH forest:aof:queue one two >/dev/null
vcli "$aof_name" SHUTDOWN NOSAVE >/dev/null 2>&1 || true
for _ in $(seq 1 50); do
  [ "$(docker container inspect -f '{{.State.Running}}' "$aof_name" 2>/dev/null || echo false)" = false ] && break
  sleep 0.1
done
docker run --rm --entrypoint sh -v "$aof_vol:/v:ro" valkey/valkey:9.2.2-alpine \
  -c 'test -d /v/appendonlydir && test ! -e /v/dump.rdb' \
  || fail "AOF-only phase left a dump.rdb or no appendonlydir"
docker rm -f "$aof_name" >/dev/null 2>&1 || true
start_valkey "$aof_name" "$aof_vol" valkey/valkey:9.2.2-alpine yes always --save ""
expect_version "$aof_name" 9.2.2
expect "AOF-only restore: string" "$(vcli "$aof_name" GET forest:aof:key)" 'written-by-9.1'
expect "AOF-only restore: list" "$(vcli "$aof_name" LRANGE forest:aof:queue 0 -1 | tr '\n' ' ')" 'one two '
pass "AOF-only data written by 9.1.5 restores after replacing the container with 9.2.2"

# --- 3. RDB-only (appendonly no): 9.1.5 writes an RDB, 9.2.2 restores it --------------------------------
start_valkey "$rdb_name" "$rdb_vol" valkey/valkey:9.1.5-alpine no everysec --save 900 1 --save 300 100
vcli "$rdb_name" SET forest:rdb:key 'written-by-9.1' >/dev/null
vcli "$rdb_name" HSET forest:rdb:hash field value >/dev/null
force_bgsave "$rdb_name"
docker exec "$rdb_name" sh -c 'test -d /data/appendonlydir && ls /data/appendonlydir | grep -q .' \
  && fail "appendonly no still created AOF files on 9.1.5"
replace_with "$rdb_name" valkey/valkey:9.2.2-alpine no everysec --save 900 1 --save 300 100
expect_version "$rdb_name" 9.2.2
expect "RDB-only restore: string" "$(vcli "$rdb_name" GET forest:rdb:key)" 'written-by-9.1'
expect "RDB-only restore: hash" "$(vcli "$rdb_name" HGET forest:rdb:hash field)" 'value'
pass "RDB-only data written by 9.1.5 restores after replacing the container with 9.2.2"
