#!/bin/bash
# Builds the Slackware package. Run on an Unraid host (needs makepkg): build.sh <src dir> <out dir>
set -e
SRC="$1"; OUT="$2"
V=$(cat "$SRC/usr/local/emhttp/plugins/lifeboat/VERSION")
mkdir -p "$OUT"
cd "$SRC"
chown -R root:root .
find . -type d -exec chmod 755 {} +; find . -type f -exec chmod 644 {} +
makepkg -l n -c n "$OUT/lifeboat-$V-noarch-1.txz"
