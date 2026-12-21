#!/usr/bin/env bash
# Forest installer — single-host Docker Compose install into /opt/forest.
#
#   curl -fsSL https://raw.githubusercontent.com/VersoBit/forest/main/deploy/install.sh \
#     | sudo bash -s -- --domain forest.example.com --email you@example.com
#
# Options (each also settable via the environment variable in brackets):
#   --domain NAME            panel domain; agents use agents.NAME                           [FOREST_DOMAIN]
#   --email ADDRESS          Let's Encrypt account + first admin e-mail                      [FOREST_EMAIL]
#   --admin-email ADDRESS    first admin (default: --email)                                  [FOREST_ADMIN_EMAIL]
#   --version TAG            release to install (default: latest release)                    [FOREST_VERSION]
#   --observability          also run Grafana/Loki/Tempo/VictoriaMetrics (grafana.NAME)      [FOREST_OBSERVABILITY=1]
#   --tls acme|internal      internal = Caddy's local CA, for testing only (default: acme)    [FOREST_TLS]
#   --allow-local-server     let the panel make this machine a server (it then acts as root here) [FOREST_ALLOW_LOCAL_SERVER=1]
#   --cp-reserve-mb N        memory kept for the control plane on this machine, in MB (default 1536) [FOREST_CP_RESERVE_MB]
#   --repo OWNER/NAME        GitHub repository of the release (default: VersoBit/forest)         [FOREST_REPO]
#   --image-prefix PREFIX    image registry prefix (default: ghcr.io/versobit)                [FOREST_IMAGE_PREFIX]
#   --build-from-source      build images locally from --ref instead of pulling them         [FOREST_BUILD_FROM_SOURCE=1]
#   --ref REF                git ref for --build-from-source (default: --version or main)    [FOREST_REF]
#   --source-dir PATH        use deploy files from a local checkout (offline/testing)       [FOREST_DEPLOY_SOURCE]
#   --http-port N / --https-port N   non-standard ports (testing; ACME needs 80/443)        [FOREST_HTTP_PORT/FOREST_HTTPS_PORT]
#   --dir PATH               install directory (default: /opt/forest)                          [FOREST_DIR]
#   --skip-dns-check         don't require DNS to point at this host                        [FOREST_SKIP_DNS_CHECK=1]
#   --restore-from s3://latest|s3://NAME   a lost control plane: restore its backup from the DR bucket instead of
#                            starting empty (same CA and KEK: agents reconnect). Bucket settings and the DR
#                            passphrase from FOREST_BACKUP_S3_* / FOREST_BACKUP_PASSPHRASE, or asked  [FOREST_RESTORE_FROM]
#   --force                  continue on unsupported OS / low resources
#
# Re-running is safe: secrets in /opt/forest/.env are kept, settings given on the command line are updated,
# the stack is converged, and the first admin is only created once.
set -euo pipefail

FOREST_DIR="${FOREST_DIR:-/opt/forest}"
FOREST_PROJECT="${FOREST_PROJECT:-forest}"
DOMAIN="${FOREST_DOMAIN:-}"
EMAIL="${FOREST_EMAIL:-}"
ADMIN_EMAIL="${FOREST_ADMIN_EMAIL:-}"
VERSION="${FOREST_VERSION:-}"
OBSERVABILITY="${FOREST_OBSERVABILITY:-}"
ALLOW_LOCAL_SERVER="${FOREST_ALLOW_LOCAL_SERVER:-}"
CP_RESERVE="${FOREST_CP_RESERVE_MB:-}"
TLS="${FOREST_TLS:-}"
REPO="${FOREST_REPO:-}"
IMAGE_PREFIX="${FOREST_IMAGE_PREFIX:-}"
FROM_SOURCE="${FOREST_BUILD_FROM_SOURCE:-0}"
REF="${FOREST_REF:-}"
SOURCE_DIR="${FOREST_DEPLOY_SOURCE:-}"
HTTP_PORT="${FOREST_HTTP_PORT:-}"
HTTPS_PORT="${FOREST_HTTPS_PORT:-}"
SKIP_DNS="${FOREST_SKIP_DNS_CHECK:-0}"
RESTORE_FROM="${FOREST_RESTORE_FROM:-}"
FORCE=0
DEFAULT_REPO="VersoBit/forest"

if [ -t 1 ]; then B=$'\e[1m'; R=$'\e[31m'; G=$'\e[32m'; Y=$'\e[33m'; N=$'\e[0m'; else B=; R=; G=; Y=; N=; fi
info() { printf '%s==>%s %s\n' "$B" "$N" "$*"; }
ok()   { printf '  %s✓%s %s\n' "$G" "$N" "$*"; }
warn() { printf '  %s!%s %s\n' "$Y" "$N" "$*" >&2; }
die()  { printf '\n%serror:%s %s\n' "$R" "$N" "$*" >&2; exit 1; }

force_or_die() { if [ "$FORCE" = 1 ]; then warn "$1 (continuing: --force)"; else die "$2"; fi; }
os_field() { sed -n "s/^$1=//p" "${FOREST_OS_RELEASE:-/etc/os-release}" 2>/dev/null | tr -d '"' | head -1; }
SUPPORTED_OS="Ubuntu 22.04/24.04/26.04 and Debian 12"
os_supported() { case "$1:$2" in ubuntu:22.04|ubuntu:24.04|ubuntu:26.04|debian:12) return 0 ;; *) return 1 ;; esac; }

# pull_attempts VALUE : VALUE when it is a positive integer, else 4 (with a warning).
pull_attempts() {
  case "$1" in
    '' | *[!0-9]*) ;;
    *) if [ "$((10#$1))" -ge 1 ]; then echo "$((10#$1))"; return 0; fi ;;
  esac
  warn "FOREST_PULL_ATTEMPTS='$1' is not a positive number; using 4"
  echo 4
}

# pull_permanent FILE : the pull's error output is a registry refusal no retry fixes: no access, or no such image or
# tag. Registry phrases only — a network error that merely says "not found" (a DNS lookup) stays transient. Kept
# identical in deploy/install.sh and deploy/forest-ctl (deploy/tests/pull-retry.sh checks it).
pull_permanent() {
  grep -qiE 'manifest unknown|manifest (for )?[^ ]+ not found|pull access denied|requested access to the resource is denied|unauthorized:|authentication required|": denied(:|$)' "$1"
}

