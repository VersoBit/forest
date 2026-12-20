#!/usr/bin/env bash
# Smoke test for the built-in Distribution Registry upgrade (2.8.3 -> 3.1.4) with the control plane's
# Docker Registry v2 token auth contract:
#   - Distribution 3 verifies JWTs signed with the registry token key (rootcertbundle) and looks up the key by
#     its RFC 7638 JWK thumbprint in the `kid` header;
#   - a v2 (2.8.3) volume keeps its docker/registry/v2 layout: an image pushed and pinned by digest under 2.8.3 is
#     readable after replacing the container with 3.1.4 on the same volume, pushes keep the digest, and a rollback
#     to 2.8.3 still reads what 3.1.4 wrote (old libtrust `kid` tokens included);
#   - operator credentials get the requested access; a scoped credential only gets its repository (and
#     sub-repositories) and allowed actions (pull vs pull+push), so it cannot push or pull another repository.
# Everything runs on loopback ports, with unique container/volume names and temp credentials, and is removed on exit.
# Needs Docker (skipped without it), plus curl, openssl and python3.
#   deploy/tests/registry-smoke.sh
set -euo pipefail

fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
pass() { printf 'ok - %s\n' "$*"; }
if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then echo "skip - no docker"; exit 0; fi
for tool in curl openssl python3; do
  command -v "$tool" >/dev/null 2>&1 || { echo "skip - no $tool"; exit 0; }
done

work="$(mktemp -d "${TMPDIR:-/tmp}/forest-registry-smoke.XXXXXX")"
suffix="$$$RANDOM"
name="forest-registry-smoke-$suffix"
vol="forest-registry-smoke-$suffix-data"
repo="forest/smoke$suffix"
other_repo="forest/other$suffix"
op_password="operator-$suffix-secret"
pull_user="forest-scoped"
pull_password="pull-$suffix-secret"
push_user="forest-scoped-builder"
push_password="push-$suffix-secret"
token_pid=""
local_image_id=""
token_port="$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1]); s.close()')"
reg_port="$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1]); s.close()')"
host="127.0.0.1:$reg_port"
realm="http://127.0.0.1:$token_port/api/internal/registry/token"
op_cfg="$work/docker-operator"
pull_cfg="$work/docker-pull"
push_cfg="$work/docker-push"

cleanup() {
  if [ -n "$token_pid" ]; then kill "$token_pid" 2>/dev/null || true; wait "$token_pid" 2>/dev/null || true; fi
  docker rm -f "$name" >/dev/null 2>&1 || true
  if [ -n "$local_image_id" ]; then docker image rm -f "$local_image_id" >/dev/null 2>&1 || true; fi
  docker volume rm "$vol" >/dev/null 2>&1 || true
  rm -rf "$work"
}
trap cleanup EXIT
for cfg in "$op_cfg" "$pull_cfg" "$push_cfg"; do mkdir -p "$cfg"; done

openssl req -x509 -newkey rsa:3072 -nodes -sha256 -days 1 -subj /CN=forest-registry-token \
  -keyout "$work/key.pem" -out "$work/crt.pem" >/dev/null 2>&1 || fail "openssl could not create the registry token key"
chmod 755 "$work"; chmod 644 "$work/crt.pem"; chmod 600 "$work/key.pem"
docker volume create "$vol" >/dev/null

cat > "$work/token_server.py" <<'PY'
import argparse, base64, hashlib, json, re, subprocess, sys, time, uuid
from datetime import datetime, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qsl, urlparse

def b64url(data):
    return base64.urlsafe_b64encode(data).rstrip(b"=").decode()

def read_text(args):
    return subprocess.check_output(args, text=True).strip()

