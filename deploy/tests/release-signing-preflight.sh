#!/usr/bin/env bash
# Regression test for deploy/tools/release-signing-preflight.sh: matching Ed25519 material is accepted; EC keys,
# mismatched Ed25519 keys, the placeholder, malformed keys and empty/missing secrets are refused; temporary files are
# cleaned up and the secret is never printed. Needs OpenSSL 3 (skipped without).
#   deploy/tests/release-signing-preflight.sh
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
helper="$here/../tools/release-signing-preflight.sh"
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
pass() { printf 'ok - %s\n' "$*"; }
if ! openssl_help="$(openssl pkeyutl -help 2>&1)" || ! grep -q rawin <<<"$openssl_help"; then echo "skip - no OpenSSL 3"; exit 0; fi

work="$(mktemp -d "${TMPDIR:-/tmp}/forest-release-preflight.XXXXXX")"
trap 'rm -rf -- "$work"' EXIT
pub="$work/release-signing.pub"
scratch="$work/tmp"
out="$work/out"

openssl genpkey -algorithm ED25519 -out "$work/ed25519.key" 2>/dev/null
openssl genpkey -algorithm ED25519 -out "$work/other.key" 2>/dev/null
openssl pkey -in "$work/ed25519.key" -pubout -out "$work/ed25519.pub" 2>/dev/null
openssl pkey -in "$work/other.key" -pubout -out "$work/other.pub" 2>/dev/null
openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:prime256v1 -out "$work/ec.key" 2>/dev/null
openssl pkey -in "$work/ec.key" -pubout -out "$work/ec.pub" 2>/dev/null

run() { # run SECRET PUBLISHED_PUB [UNSET]
  local secret="$1" published="$2" mode="${3:-set}"
  cp "$published" "$pub"
  rm -rf -- "$scratch"
  mkdir -p "$scratch"
  if [ "$mode" = unset ]; then
    env -u FOREST_RELEASE_SIGNING_KEY RUNNER_TEMP="$scratch" TMPDIR="$scratch" bash "$helper" "$pub" >"$out" 2>&1
  else
    env FOREST_RELEASE_SIGNING_KEY="$secret" RUNNER_TEMP="$scratch" TMPDIR="$scratch" bash "$helper" "$pub" >"$out" 2>&1
  fi
}

check_clean() {
  [ -z "$(find "$scratch" -mindepth 1 -print -quit)" ] || fail "$1: temporary files left: $(find "$scratch" -mindepth 1)"
  if grep -q 'BEGIN PRIVATE KEY' "$out"; then fail "$1: output contained secret material"; fi
}

expect_accept() { # expect_accept LABEL SECRET PUBLISHED_PUB
  if ! run "$2" "$3"; then fail "rejected $1: $(cat "$out")"; fi
  check_clean "$1"
  pass "accepted $1"
}

expect_refuse() { # expect_refuse LABEL SECRET PUBLISHED_PUB [UNSET]
  if run "$2" "$3" "${4:-set}"; then fail "accepted $1"; fi
  check_clean "$1"
  pass "refused $1"
}

expect_accept "matching Ed25519 key pair" "$(cat "$work/ed25519.key")" "$work/ed25519.pub"
expect_refuse "mismatched Ed25519 public key" "$(cat "$work/other.key")" "$work/ed25519.pub"
expect_refuse "matching EC key pair" "$(cat "$work/ec.key")" "$work/ec.pub"
expect_refuse "Ed25519 public key with EC private key" "$(cat "$work/ec.key")" "$work/ed25519.pub"
expect_refuse "EC public key with Ed25519 private key" "$(cat "$work/ed25519.key")" "$work/ec.pub"

printf '%s\n' "# Populate with VersoBit's Forest Ed25519 public key before tagging a production release." > "$work/placeholder.pub"
expect_refuse "placeholder public key" "$(cat "$work/ed25519.key")" "$work/placeholder.pub"
printf 'not a public key\n' > "$work/garbage.pub"
expect_refuse "malformed non-placeholder public key" "$(cat "$work/ed25519.key")" "$work/garbage.pub"
printf '%s\n' "-----BEGIN PUBLIC KEY-----" "not-base64" "-----END PUBLIC KEY-----" > "$work/badpem.pub"
expect_refuse "malformed PEM public key" "$(cat "$work/ed25519.key")" "$work/badpem.pub"
cat "$work/ed25519.pub" "$work/other.pub" > "$work/multi.pub"
expect_refuse "multiple public keys" "$(cat "$work/ed25519.key")" "$work/multi.pub"
cat "$work/ed25519.pub" "$work/ed25519.pub" > "$work/duplicate.pub"
expect_refuse "duplicate public keys" "$(cat "$work/ed25519.key")" "$work/duplicate.pub"
expect_refuse "empty secret" "" "$work/ed25519.pub"
expect_refuse "missing secret" "" "$work/ed25519.pub" unset