# pull_retry CMD... : run an image pull, retrying transient registry errors ("connection reset by peer", IPv6
# resets, 5xx) with backoff: FOREST_PULL_ATTEMPTS tries (default 4), waiting 5s, 10s, 20s ... in between. Errors no
# retry can fix (access denied, unknown manifest or tag) fail at once.
pull_retry() {
  local attempt=1 max delay="${FOREST_PULL_DELAY:-5}" err
  max="$(pull_attempts "${FOREST_PULL_ATTEMPTS:-4}")"
  err="$(mktemp "${TMPDIR:-/tmp}/.forest-pull.XXXXXX")"
  until "$@" 2>"$err"; do
    cat "$err" >&2
    if pull_permanent "$err"; then
      rm -f "$err"
      warn "image pull failed: the registry refused it (access denied, or no such image or tag); not retrying"
      return 1
    fi
    if [ "$attempt" -ge "$max" ]; then
      rm -f "$err"
      warn "image pull failed $attempt times, giving up"
      return 1
    fi
    warn "image pull failed (attempt $attempt of $max, usually a transient registry or network error); retrying in ${delay}s"
    sleep "$delay"
    attempt=$((attempt + 1)); delay=$((delay * 2))
  done
  cat "$err" >&2
  rm -f "$err"
}

# RELEASE_PUBKEY: the Ed25519 release signing key (base64 SPKI, the body of agent/internal/cli/release-signing.pub),
# pinned in by deploy/tools/release-assets.sh. Empty in this source/main copy (unpinned): SHA256SUMS is then checked
# unsigned. The per-release asset copy pins the key and verifies SHA256SUMS.sig.
RELEASE_PUBKEY=""

# verify_sums_sig DIR BASE_URL : DIR/SHA256SUMS must carry a valid BASE_URL/SHA256SUMS.sig once a key is pinned;
# anything else (no signature, a bad one, no OpenSSL 3) is fatal. Kept identical in deploy/install.sh and
# deploy/forest-ctl (deploy/tests/release-signing.sh checks it).
verify_sums_sig() {
  if [ -z "$RELEASE_PUBKEY" ]; then
    warn "no release signing key in this script: SHA256SUMS is checked unsigned"
    return 0
  fi
  command -v openssl >/dev/null 2>&1 || die "openssl is required to check the release signature (apt-get install openssl)"
  curl -fsSL --retry 3 -o "$1/SHA256SUMS.sig" "$2/SHA256SUMS.sig" \
    || die "could not download $2/SHA256SUMS.sig: refusing an unsigned release"
  printf '%s\n' "-----BEGIN PUBLIC KEY-----" "$RELEASE_PUBKEY" "-----END PUBLIC KEY-----" > "$1/release-signing.pub"
  openssl pkeyutl -verify -rawin -pubin -inkey "$1/release-signing.pub" -in "$1/SHA256SUMS" -sigfile "$1/SHA256SUMS.sig" >/dev/null 2>&1 \
    || die "SHA256SUMS does not match its signature (SHA256SUMS.sig, needs OpenSSL 3): refusing this release"
}

# verify_image_digests FILE PREFIX VERSION : the Forest images PREFIX/forest-*:VERSION on this host are the ones the
# release recorded in FILE (deploy/image-digests in the signed bundle). No FILE (a source checkout): nothing to check.
# Kept identical in deploy/install.sh and deploy/forest-ctl.
verify_image_digests() {
  local name digest refs
  [ -f "$1" ] || return 0
  while read -r name digest; do
    case "$name" in forest-control-plane | forest-edge | forest-builder) ;; *) continue ;; esac
    if ! refs="$(docker image inspect --format '{{range .RepoDigests}}{{println .}}{{end}}' "$2/$name:$3" 2>/dev/null)" ||
       ! grep -qF "@$digest" <<<"$refs"; then
      warn "$2/$name:$3 is not the image release $3 recorded ($digest)"
      return 1
    fi
  done < "$1"
}

usage() { sed -n '2,30p' "$0" 2>/dev/null | sed 's/^# \{0,1\}//' || echo "see docs/INSTALL.md"; }

while [ $# -gt 0 ]; do
  case "$1" in
    --domain) DOMAIN="$2"; shift ;;
    --email) EMAIL="$2"; shift ;;
    --admin-email) ADMIN_EMAIL="$2"; shift ;;
    --version) VERSION="$2"; shift ;;
    --observability) OBSERVABILITY=1 ;;
    --no-observability) OBSERVABILITY=0 ;;
    --allow-local-server) ALLOW_LOCAL_SERVER=1 ;;
    --cp-reserve-mb) CP_RESERVE="$2"; shift ;;
    --cp-reserve-mb=*) CP_RESERVE="${1#--cp-reserve-mb=}" ;;
    --tls) TLS="$2"; shift ;;
    --repo) REPO="$2"; shift ;;
    --image-prefix) IMAGE_PREFIX="$2"; shift ;;
    --build-from-source) FROM_SOURCE=1 ;;
    --ref) REF="$2"; shift ;;
    --source-dir) SOURCE_DIR="$2"; shift ;;
    --http-port) HTTP_PORT="$2"; shift ;;
    --https-port) HTTPS_PORT="$2"; shift ;;
    --dir) FOREST_DIR="$2"; shift ;;
    --skip-dns-check) SKIP_DNS=1 ;;
    --restore-from) RESTORE_FROM="${2:-}"; shift ;;
    --restore-from=*) RESTORE_FROM="${1#--restore-from=}" ;;
    --force) FORCE=1 ;;
    -h|--help) usage; exit 0 ;;
    *) die "unknown option: $1 (see --help)" ;;
  esac
  shift
done

ENV_FILE="$FOREST_DIR/.env"