def key_ids(key):
    modulus = read_text(["openssl", "rsa", "-in", key, "-noout", "-modulus"]).split("=", 1)[1]
    n = int(modulus, 16).to_bytes((len(modulus) + 1) // 2, "big").lstrip(b"\x00")
    e = (65537).to_bytes(3, "big")  # default OpenSSL RSA public exponent
    jwk = '{"e":"' + b64url(e) + '","kty":"RSA","n":"' + b64url(n) + '"}'
    jwk_thumbprint = b64url(hashlib.sha256(jwk.encode()).digest())
    der = subprocess.check_output(["openssl", "pkey", "-in", key, "-pubout", "-outform", "DER"])
    bits = "".join(f"{byte:08b}" for byte in hashlib.sha256(der).digest()[:30])
    alphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567"
    encoded = "".join(alphabet[int(bits[i:i + 5], 2)] for i in range(0, len(bits), 5))
    libtrust = ":".join(encoded[i:i + 4] for i in range(0, len(encoded), 4))
    return {"jwk": jwk_thumbprint, "libtrust": libtrust}

parser = argparse.ArgumentParser()
parser.add_argument("--port", type=int, required=True)
parser.add_argument("--key", required=True)
parser.add_argument("--kid-mode", choices=("jwk", "libtrust"), required=True)
parser.add_argument("--operator-password", required=True)
parser.add_argument("--pull-password", required=True)
parser.add_argument("--push-password", required=True)
parser.add_argument("--repo", required=True)
args = parser.parse_args()
kid = key_ids(args.key)[args.kid_mode]
grants = {
    ("forest", args.operator_password): (None, ["*"]),
    ("forest-scoped", args.pull_password): ([args.repo], ["pull"]),
    ("forest-scoped-builder", args.push_password): ([args.repo], ["pull", "push"]),
}

def jwt(subject, access):
    now = int(time.time())
    header = {"typ": "JWT", "alg": "RS256", "kid": kid}
    claims = {"iss": "forest", "sub": subject, "aud": "forest-registry", "exp": now + 300, "nbf": now - 30,
              "iat": now, "jti": uuid.uuid4().hex, "access": access}
    signing = b64url(json.dumps(header, separators=(",", ":")).encode()) + "." + \
              b64url(json.dumps(claims, separators=(",", ":")).encode())
    signature = subprocess.check_output(["openssl", "dgst", "-sha256", "-sign", args.key], input=signing.encode())
    return signing + "." + b64url(signature)

class Handler(BaseHTTPRequestHandler):
    def log_message(self, fmt, *fmt_args):
        pass

    def send_json(self, status, payload, headers=None):
        body = json.dumps(payload).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        for key, value in (headers or {}).items():
            self.send_header(key, value)
        self.end_headers()
        self.wfile.write(body)

    def do_POST(self):
        # Like the control plane's GET-only Laravel route, answer 405 so containerd/Docker 29 falls back to
        # the Docker Registry v2 GET token request with basic auth (auth.FetchToken).
        self.send_response(405)
        self.send_header("Allow", "GET")
        self.send_header("Content-Length", "0")
        self.end_headers()

    def do_GET(self):
        parsed = urlparse(self.path)
        if parsed.path == "/healthz":
            self.send_response(200); self.end_headers(); self.wfile.write(b"ok"); return
        if parsed.path != "/api/internal/registry/token":
            self.send_json(404, {"errors": [{"code": "NOT_FOUND", "message": "not found"}]}); return
        auth = self.headers.get("Authorization", "")
        username = password = None
        if auth.startswith("Basic "):
            try:
                username, password = base64.b64decode(auth[6:]).decode().split(":", 1)
            except Exception:
                pass
        credentials = (username, password)
        if credentials not in grants:
            self.send_json(401, {"errors": [{"code": "UNAUTHORIZED", "message": "authentication required"}]},
                           {"WWW-Authenticate": 'Basic realm="forest-registry"'})
            return
        repositories, allowed_actions = grants[credentials]
        access = []
        for scope in parse_qsl(parsed.query, keep_blank_values=True):
            if scope[0] != "scope":
                continue
            for item in scope[1].split():
                match = re.match(r"^([a-z]+):(.+):([a-z*,]+)$", item)
                if not match:
                    continue
                kind, repo, actions = match.groups()
                requested = list(dict.fromkeys(actions.split(",")))
                if repositories is None:
                    actions = requested
                elif kind != "repository" or not any(repo == r or repo.startswith(r + "/") for r in repositories):
                    actions = []
                else:
                    actions = [action for action in requested if action in allowed_actions]
                if actions:
                    access.append({"type": kind, "name": repo, "actions": actions})
        token = jwt(username, access)
        self.send_json(200, {"token": token, "access_token": token, "expires_in": 300,
                             "issued_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")},
                       {"Cache-Control": "no-store"})

