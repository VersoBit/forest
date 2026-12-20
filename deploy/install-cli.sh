#!/bin/sh
# install-cli.sh — install the `forest` CLI on macOS or Linux (amd64/arm64).
#
#   curl -fsSL https://raw.githubusercontent.com/VersoBit/forest/main/deploy/install-cli.sh | sh
# For signature verification, use the key-pinned installer attached to a release:
#   curl -fsSL https://github.com/VersoBit/forest/releases/latest/download/install-cli.sh | sh
#
# Then log in (the token comes from <panel>/settings/api-tokens):
#   forest login --url https://forest.example.com
#
# Environment:
#   FOREST_VERSION      tag to install (default: the release this script came from, else the latest)
#   FOREST_INSTALL_DIR  where to put the binary (default /usr/local/bin if writable, else ~/.local/bin)
#   FOREST_URL          if set, run `forest login --url $FOREST_URL` after installing (asks for the token)
#   FOREST_REPO         GitHub owner/repo to download from
#   FOREST_SKIP_SIGNATURE=1  skip the SHA256SUMS.sig check (no OpenSSL 3 here); SHA256SUMS is still checked
# This is the client CLI. forest-ctl (the server admin tool) is installed on the control-plane host by install.sh.
set -eu

DEFAULT_REPO="VersoBit/forest"
# The Ed25519 release signing key (base64 SPKI, from agent/internal/cli/release-signing.pub), pinned in by
# deploy/tools/release-assets.sh. Empty in this source/main copy (unpinned): SHA256SUMS is then checked unsigned.
# The per-release asset copy pins the key and verifies SHA256SUMS.sig.
RELEASE_PUBKEY=""
VERSION="${FOREST_VERSION:-}"
REPO="${FOREST_REPO:-$DEFAULT_REPO}"

if [ -t 1 ]; then B=$(printf '\033[1m'); R=$(printf '\033[31m'); G=$(printf '\033[32m'); N=$(printf '\033[0m'); else B=; R=; G=; N=; fi
info() { printf '%s==>%s %s\n' "$B" "$N" "$*"; }
ok()   { printf '  %s✓%s %s\n' "$G" "$N" "$*"; }
die()  { printf '%serror:%s %s\n' "$R" "$N" "$*" >&2; exit 1; }

command -v curl >/dev/null 2>&1 || die "curl is required"

case "$(uname -s)" in
  Darwin) os=darwin ;;
  Linux) os=linux ;;
  *) die "unsupported OS $(uname -s) (macOS and Linux only)" ;;
esac
case "$(uname -m)" in
  x86_64 | amd64) arch=amd64 ;;
  arm64 | aarch64) arch=arm64 ;;
  *) die "unsupported CPU $(uname -m) (amd64 and arm64 only)" ;;
esac
asset="forest-$os-$arch"

if [ -n "$VERSION" ]; then
  base="https://github.com/$REPO/releases/download/$VERSION"
else
  base="https://github.com/$REPO/releases/latest/download"
fi

if [ -z "${FOREST_INSTALL_DIR:-}" ]; then
  if [ -w /usr/local/bin ]; then FOREST_INSTALL_DIR=/usr/local/bin; else FOREST_INSTALL_DIR="$HOME/.local/bin"; fi
fi

tmp="$(mktemp -d "${TMPDIR:-/tmp}/forest-cli.XXXXXX")"
trap 'rm -rf "$tmp"' EXIT INT TERM

info "Downloading $asset (${VERSION:-latest}) from $REPO"
curl -fsSL --retry 3 -o "$tmp/$asset" "$base/$asset" || die "download failed: $base/$asset"
curl -fsSL --retry 3 -o "$tmp/SHA256SUMS" "$base/SHA256SUMS" || die "download failed: $base/SHA256SUMS"