# --- .env helpers (same format as forest-ctl) -------------------------------------------------------------
env_get() {
  local v
  v="$(grep -E "^$1=" "$ENV_FILE" 2>/dev/null | tail -1 | cut -d= -f2- || true)"
  printf '%s' "${v:-${2:-}}"
}
env_set() {
  local tmp
  tmp="$(mktemp "$FOREST_DIR/.env.XXXXXX")"
  chmod 600 "$tmp"
  if grep -qE "^$1=" "$ENV_FILE" 2>/dev/null; then
    awk -v k="$1" -v v="$2" 'BEGIN { FS = OFS = "=" } $1 == k { print k "=" v; next } { print }' "$ENV_FILE" > "$tmp"
  else
    { cat "$ENV_FILE" 2>/dev/null || true; printf '%s=%s\n' "$1" "$2"; } > "$tmp"
  fi
  mv "$tmp" "$ENV_FILE"
}
env_default() { [ -n "$(env_get "$1")" ] || env_set "$1" "$2"; }   # set only when missing (secrets)
rand_hex() { od -An -tx1 -N"$1" /dev/urandom | tr -d ' \n'; }

# Reuse settings of an existing install when flags are omitted (idempotent re-runs, upgrades of flags).
if [ -f "$ENV_FILE" ]; then
  DOMAIN="${DOMAIN:-$(env_get FOREST_DOMAIN)}"
  EMAIL="${EMAIL:-$(env_get FOREST_ACME_EMAIL)}"
  TLS="${TLS:-$(env_get FOREST_TLS)}"
  REPO="${REPO:-$(env_get FOREST_REPO)}"
  IMAGE_PREFIX="${IMAGE_PREFIX:-$(env_get FOREST_IMAGE_PREFIX)}"
  VERSION="${VERSION:-$(env_get FOREST_VERSION)}"
  HTTP_PORT="${HTTP_PORT:-$(env_get FOREST_HTTP_PORT)}"
  HTTPS_PORT="${HTTPS_PORT:-$(env_get FOREST_HTTPS_PORT)}"
  SOURCE_DIR="${SOURCE_DIR:-$(env_get FOREST_DEPLOY_SOURCE)}"
  if [ -z "$OBSERVABILITY" ]; then
    case "$(env_get COMPOSE_PROFILES)" in *observability*) OBSERVABILITY=1 ;; esac
  fi
fi
TLS="${TLS:-acme}"
REPO="${REPO:-$DEFAULT_REPO}"
HTTP_PORT="${HTTP_PORT:-80}"
HTTPS_PORT="${HTTPS_PORT:-443}"
OBSERVABILITY="${OBSERVABILITY:-0}"
ADMIN_EMAIL="${ADMIN_EMAIL:-$EMAIL}"
OWNER_LC="$(printf '%s' "${REPO%%/*}" | tr '[:upper:]' '[:lower:]')"
IMAGE_PREFIX="${IMAGE_PREFIX:-ghcr.io/$OWNER_LC}"
# Source builds are tagged locally (never pushed) unless a prefix was given explicitly.
if [ "$FROM_SOURCE" = 1 ] && [ -z "${FOREST_IMAGE_PREFIX:-}" ] && [ "$IMAGE_PREFIX" = "ghcr.io/$OWNER_LC" ]; then
  IMAGE_PREFIX="forest-local"
fi

# --- validation -----------------------------------------------------------------------------------------
[ -n "$DOMAIN" ] || die "--domain is required (e.g. --domain forest.example.com)"
grep -Eq '^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$' <<<"$DOMAIN" \
  || die "--domain '$DOMAIN' is not a valid lower-case DNS name"
case "$TLS" in acme|internal) ;; *) die "--tls must be acme or internal" ;; esac
if [ "$TLS" = acme ]; then
  [ -n "$EMAIL" ] || die "--email is required for Let's Encrypt (--tls acme)"
  { [ "$HTTP_PORT" = 80 ] && [ "$HTTPS_PORT" = 443 ]; } || die "Let's Encrypt needs ports 80/443 (use --tls internal for custom ports)"
fi
[ -n "$ADMIN_EMAIL" ] || ADMIN_EMAIL="admin@$DOMAIN"
grep -Eq '^[^@ ]+@[^@ ]+\.[^@ ]+$' <<<"$ADMIN_EMAIL" || die "invalid e-mail: $ADMIN_EMAIL"
# restore_from_valid REF : s3://latest or s3://<backup name> (forest-backup-…, no path).
restore_from_valid() {
  case "$1" in
    s3://latest) return 0 ;;
    s3://forest-backup-*) case "${1#s3://}" in */* | *..* | *[!A-Za-z0-9._-]*) return 1 ;; esac; return 0 ;;
    *) return 1 ;;
  esac
}
if [ -n "$RESTORE_FROM" ]; then
  restore_from_valid "$RESTORE_FROM" || die "--restore-from must be s3://latest or s3://forest-backup-<…> (got '$RESTORE_FROM')"
fi
AGENTS_HOST="agents.$DOMAIN"
REGISTRY_HOST="registry.$DOMAIN"
GRAFANA_HOST=""; [ "$OBSERVABILITY" = 1 ] && GRAFANA_HOST="grafana.$DOMAIN"
PORT_SUFFIX=""; [ "$HTTPS_PORT" != 443 ] && PORT_SUFFIX=":$HTTPS_PORT"

