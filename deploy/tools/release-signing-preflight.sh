#!/usr/bin/env bash
# Verify release signing material for a production release: agent/internal/cli/release-signing.pub must hold one
# Ed25519 PEM public key and FOREST_RELEASE_SIGNING_KEY must be the matching Ed25519 private key. The secret is never
# printed or written to disk; temporary public outputs are removed on every exit.
set -euo pipefail
umask 077

pub="${1:-agent/internal/cli/release-signing.pub}"
work=""
cleanup() { if [ -n "$work" ]; then rm -rf -- "$work"; fi; }
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

fail() { printf 'error: %s\n' "$*" >&2; exit 1; }

[ -n "${FOREST_RELEASE_SIGNING_KEY:-}" ] \
  || fail "the FOREST_RELEASE_SIGNING_KEY secret is not set: refusing an unsigned release"
[ -f "$pub" ] || fail "$pub is missing: populate it with VersoBit's Forest Ed25519 public key before tagging a production release"

begins="$(grep -c '^-----BEGIN [A-Z0-9 ]*-----$' "$pub" || true)"
ends="$(grep -c '^-----END [A-Z0-9 ]*-----$' "$pub" || true)"
public_begins="$(grep -c '^-----BEGIN PUBLIC KEY-----$' "$pub" || true)"
public_ends="$(grep -c '^-----END PUBLIC KEY-----$' "$pub" || true)"
if [ "$begins" = 0 ] && [ "$ends" = 0 ]; then
  fail "$pub holds no public key: populate it with VersoBit's Forest Ed25519 public key before tagging a production release"
fi
if [ "$begins" != 1 ] || [ "$ends" != 1 ] || [ "$public_begins" != 1 ] || [ "$public_ends" != 1 ]; then
  fail "$pub must hold exactly one PEM public key"
fi

base="${RUNNER_TEMP:-${TMPDIR:-/tmp}}"
[ -d "$base" ] || base="${TMPDIR:-/tmp}"
work="$(mktemp -d "${base%/}/release-signing.XXXXXX")" || fail "could not create a temporary directory"

public_text="$(openssl pkey -pubin -in "$pub" -text -noout 2>/dev/null)" \
  || fail "$pub is not a valid public key"
grep -q '^ED25519 Public-Key:$' <<<"$public_text" \
  || fail "$pub does not hold an Ed25519 public key"

expected="$work/expected.der"
actual="$work/actual.der"
openssl pkey -pubin -in "$pub" -outform DER -out "$expected" >/dev/null 2>&1 \
  || fail "could not read the public key from $pub"
if ! printf '%s\n' "$FOREST_RELEASE_SIGNING_KEY" \
  | openssl pkey -passin pass: -pubout -outform DER -out "$actual" 2>/dev/null; then
  fail "the FOREST_RELEASE_SIGNING_KEY secret is not a valid Ed25519 private key"
fi
cmp -s "$expected" "$actual" \
  || fail "FOREST_RELEASE_SIGNING_KEY does not match $pub: refusing to publish"