ThreadingHTTPServer(("127.0.0.1", args.port), Handler).serve_forever()
PY

start_token_server() { # start_token_server jwk|libtrust
  local mode="$1"
  if [ -n "$token_pid" ]; then kill "$token_pid" 2>/dev/null || true; wait "$token_pid" 2>/dev/null || true; token_pid=""; fi
  python3 "$work/token_server.py" --port "$token_port" --key "$work/key.pem" --kid-mode "$mode" \
    --operator-password "$op_password" --pull-password "$pull_password" --push-password "$push_password" --repo "$repo" \
    >"$work/token-server-$mode.log" 2>&1 &
  token_pid=$!
  for _ in $(seq 1 50); do
    curl -fsS "http://127.0.0.1:$token_port/healthz" >/dev/null 2>&1 && return 0
    kill -0 "$token_pid" 2>/dev/null || { cat "$work/token-server-$mode.log" >&2; fail "token server did not start"; }
    sleep 0.1
  done
  fail "token server did not answer /healthz"
}

start_registry() { # start_registry 2.8.3|3.1.4
  local tag="$1"
  docker rm -f "$name" >/dev/null 2>&1 || true
  docker run -d --name "$name" -p "127.0.0.1:$reg_port:5000" \
    --read-only --tmpfs /tmp --cap-drop ALL --security-opt no-new-privileges:true \
    -v "$vol:/var/lib/registry" -v "$work/crt.pem:/etc/forest/registry-token.crt:ro" \
    -e REGISTRY_STORAGE_DELETE_ENABLED=true \
    -e REGISTRY_HTTP_RELATIVEURLS=true \
    -e REGISTRY_LOG_LEVEL=warn \
    -e REGISTRY_AUTH=token \
    -e REGISTRY_AUTH_TOKEN_REALM="$realm" \
    -e REGISTRY_AUTH_TOKEN_SERVICE=forest-registry \
    -e REGISTRY_AUTH_TOKEN_ISSUER=forest \
    -e REGISTRY_AUTH_TOKEN_ROOTCERTBUNDLE=/etc/forest/registry-token.crt \
    -e REGISTRY_HTTP_DEBUG_ADDR=127.0.0.1:5001 \
    "registry:$tag" >/dev/null
  local code
  for _ in $(seq 1 80); do
    code="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$reg_port/v2/" || true)"
    [ "$code" = 401 ] && return 0
    kill -0 "$token_pid" 2>/dev/null || true
    sleep 0.25
  done
  docker logs "$name" 2>&1 | tail -20 >&2
  fail "registry:$tag did not start on http://$host (last /v2/ code: ${code:-none})"
}

docker_login() { # docker_login CFG USER PASS
  local out
  if ! out="$(printf '%s' "$3" | DOCKER_CONFIG="$1" docker login "$host" -u "$2" --password-stdin 2>&1)"; then
    printf '%s\n' "$out" >&2
    return 1
  fi
}

push_digest() { # push_digest CFG REF -> prints the pushed digest
  local out
  out="$(DOCKER_CONFIG="$1" docker push "$2" 2>&1)" || { printf '%s\n' "$out" >&2; return 1; }
  printf '%s\n' "$out" | sed -n 's/.*digest: \(sha256:[0-9a-f]*\).*/\1/p' | tail -1
}