# --- preflight ------------------------------------------------------------------------------------------
preflight() {
  info "Preflight checks"
  [ "$(id -u)" = 0 ] || die "run as root (curl ... | sudo bash -s -- ...)"

  local id ver
  id="$(os_field ID)"; ver="$(os_field VERSION_ID)"
  if os_supported "$id" "$ver"; then ok "OS: $id $ver"
  else force_or_die "unsupported OS '$id $ver'" "unsupported OS '$id $ver': Forest supports $SUPPORTED_OS (--force to try anyway)"; fi

  local arch; arch="$(uname -m)"
  case "$arch" in x86_64|aarch64) ok "arch: $arch" ;; *) die "unsupported CPU architecture $arch (amd64/arm64 only)" ;; esac

  local mem_mb
  mem_mb="$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)"
  if [ "$mem_mb" -lt 1900 ]; then
    force_or_die "only ${mem_mb} MB RAM" "Forest needs at least 2 GB RAM (found ${mem_mb} MB; --force to try anyway)"
  elif [ "$mem_mb" -lt 3800 ]; then warn "${mem_mb} MB RAM: works, but 4 GB is recommended (builds are memory-hungry)"
  else ok "RAM: ${mem_mb} MB"; fi
  if [ "$OBSERVABILITY" = 1 ] && [ "$mem_mb" -lt 7600 ]; then
    warn "--observability on ${mem_mb} MB RAM is tight (8 GB recommended); consider a separate observability host"
  fi

  mkdir -p "$FOREST_DIR"
  local free_gb
  free_gb="$(df -Pk "$FOREST_DIR" | awk 'NR==2 {print int($4/1024/1024)}')"
  if [ "$free_gb" -lt 10 ]; then
    force_or_die "only ${free_gb} GB free disk" "at least 10 GB free disk needed on $FOREST_DIR (found ${free_gb} GB; --force to try anyway)"
  elif [ "$free_gb" -lt 25 ]; then warn "${free_gb} GB free disk (25+ GB recommended for artifacts, backups and images)"
  else ok "disk: ${free_gb} GB free"; fi

  local p holder edge_containers
  for p in "$HTTP_PORT" "$HTTPS_PORT"; do
    holder="$(ss -Hltnp "sport = :$p" 2>/dev/null | sed -n 's/.*users:(("\([^"]*\)".*/\1/p' | head -1 || true)"
    if [ -z "$holder" ]; then ok "port $p free"
    elif edge_containers="$(docker ps --format '{{.Names}}' 2>/dev/null)" &&
         grep -q "^${FOREST_PROJECT}-edge-" <<<"$edge_containers"; then ok "port $p in use by Forest (re-run)"
    else die "port $p is in use by '$holder'. Stop it (e.g. systemctl disable --now nginx apache2 caddy) and re-run."; fi
  done

  check_dns
}

public_ip() { curl "-$1" -fsS --max-time 6 "https://api$([ "$1" = 6 ] && echo 6).ipify.org" 2>/dev/null || true; }

resolve() {
  if command -v dig >/dev/null 2>&1; then
    { dig +short A "$1" @1.1.1.1; dig +short AAAA "$1" @1.1.1.1; } 2>/dev/null | grep -E '^[0-9a-fA-F:.]+$' || true
  else
    getent ahosts "$1" 2>/dev/null | awk '{print $1}' | sort -u || true
  fi
}

check_dns() {
  if [ "$SKIP_DNS" = 1 ] || [ "$TLS" = internal ]; then
    warn "DNS check skipped ($([ "$TLS" = internal ] && echo '--tls internal' || echo '--skip-dns-check'))"
    return 0
  fi
  local ip4 ip6 host addrs failed=0
  ip4="$(public_ip 4)"; ip6="$(public_ip 6)"
  [ -n "$ip4$ip6" ] || die "could not determine this host's public IP (no internet access?). Use --skip-dns-check if you are sure DNS is right."
  ok "public IP: ${ip4:-} ${ip6:-}"
  for host in "$DOMAIN" "$AGENTS_HOST" "$REGISTRY_HOST" $GRAFANA_HOST; do
    addrs="$(resolve "$host")"
    if { [ -n "$ip4" ] && grep -qx "$ip4" <<<"$addrs"; } || { [ -n "$ip6" ] && grep -qx "$ip6" <<<"$addrs"; }; then
      ok "DNS $host -> $(tr '\n' ' ' <<<"$addrs")"
    else
      failed=1
      if [ -z "$addrs" ]; then warn "DNS: $host does not resolve"; else warn "DNS: $host -> $(tr '\n' ' ' <<<"$addrs") (this host is ${ip4:-$ip6})"; fi
    fi
  done
  if [ "$failed" = 1 ]; then
    printf '\n  Create these DNS records at your DNS provider, wait until they resolve, then re-run:\n\n' >&2
    for host in "$DOMAIN" "$AGENTS_HOST" "$REGISTRY_HOST" $GRAFANA_HOST; do
      [ -n "$ip4" ] && printf '    %-40s A     %s\n' "$host" "$ip4" >&2
      [ -n "$ip6" ] && printf '    %-40s AAAA  %s\n' "$host" "$ip6" >&2
    done
    printf '\n  (Cloudflare: DNS only / grey cloud — the agent API uses its own certificate and mTLS.)\n' >&2
    die "DNS does not point at this host yet (or re-run with --skip-dns-check)"
  fi
}

# --- Docker ---------------------------------------------------------------------------------------------
# docker_codename ID CODENAME : the suite of Docker's apt repository to use. Docker publishes each release's own
# codename (jammy, noble, resolute; bookworm, trixie), usually some weeks after a new release ships; until then
# fall back to the previous LTS / stable suite, whose packages install and run on the newer release. Codenames
# Docker is known to publish (jammy, noble, bookworm) always use their own suite, never probed: a probe that fails
# for a network hiccup must not install another release's packages. Others are probed (with retries).
docker_codename() {
  local id="$1" codename="$2" fallback
  case "$id:$codename" in ubuntu:jammy|ubuntu:noble|debian:bookworm) echo "$codename"; return 0 ;; esac
  case "$id" in debian) fallback=bookworm ;; *) fallback=noble ;; esac
  if [ -z "$codename" ]; then echo "$fallback"; return 0; fi
  if curl -fsSI --max-time 15 --retry 3 --retry-delay 2 "https://download.docker.com/linux/$id/dists/$codename/Release" >/dev/null 2>&1; then
    echo "$codename"
  else
    warn "Docker's apt repository has no '$codename' suite (yet); using '$fallback' packages"
    echo "$fallback"
  fi
}

