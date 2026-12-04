#!/bin/bash
# Build the Slackware-style package that the .plg installs.
# Usage: build/mkpkg.sh <version> [output-dir]
set -euo pipefail

PLUGIN="unraid-cloud-backup-plugin"
VERSION="${1:-}"
if [[ -z "$VERSION" ]]; then
  echo "usage: $0 <version> [output-dir]" >&2
  exit 2
fi

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="${2:-$ROOT/dist}"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

mkdir -p "$OUT"
cp -R "$ROOT/src/." "$STAGE/"

# Normalise modes so the package does not depend on the build machine's checkout.
find "$STAGE" -type d -exec chmod 755 {} +
find "$STAGE" -type f -exec chmod 644 {} +
PLUGDIR="$STAGE/usr/local/emhttp/plugins/$PLUGIN"
find "$PLUGDIR/scripts" "$PLUGDIR/event" -type f ! -name '.gitkeep' -exec chmod 755 {} +
find "$STAGE" -name '.gitkeep' -delete

PKG="$OUT/$PLUGIN-$VERSION-noarch-1.txz"
tar --force-local --owner=0 --group=0 --numeric-owner -C "$STAGE" -cJf "$PKG" .
sha256sum < "$PKG" | cut -d' ' -f1 > "$PKG.sha256"
echo "$PKG"