token_for() { # token_for USER PASS SCOPE...
  local user="$1" pass="$2"; shift 2
  local args=(-fsS -u "$user:$pass" -G "$realm" --data-urlencode "service=forest-registry") scope
  for scope in "$@"; do args+=(--data-urlencode "scope=$scope"); done
  curl "${args[@]}"
}

bearer_token() { # bearer_token USER PASS SCOPE... -> the JWT
  token_for "$@" | python3 -c 'import json, sys; print(json.load(sys.stdin)["token"])'
}

api_get() { # api_get TOKEN PATH -> HTTP code; body in $work/api-body, headers in $work/api-headers
  curl -sS -o "$work/api-body" -D "$work/api-headers" -w '%{http_code}' -H "Authorization: Bearer $1" \
    -H 'Accept: application/vnd.docker.distribution.manifest.v2+json, application/vnd.oci.image.manifest.v1+json' \
    "http://$host$2"
}

mkdir -p "$work/layer"
printf 'registry smoke %s\n' "$suffix" > "$work/layer/file.txt"
tar -cf "$work/layer.tar" -C "$work/layer" file.txt
local_image_id="$(docker import "$work/layer.tar" "127.0.0.1:$reg_port/$repo:imported")"
[ -n "$local_image_id" ] || fail "docker import did not create a local image"

# --- Phase 1: 2.8.3 (old libtrust `kid`) writes the baseline image into the volume ---------------------------
start_token_server libtrust
start_registry 2.8.3
challenge="$(curl -sS -D - -o /dev/null "http://$host/v2/" | tr -d '\r' | grep -i '^www-authenticate:' || true)"
case "$challenge" in *"realm=\"$realm\""*"service=\"forest-registry\""*) ;; *) fail "registry:2.8.3 challenge: $challenge" ;; esac
docker_login "$op_cfg" forest "$op_password" || fail "operator login failed on registry:2.8.3"
DOCKER_CONFIG="$op_cfg" docker tag "$local_image_id" "$host/$repo:v2"
digest_v2="$(push_digest "$op_cfg" "$host/$repo:v2")" || fail "push to registry:2.8.3 failed"
[[ "$digest_v2" == sha256:* ]] || fail "push to registry:2.8.3 returned no digest"
pass "registry:2.8.3 accepts the old libtrust kid token and stores $repo:v2 ($digest_v2)"

docker rm -f "$name" >/dev/null
docker run --rm --entrypoint sh -v "$vol:/v:ro" registry:3.1.4 -c 'test -d /v/docker/registry/v2/repositories' \
  || fail "registry:2.8.3 did not write the docker/registry/v2 storage layout"
pass "the v2 volume keeps the docker/registry/v2 layout"

# --- Phase 2: 3.1.4 (RFC 7638 JWK thumbprint `kid`) on the same volume -------------------------------------
start_token_server jwk
start_registry 3.1.4
docker exec "$name" wget -q -O /dev/null http://127.0.0.1:5001/debug/health \
  || fail "registry:3.1.4 loopback debug health endpoint failed"