install_docker() {
  info "Docker"
  if command -v docker >/dev/null 2>&1 && docker compose version >/dev/null 2>&1; then
    ok "$(docker --version)"
  else
    local id codename
    id="$(os_field ID)"; codename="$(os_field VERSION_CODENAME)"
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq
    apt-get install -y -qq ca-certificates curl gnupg >/dev/null
    install -m 0755 -d /etc/apt/keyrings
    codename="$(docker_codename "$id" "$codename")"
    curl -fsSL "https://download.docker.com/linux/$id/gpg" -o /etc/apt/keyrings/docker.asc
    chmod a+r /etc/apt/keyrings/docker.asc
    echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/$id $codename stable" \
      > /etc/apt/sources.list.d/docker.list
    apt-get update -qq
    apt-get install -y -qq docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin >/dev/null
    systemctl enable --now docker >/dev/null 2>&1 || true
    ok "installed $(docker --version)"
  fi
  docker info >/dev/null 2>&1 || die "the Docker daemon is not running (systemctl status docker)"
  local cv major minor
  cv="$(docker compose version --short 2>/dev/null | sed 's/^v//')"
  major="${cv%%.*}"; minor="$(echo "$cv" | cut -d. -f2)"
  if [ "${major:-0}" -lt 2 ] || { [ "$major" = 2 ] && [ "${minor:-0}" -lt 24 ]; }; then
    die "Docker Compose $cv is too old (need 2.24+): apt-get install --only-upgrade docker-compose-plugin"
  fi
  ok "Docker Compose $cv"
  command -v openssl >/dev/null 2>&1 || apt-get install -y -qq openssl >/dev/null 2>&1 || true
}

# --- release / deploy files -----------------------------------------------------------------------------
resolve_version() {
  if [ -n "$VERSION" ]; then return 0; fi
  if [ "$FROM_SOURCE" = 1 ]; then VERSION="${REF:-main}"; return 0; fi
  VERSION="$(curl -fsSL "https://api.github.com/repos/$REPO/releases/latest" 2>/dev/null \
    | sed -n 's/.*"tag_name": *"\([^"]*\)".*/\1/p' | head -1 || true)"
  [ -n "$VERSION" ] || die "could not find the latest release of github.com/$REPO (pass --version vX.Y.Z)"
}

fetch_files() {
  info "Forest $VERSION files"
  local stage
  stage="$(mktemp -d)"
  # Our own clone (saved as FOREST_DEPLOY_SOURCE by an earlier run) is fetched again, or a re-run builds stale code.
  if [ "$FROM_SOURCE" = 1 ] && { [ -z "$SOURCE_DIR" ] || [ "$SOURCE_DIR" = "$FOREST_DIR/src" ]; }; then
    command -v git >/dev/null 2>&1 || apt-get install -y -qq git >/dev/null
    rm -rf "$FOREST_DIR/src"
    git clone -q --depth 1 --branch "${REF:-$VERSION}" "https://github.com/$REPO.git" "$FOREST_DIR/src" \
      || die "git clone of github.com/$REPO (${REF:-$VERSION}) failed"
    SOURCE_DIR="$FOREST_DIR/src"
  fi
  if [ -n "$SOURCE_DIR" ]; then
    [ -f "$SOURCE_DIR/deploy/compose.yml" ] || die "$SOURCE_DIR has no deploy/compose.yml"
    cp -R "$SOURCE_DIR/deploy" "$stage/deploy"
    cp -R "$SOURCE_DIR/observability" "$stage/observability"
    ok "from $SOURCE_DIR"
  else
    local base="https://github.com/$REPO/releases/download/$VERSION"
    curl -fsSL --retry 3 -o "$stage/forest-deploy.tar.gz" "$base/forest-deploy.tar.gz" \
      || die "download failed: $base/forest-deploy.tar.gz (does release $VERSION exist?)"
    curl -fsSL --retry 3 -o "$stage/SHA256SUMS" "$base/SHA256SUMS" || die "download failed: $base/SHA256SUMS"
    verify_sums_sig "$stage" "$base"
    (cd "$stage" && grep ' forest-deploy.tar.gz$' SHA256SUMS | sha256sum -c --quiet -) || die "checksum mismatch for forest-deploy.tar.gz"
    tar -xzf "$stage/forest-deploy.tar.gz" -C "$stage"
    ok "release bundle verified (SHA256SUMS${RELEASE_PUBKEY:+, signed})"
  fi
  local d
  for d in deploy observability; do
    rm -rf "${FOREST_DIR:?}/$d.prev"
    [ -d "$FOREST_DIR/$d" ] && mv "$FOREST_DIR/$d" "$FOREST_DIR/$d.prev"
    mv "$stage/$d" "$FOREST_DIR/$d"
  done
  rm -rf "$stage"
  mkdir -p "$FOREST_DIR/edge"
  install -m 0755 "$FOREST_DIR/deploy/forest-ctl" /usr/local/bin/forest-ctl
  ok "forest-ctl installed to /usr/local/bin/forest-ctl"
}

build_images() {
  info "Building images from source ($SOURCE_DIR, this takes a while)"
  local src="$SOURCE_DIR"
  docker build -q -f "$src/control-plane/Dockerfile" --build-arg FOREST_VERSION="$VERSION" -t "$IMAGE_PREFIX/forest-control-plane:$VERSION" "$src" >/dev/null
  ok "forest-control-plane"
  docker build -q -f "$src/deploy/builder.Dockerfile" --build-arg FOREST_VERSION="$VERSION" -t "$IMAGE_PREFIX/forest-builder:$VERSION" "$src" >/dev/null
  ok "forest-builder"
  docker build -q -f "$src/deploy/edge/Dockerfile" --build-arg FOREST_VERSION="$VERSION" -t "$IMAGE_PREFIX/forest-edge:$VERSION" "$src/deploy/edge" >/dev/null
  ok "forest-edge"
}