# SHA256SUMS must carry a valid signature once a key is pinned. Ed25519 needs OpenSSL 3 (macOS ships LibreSSL,
# which cannot: `brew install openssl` provides one). FOREST_SKIP_SIGNATURE=1 falls back to SHA256SUMS alone.
if [ -n "$RELEASE_PUBKEY" ] && [ "${FOREST_SKIP_SIGNATURE:-0}" != 1 ]; then
  ossl=
  for o in openssl /opt/homebrew/opt/openssl@3/bin/openssl /usr/local/opt/openssl@3/bin/openssl; do
    if command -v "$o" >/dev/null 2>&1 && "$o" pkeyutl -help 2>&1 | grep -q rawin; then ossl="$o"; break; fi
  done
  [ -n "$ossl" ] || die "checking the release signature needs OpenSSL 3 (macOS: brew install openssl; Linux: apt-get install openssl), or set FOREST_SKIP_SIGNATURE=1 to rely on SHA256SUMS alone"
  curl -fsSL --retry 3 -o "$tmp/SHA256SUMS.sig" "$base/SHA256SUMS.sig" || die "download failed: $base/SHA256SUMS.sig (refusing an unsigned release)"
  printf '%s\n' "-----BEGIN PUBLIC KEY-----" "$RELEASE_PUBKEY" "-----END PUBLIC KEY-----" > "$tmp/release-signing.pub"
  "$ossl" pkeyutl -verify -rawin -pubin -inkey "$tmp/release-signing.pub" -in "$tmp/SHA256SUMS" -sigfile "$tmp/SHA256SUMS.sig" >/dev/null 2>&1 \
    || die "SHA256SUMS does not match its signature (SHA256SUMS.sig): refusing this release"
  ok "release signature verified"
fi

want="$(awk -v f="$asset" '$2 == f || $2 == "*"f { print $1 }' "$tmp/SHA256SUMS")"
[ -n "$want" ] || die "$asset is not listed in SHA256SUMS"
if command -v sha256sum >/dev/null 2>&1; then
  got="$(sha256sum "$tmp/$asset" | awk '{ print $1 }')"
else
  got="$(shasum -a 256 "$tmp/$asset" | awk '{ print $1 }')"
fi
[ "$got" = "$want" ] || die "checksum mismatch for $asset (expected $want, got $got)"
ok "checksum verified"

mkdir -p "$FOREST_INSTALL_DIR"
chmod 755 "$tmp/$asset"
mv "$tmp/$asset" "$FOREST_INSTALL_DIR/forest" || die "cannot write $FOREST_INSTALL_DIR (set FOREST_INSTALL_DIR, or re-run with sudo)"
# curl sets no quarantine flag, but clear it in case the file was fetched another way.
if [ "$os" = darwin ]; then
  xattr -d com.apple.quarantine "$FOREST_INSTALL_DIR/forest" 2>/dev/null || true
fi
ok "installed $("$FOREST_INSTALL_DIR/forest" version) to $FOREST_INSTALL_DIR/forest"

# shellcheck disable=SC2016  # $PATH is meant literally in the printed line
case ":$PATH:" in
  *":$FOREST_INSTALL_DIR:"*) ;;
  *) printf '\n  %s is not on your PATH. Add this to your shell profile:\n    export PATH="%s:$PATH"\n' "$FOREST_INSTALL_DIR" "$FOREST_INSTALL_DIR" ;;
esac

if [ -n "${FOREST_URL:-}" ]; then
  if [ -r /dev/tty ]; then
    info "Logging in to $FOREST_URL (approve it in the browser)"
    "$FOREST_INSTALL_DIR/forest" login --url "$FOREST_URL" </dev/tty || die "login failed — retry: forest login --url $FOREST_URL"
  else
    printf '\n  No terminal for the token prompt. Log in with: forest login --url %s\n' "$FOREST_URL"
  fi
else
  printf '\n  Next: forest login --url https://<your-panel>   (signs in through the browser)\n'
fi