[ "$(curl -s -o /dev/null -w '%{http_code}' "http://$host/v2/")" = 401 ] || fail "registry:3.1.4 /v2/ is not token protected"
pass "registry:3.1.4 starts read-only with the hardened flags and answers /debug/health"

docker_login "$op_cfg" forest "$op_password" || fail "operator login failed on registry:3.1.4"
pull_out="$(DOCKER_CONFIG="$op_cfg" docker pull "$host/$repo@$digest_v2" 2>&1)" || {
  printf '%s\n' "$pull_out" >&2; fail "registry:3.1.4 could not pull the v2 digest $digest_v2"; }
grep -q "Digest: $digest_v2" <<<"$pull_out" || fail "registry:3.1.4 pull did not preserve the v2 digest: $pull_out"
pass "a v2 digest pinned image pulls unchanged through registry:3.1.4"

op_token="$(bearer_token forest "$op_password" "repository:$repo:pull,push")"
code="$(api_get "$op_token" "/v2/$repo/manifests/$digest_v2")"
[ "$code" = 200 ] || fail "operator manifest by digest -> $code"
grep -qi "^docker-content-digest: $digest_v2" "$work/api-headers" || fail "manifest digest header differs: $(cat "$work/api-headers")"
op_token="$(bearer_token forest "$op_password" "repository:$repo:pull")"
code="$(api_get "$op_token" "/v2/$repo/tags/list")"
if [ "$code" = 200 ] && grep -q '"v2"' "$work/api-body"; then :; else fail "tags/list after upgrade: $code $(cat "$work/api-body")"; fi
pass "the retained v2 tag and digest manifest are served by registry:3.1.4"

docker tag "$local_image_id" "$host/$repo:v3-copy"
push_out="$(push_digest "$op_cfg" "$host/$repo:v3-copy")" \
  || fail "operator push of a new tag failed on registry:3.1.4"
[ "$push_out" = "$digest_v2" ] || fail "a new tag push changed the digest: got $push_out, want $digest_v2"
[ "$(api_get "$op_token" "/v2/$repo/manifests/$digest_v2")" = 200 ] || fail "digest manifest missing after new tag push"
pass "pushing the same image under a new tag preserves the digest ($digest_v2)"

# Scoped pull credential: only its repository and sub-repositories, and only pull.
pull_token="$(token_for "$pull_user" "$pull_password" "repository:$repo:pull,push" "repository:$repo/app:pull" "repository:$other_repo:pull" "registry:catalog:*" \
  | python3 -c '
import base64, json, sys
d = json.load(sys.stdin)
token = d["token"]
payload = token.split(".")[1]
claims = json.loads(base64.urlsafe_b64decode(payload + "=" * (-len(payload) % 4)))
expected = [{"type": "repository", "name": sys.argv[1], "actions": ["pull"]},
            {"type": "repository", "name": sys.argv[1] + "/app", "actions": ["pull"]}]
assert claims.get("access") == expected, claims.get("access")
print(token)' "$repo")" || fail "the token server did not intersect a scoped pull grant correctly"
[ "$(api_get "$pull_token" "/v2/$repo/manifests/$digest_v2")" = 200 ] || fail "scoped pull token cannot read its repository"
[ "$(api_get "$pull_token" "/v2/$repo/app/tags/list")" = 404 ] || fail "scoped pull token is not allowed on its sub-repository (expected 404 NAME_UNKNOWN)"
[ "$(api_get "$pull_token" "/v2/$other_repo/tags/list")" = 401 ] || fail "scoped pull token reached another repository"
docker_login "$pull_cfg" "$pull_user" "$pull_password" || fail "scoped pull user could not log in"
DOCKER_CONFIG="$pull_cfg" docker tag "$local_image_id" "$host/$repo:denied-push"
if DOCKER_CONFIG="$pull_cfg" docker push "$host/$repo:denied-push" >"$work/denied-push.log" 2>&1; then
  fail "a pull-only credential pushed a tag: $(cat "$work/denied-push.log")"
fi
DOCKER_CONFIG="$pull_cfg" docker image rm "$host/$repo:denied-push" >/dev/null 2>&1 || true
if docker_login "$pull_cfg" "$pull_user" wrong-password >/dev/null 2>&1; then
  fail "the token server accepted a wrong password"
fi
pass "scoped pull credentials are limited to their repository/sub-repositories and cannot push"

# Scoped push credential: pull+push on its repository/sub-repositories, nothing elsewhere.
docker_login "$push_cfg" "$push_user" "$push_password" || fail "scoped push user could not log in"
docker tag "$local_image_id" "$host/$repo:scoped-push"
push_out="$(push_digest "$push_cfg" "$host/$repo:scoped-push")" || fail "scoped push credential could not push its repository"
[ "$push_out" = "$digest_v2" ] || fail "scoped push changed the digest: $push_out"
docker tag "$local_image_id" "$host/$repo/app:scoped-push"
push_out="$(push_digest "$push_cfg" "$host/$repo/app:scoped-push")" || fail "scoped push credential could not push its sub-repository"
[ "$push_out" = "$digest_v2" ] || fail "scoped push to sub-repository changed the digest: $push_out"
docker tag "$local_image_id" "$host/$other_repo:denied-push"
if DOCKER_CONFIG="$push_cfg" docker push "$host/$other_repo:denied-push" >"$work/denied-other.log" 2>&1; then
  fail "a scoped credential pushed to another repository: $(cat "$work/denied-other.log")"
fi
DOCKER_CONFIG="$push_cfg" docker image rm "$host/$other_repo:denied-push" >/dev/null 2>&1 || true
pass "scoped push credentials cover only their repository/sub-repositories and preserve digests"

# --- Phase 3: rollback to 2.8.3 on the same volume reads what 3.1.4 wrote ---------------------------------
docker rm -f "$name" >/dev/null
# forest-ctl registry gc stops the registry and runs the Distribution 3 binary with its new config path
# as `compose run --rm ... registry` (same hardened flags, env and certificate mount as the service).
docker run --rm --read-only --tmpfs /tmp --cap-drop ALL --security-opt no-new-privileges:true \
  -v "$vol:/var/lib/registry" -v "$work/crt.pem:/etc/forest/registry-token.crt:ro" \
  -e REGISTRY_STORAGE_DELETE_ENABLED=true \
  -e REGISTRY_HTTP_RELATIVEURLS=true \
  -e REGISTRY_LOG_LEVEL=warn \
  -e REGISTRY_AUTH=token \
  -e REGISTRY_AUTH_TOKEN_REALM="$realm" \
  -e REGISTRY_AUTH_TOKEN_SERVICE=forest-registry \
  -e REGISTRY_AUTH_TOKEN_ISSUER=forest \
  -e REGISTRY_AUTH_TOKEN_ROOTCERTBUNDLE=/etc/forest/registry-token.crt \
  -e REGISTRY_HTTP_DEBUG_ADDR=127.0.0.1:5001 \
  registry:3.1.4 garbage-collect --delete-untagged --dry-run /etc/distribution/config.yml >"$work/gc.log" 2>&1 \
  || { cat "$work/gc.log" >&2; fail "registry:3.1.4 garbage-collect failed with /etc/distribution/config.yml"; }
pass "registry:3.1.4 garbage-collect --delete-untagged --dry-run accepts /etc/distribution/config.yml"
start_token_server libtrust
start_registry 2.8.3
docker_login "$op_cfg" forest "$op_password" || fail "operator login failed on the rolled-back registry:2.8.3"
rollback_out="$(DOCKER_CONFIG="$op_cfg" docker pull "$host/$repo@$digest_v2" 2>&1)" || {
  printf '%s\n' "$rollback_out" >&2; fail "2.8.3 could not read the v3-written digest after rollback"; }
grep -q "Digest: $digest_v2" <<<"$rollback_out" || fail "rollback pull digest mismatch: $rollback_out"
op_token="$(bearer_token forest "$op_password" "repository:$repo:pull")"
[ "$(api_get "$op_token" "/v2/$repo/tags/list")" = 200 ] || fail "2.8.3 tags/list after rollback"
for tag in v2 v3-copy scoped-push; do
  grep -q "\"$tag\"" "$work/api-body" || fail "2.8.3 tags/list missing $tag after rollback: $(cat "$work/api-body")"
done
[ "$(api_get "$op_token" "/v2/$repo/manifests/$digest_v2")" = 200 ] || fail "2.8.3 manifest by digest after rollback"
pass "rolling back to 2.8.3 on the same volume still reads the 3.1.4 tags and digest"