# --- .env -----------------------------------------------------------------------------------------------
write_env() {
  info "Configuration ($ENV_FILE)"
  umask 077
  local fresh=0
  [ -f "$ENV_FILE" ] || { fresh=1; printf '# Forest settings and secrets — generated by install.sh. Keep private; back it up (forest-ctl backup).\n' > "$ENV_FILE"; }
  chmod 600 "$ENV_FILE"

  # secrets: generated once, never rotated by re-runs
  env_default APP_KEY "base64:$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
  env_default DB_PASSWORD "$(rand_hex 24)"
  env_default REDIS_PASSWORD "$(rand_hex 24)"
  env_default REVERB_APP_ID "forest"
  env_default REVERB_APP_KEY "$(rand_hex 10)"
  env_default REVERB_APP_SECRET "$(rand_hex 20)"
  env_default FOREST_BUILDER_TOKEN "kbt_$(rand_hex 24)"
  env_default FOREST_OTLP_TOKEN "$(rand_hex 24)"
  env_default GRAFANA_ADMIN_PASSWORD "$(rand_hex 16)"

  # settings: follow the flags
  env_set FOREST_REPO "$REPO"
  env_set FOREST_IMAGE_PREFIX "$IMAGE_PREFIX"
  env_set FOREST_VERSION "$VERSION"
  env_set FOREST_DOMAIN "$DOMAIN"
  env_set FOREST_URL "https://$DOMAIN$PORT_SUFFIX"
  env_set FOREST_AGENT_API_HOST "$AGENTS_HOST"
  env_set FOREST_AGENT_API_URL "https://$AGENTS_HOST$PORT_SUFFIX/agent/v1"
  # Built-in image registry (docker builds push, servers pull; basic auth at the edge).
  env_set FOREST_REGISTRY_HOST "$REGISTRY_HOST"
  env_set FOREST_REGISTRY_URL "$REGISTRY_HOST$PORT_SUFFIX"
  env_default FOREST_REGISTRY_USERNAME forest
  env_default FOREST_REGISTRY_PASSWORD "$(rand_hex 24)"
  env_set FOREST_ACME_EMAIL "$EMAIL"
  env_set FOREST_TLS "$TLS"
  env_set FOREST_HTTP_PORT "$HTTP_PORT"
  env_set FOREST_HTTPS_PORT "$HTTPS_PORT"
  if [ "$TLS" = internal ]; then env_set FOREST_HSTS "max-age=0"; else env_set FOREST_HSTS "max-age=31536000"; fi
  env_default FOREST_EDGE_SUBNET "10.213.77.0/24"
  # Servers -> Add server -> This machine: off unless asked for (forest-ctl local-server allow|deny changes it later).
  if [ "$ALLOW_LOCAL_SERVER" = 1 ]; then env_set FOREST_HOST_ALLOW_LOCAL_SERVER 1; else env_default FOREST_HOST_ALLOW_LOCAL_SERVER 0; fi
  env_default FOREST_BACKUP_KEEP "14"
  if [ -n "$CP_RESERVE" ]; then
    case "$CP_RESERVE" in
      *[!0-9]*) warn "FOREST_CP_RESERVE_MB=$CP_RESERVE is not a number; ignoring it"; CP_RESERVE="" ;;
      *)
        local z="${CP_RESERVE%%[!0]*}"
        CP_RESERVE="${CP_RESERVE#"$z"}"
        CP_RESERVE="${CP_RESERVE:-0}"
        ;;
    esac
  fi
  if [ -n "$CP_RESERVE" ]; then env_set FOREST_CP_RESERVE_MB "$CP_RESERVE"; else env_default FOREST_CP_RESERVE_MB "1536"; fi
  if [ -n "$SOURCE_DIR" ]; then env_set FOREST_DEPLOY_SOURCE "$SOURCE_DIR"; fi
  if [ "$FROM_SOURCE" = 1 ]; then env_set FOREST_PULL 0; else env_default FOREST_PULL 1; fi

  if [ "$OBSERVABILITY" = 1 ]; then
    env_set COMPOSE_PROFILES observability
    env_set FOREST_GRAFANA_HOST "$GRAFANA_HOST"
    env_set FOREST_GRAFANA_PUBLIC_URL "https://$GRAFANA_HOST$PORT_SUFFIX"
    env_set FOREST_GRAFANA_URL "http://grafana:3000"
    env_set FOREST_LOKI_URL "http://loki:3100"
    env_set FOREST_TEMPO_URL "http://tempo:3200"
    env_set FOREST_METRICS_QUERY_URL "http://gateway:9090/prometheus"
    env_set FOREST_OTLP_ENDPOINT "https://$DOMAIN$PORT_SUFFIX/otlp"
  else
    local k
    for k in COMPOSE_PROFILES FOREST_GRAFANA_HOST FOREST_GRAFANA_PUBLIC_URL FOREST_GRAFANA_URL FOREST_LOKI_URL FOREST_TEMPO_URL FOREST_METRICS_QUERY_URL FOREST_OTLP_ENDPOINT; do
      env_set "$k" ""
    done
  fi
  if [ "$fresh" = 1 ]; then ok "generated new secrets"; else ok "kept existing secrets, updated settings"; fi
}

# The key-encryption key (/opt/forest/secrets/kek, 32 bytes from /dev/urandom, 0400, owned by the containers'
# www-data): every secret in the database is sealed under it. Created once; a re-run keeps it.
write_kek() {
  info "Key-encryption key ($FOREST_DIR/secrets/kek)"
  kctl kek init || die "could not create the key-encryption key"
}

check_subnet() {
  local subnet prefix routes filtered
  subnet="$(env_get FOREST_EDGE_SUBNET)"; prefix="${subnet%.*}."
  if routes="$(ip route 2>/dev/null)" && filtered="$(grep -v 'br-' <<<"$routes")" &&
     grep -q "^${prefix}" <<<"$filtered"; then
    die "FOREST_EDGE_SUBNET $subnet overlaps a network on this host. Set another /24 in $ENV_FILE (FOREST_EDGE_SUBNET=...) and re-run."
  fi
}

# --- start ----------------------------------------------------------------------------------------------
kctl() { FOREST_DIR="$FOREST_DIR" FOREST_PROJECT="$FOREST_PROJECT" /usr/local/bin/forest-ctl "$@"; }
dc() { COMPOSE_PROFILES="$(env_get COMPOSE_PROFILES)" FOREST_CP_RESERVE_MB="$(env_get FOREST_CP_RESERVE_MB)" docker compose -p "$FOREST_PROJECT" --env-file "$ENV_FILE" -f "$FOREST_DIR/deploy/compose.yml" "$@"; }

