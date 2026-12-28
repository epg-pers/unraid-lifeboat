#!/bin/bash
# Builds the Lifeboat package and its .plg installer.
# Usage: plugin/build.sh <output-dir>
# Needs only tar, xz and sha256sum, so it runs the same in CI and on any Linux box.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
OUT="${1:?usage: build.sh <output-dir>}"
SRC="$HERE/src"
VERSION="$(tr -d '[:space:]' < "$SRC/usr/local/emhttp/plugins/lifeboat/VERSION")"
PACKAGE="lifeboat-$VERSION-noarch-1.txz"

mkdir -p "$OUT"
OUT="$(cd "$OUT" && pwd)"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

cp -R "$SRC/." "$STAGE/"
# The package unpacks over /, so every folder must be 755 or it would change system folders.
find "$STAGE" -type d -exec chmod 755 {} +
find "$STAGE" -type f -exec chmod 644 {} +
chmod 755 "$STAGE" "$STAGE/usr/local/emhttp/plugins/lifeboat/bin/lifeboat-worker"

tar --owner=0 --group=0 --numeric-owner -C "$STAGE" -cJf "$OUT/$PACKAGE" .
SHA="$(sha256sum "$OUT/$PACKAGE" | cut -d' ' -f1)"
sed -e "s/@VERSION@/$VERSION/g" -e "s/@PACKAGE_SHA256@/$SHA/g" "$HERE/lifeboat.plg.in" > "$OUT/lifeboat.plg"

echo "Built $OUT/$PACKAGE"
echo "Built $OUT/lifeboat.plg"