start_stack() {
  info "Starting Forest $VERSION"
  if [ "$(env_get FOREST_PULL 1)" != 0 ]; then
    pull_retry dc pull --quiet || die "pulling images from $IMAGE_PREFIX failed (is release $VERSION published? private packages need 'docker login ghcr.io')"
    verify_image_digests "$FOREST_DIR/deploy/image-digests" "$IMAGE_PREFIX" "$VERSION" || die "refusing images that differ from release $VERSION"
    ok "images pulled"
  fi
  if ! dc up -d --wait --wait-timeout 600 --remove-orphans; then
    dc ps -a >&2 || true
    dc logs --tail=60 control-plane agent-api edge >&2 || true
    die "the stack did not become healthy — see the logs above, then: forest-ctl doctor"
  fi
  # A re-run replaces deploy/ + observability/: recreate services whose mounted config files changed.
  kctl reload-configs || die "recreating services with changed config files failed — see: forest-ctl logs"
  ok "all services healthy"
}

setup_grafana_token() {
  [ "$OBSERVABILITY" = 1 ] || return 0
  [ -z "$(env_get FOREST_GRAFANA_TOKEN)" ] || return 0
  info "Grafana service account for Forest"
  local pass sa token
  pass="$(env_get GRAFANA_ADMIN_PASSWORD)"
  sa="$(dc exec -T grafana sh -c "wget -q -O - --header 'Content-Type: application/json' --post-data '{\"name\":\"forest\",\"role\":\"Admin\"}' http://admin:$pass@127.0.0.1:3000/api/serviceaccounts" 2>/dev/null \
    | sed -n 's/.*"id":\([0-9]*\).*/\1/p' | head -1 || true)"
  if [ -z "$sa" ]; then
    sa="$(dc exec -T grafana sh -c "wget -q -O - 'http://admin:$pass@127.0.0.1:3000/api/serviceaccounts/search?query=forest'" 2>/dev/null \
      | sed -n 's/.*"serviceAccounts":\[{"id":\([0-9]*\).*/\1/p' | head -1 || true)"
  fi
  [ -n "$sa" ] || { warn "could not create the Grafana service account (set FOREST_GRAFANA_TOKEN in $ENV_FILE manually)"; return 0; }
  token="$(dc exec -T grafana sh -c "wget -q -O - --header 'Content-Type: application/json' --post-data '{\"name\":\"forest-$(date +%s)\"}' http://admin:$pass@127.0.0.1:3000/api/serviceaccounts/$sa/tokens" 2>/dev/null \
    | sed -n 's/.*"key":"\([^"]*\)".*/\1/p' | head -1 || true)"
  [ -n "$token" ] || { warn "could not create a Grafana token (set FOREST_GRAFANA_TOKEN manually)"; return 0; }
  env_set FOREST_GRAFANA_TOKEN "$token"
  dc up -d --wait --wait-timeout 300 >/dev/null
  ok "FOREST_GRAFANA_TOKEN configured"
}

create_admin() {
  info "First administrator"
  local out password
  out="$(dc exec -T control-plane php artisan forest:admin "$ADMIN_EMAIL" --json 2>/dev/null | tail -1 || true)"
  grep -q '"user_id"' <<<"$out" || die "forest:admin failed: $out (retry: forest-ctl admin create $ADMIN_EMAIL)"
  password="$(printf '%s' "$out" | sed -n 's/.*"password":"\([^"]*\)".*/\1/p')"
  if [ -n "$password" ]; then
    ADMIN_PASSWORD="$password"
    ok "created $ADMIN_EMAIL"
  else
    ADMIN_PASSWORD=""
    ok "$ADMIN_EMAIL already exists (password unchanged; reset: forest-ctl admin reset-password $ADMIN_EMAIL)"
  fi
  record_operator_organization "$out"
}

# The first admin's organization operates the install: it alone sees the control plane's disaster recovery (the
# banner, Settings → Disaster recovery, dr.* alerts). Recorded once; a re-run never moves it.
record_operator_organization() { # record_operator_organization FOREST_ADMIN_JSON
  local id
  [ -z "$(env_get FOREST_DR_ORGANIZATION)" ] || return 0
  id="$(printf '%s' "$1" | sed -n 's/.*"organization_id":"\([0-9a-zA-Z]\{26\}\)".*/\1/p')"
  [ -n "$id" ] || { warn "could not read the first admin's organization: set FOREST_DR_ORGANIZATION in $ENV_FILE"; return 0; }
  env_set FOREST_DR_ORGANIZATION "$id"
  dc up -d --wait --wait-timeout 300 >/dev/null 2>&1 || warn "restarting with FOREST_DR_ORGANIZATION failed: forest-ctl up"
}

# --- restore a lost control plane (--restore-from) --------------------------------------------------------
# The DR settings forest-ctl needs, from the environment or asked on the terminal (stdin is the script under curl |
# bash, so /dev/tty). Secrets are read without echo, kept in unexported shell variables and handed to forest-ctl
# only in its environment (prefix assignments, never a command line) or 0600 files removed on exit.
restore_prompt() { # restore_prompt KEY LABEL SECRET DEFAULT
  local value="${!1:-}"
  if [ -z "$value" ] && [ -r /dev/tty ] && [ -w /dev/tty ]; then
    printf '  %s%s: ' "$2" "${4:+ [$4]}" > /dev/tty
    if [ "$3" = 1 ]; then IFS= read -rs value < /dev/tty || true; printf '\n' > /dev/tty
    else IFS= read -r value < /dev/tty || true; fi
  fi
  value="${value:-$4}"
  [ -n "$value" ] || die "--restore-from needs $1 (set it in the environment)"
  printf -v "R_$1" '%s' "$value"
}

collect_restore_settings() {
  restore_prompt FOREST_BACKUP_S3_ENDPOINT "S3 endpoint of the DR bucket (https://…)" 0 ""
  restore_prompt FOREST_BACKUP_S3_BUCKET "Bucket" 0 ""
  restore_prompt FOREST_BACKUP_S3_REGION "Region" 0 "us-east-1"
  restore_prompt FOREST_BACKUP_S3_PREFIX "Key prefix" 0 "forest"
  restore_prompt FOREST_BACKUP_S3_ACCESS_KEY "Access key id" 0 ""
  restore_prompt FOREST_BACKUP_S3_SECRET_KEY "Secret access key" 1 ""
  restore_prompt FOREST_BACKUP_PASSPHRASE "DR passphrase" 1 ""
}

restore_control_plane() {
  info "Restoring the control plane from $RESTORE_FROM"
  collect_restore_settings
  if [ "$(env_get FOREST_PULL 1)" != 0 ]; then
    pull_retry dc pull --quiet || die "pulling images from $IMAGE_PREFIX failed"
    verify_image_digests "$FOREST_DIR/deploy/image-digests" "$IMAGE_PREFIX" "$VERSION" || die "refusing images that differ from release $VERSION"
    ok "images pulled"
  fi
  # The backup's .env, KEK, Fleet CA and edge PKI replace this fresh install's; this host's version and image source
  # are kept (forest-ctl restore pins them).
  FOREST_BACKUP_S3_ENDPOINT="$R_FOREST_BACKUP_S3_ENDPOINT" FOREST_BACKUP_S3_BUCKET="$R_FOREST_BACKUP_S3_BUCKET" \
    FOREST_BACKUP_S3_REGION="$R_FOREST_BACKUP_S3_REGION" FOREST_BACKUP_S3_PREFIX="$R_FOREST_BACKUP_S3_PREFIX" \
    FOREST_BACKUP_S3_ACCESS_KEY="$R_FOREST_BACKUP_S3_ACCESS_KEY" FOREST_BACKUP_S3_SECRET_KEY="$R_FOREST_BACKUP_S3_SECRET_KEY" \
    FOREST_BACKUP_PASSPHRASE="$R_FOREST_BACKUP_PASSPHRASE" \
    kctl restore "$RESTORE_FROM" --yes || die "the restore failed (see above). Fix it and re-run with the same --restore-from"
  # Only now the schedule: a timer that ran before a failed restore would upload an empty install as the latest.
  local secret pass
  RESTORE_TMP="$(mktemp -d)"; chmod 700 "$RESTORE_TMP"
  trap 'rm -rf "$RESTORE_TMP"' EXIT
  secret="$RESTORE_TMP/secret"; pass="$RESTORE_TMP/pass"
  ( umask 077; printf '%s\n' "$R_FOREST_BACKUP_S3_SECRET_KEY" > "$secret"; printf '%s\n' "$R_FOREST_BACKUP_PASSPHRASE" > "$pass" )
  if ! kctl dr setup --yes --endpoint "$R_FOREST_BACKUP_S3_ENDPOINT" --bucket "$R_FOREST_BACKUP_S3_BUCKET" \
      --region "$R_FOREST_BACKUP_S3_REGION" --prefix "$R_FOREST_BACKUP_S3_PREFIX" --access-key "$R_FOREST_BACKUP_S3_ACCESS_KEY" \
      --secret-key-file "$secret" --passphrase-file "$pass"; then
    warn "restored, but scheduling backups failed: run forest-ctl dr setup"
  fi
  rm -rf "$RESTORE_TMP"
  local restored
  restored="$(env_get FOREST_DOMAIN)"
  if [ "$restored" != "$DOMAIN" ]; then
    warn "the backup is of $restored (not --domain $DOMAIN): the panel answers on $restored; point its DNS here"
  fi
  DOMAIN="$restored"; AGENTS_HOST="$(env_get FOREST_AGENT_API_HOST)"; REGISTRY_HOST="$(env_get FOREST_REGISTRY_HOST)"
  ok "control plane restored: agents reconnect with their certificates once $AGENTS_HOST points here"
}

summary() {
  printf '\n%sForest %s is running.%s\n\n' "$B" "$VERSION" "$N"
  printf '  Panel        https://%s%s\n' "$DOMAIN" "$PORT_SUFFIX"
  printf '  Agent API    https://%s%s/agent/v1  (mTLS, Fleet CA)\n' "$AGENTS_HOST" "$PORT_SUFFIX"
  printf '  Registry     https://%s%s  (built-in image registry; user forest, FOREST_REGISTRY_PASSWORD in %s)\n' "$REGISTRY_HOST" "$PORT_SUFFIX" "$ENV_FILE"
  [ -n "$GRAFANA_HOST" ] && printf '  Grafana      https://%s%s  (admin / GRAFANA_ADMIN_PASSWORD in %s)\n' "$GRAFANA_HOST" "$PORT_SUFFIX" "$ENV_FILE"
  if [ -n "${ADMIN_PASSWORD:-}" ]; then
    printf '\n  %sAdmin login  %s\n  Password     %s%s\n' "$B" "$ADMIN_EMAIL" "$ADMIN_PASSWORD" "$N"
    printf '  (shown once — store it in a password manager)\n'
  fi
  printf '\n  Next: forest-ctl status | forest-ctl doctor | forest-ctl backup\n'
  printf '  %sSave the emergency kit now:%s forest-ctl kek export /root/forest-emergency-kit.txt — the key that\n' "$Y" "$N"
  printf '  decrypts every secret Forest stores. Keep it offline, apart from the backups, then delete it from this host.\n'
  printf '  %sBack up regularly and copy backups off this host:%s they contain the Fleet CA — losing it\n' "$Y" "$N"
  printf '  means re-enrolling every server. Docs: https://github.com/%s/blob/main/docs/INSTALL.md\n\n' "$REPO"
}

main() {
  preflight
  install_docker
  resolve_version
  fetch_files
  write_env
  write_kek
  check_subnet
  # state/host + forest-host.path (the panel's update button), forestcp.slice (the panel's reserved share).
  kctl ensure-host || die "forest-ctl ensure-host failed (see above)"
  if [ "$FROM_SOURCE" = 1 ]; then build_images; fi
  if [ -n "$RESTORE_FROM" ]; then
    restore_control_plane
    ADMIN_PASSWORD=""
    summary
    return 0
  fi
  start_stack
  setup_grafana_token
  create_admin
  summary
}

# stdin is the script itself under `curl | bash`: never let a command read it. deploy/tests/*.sh source the
# script (FOREST_INSTALL_SOURCED=1) for function-level tests.
if [ "${FOREST_INSTALL_SOURCED:-0}" != 1 ]; then main </dev/null; fi
