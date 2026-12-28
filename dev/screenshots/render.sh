#!/bin/bash
# Draws docs/images/*.png from the sample pages, using a headless browser in Docker on a remote host.
#
#   bash dev/screenshots/render.sh <ssh-host> <address of that host>
#
# The host needs Docker. The browser container and its image are removed again afterwards.
set -euo pipefail
host="${1:?Usage: render.sh <ssh-host> <host address>}"
address="${2:?Usage: render.sh <ssh-host> <host address>}"
here="$(cd "$(dirname "$0")/../.." && pwd)"
work="$(mktemp -d)"
image="chromedp/headless-shell:latest"
remote="/tmp/lifeboat-screenshots"
name="lifeboat-screenshots"
port=9333
cleanup() {
  rm -rf "$work"
  ssh "$host" "docker rm -f $name >/dev/null 2>&1; rm -rf $remote; docker rmi $image >/dev/null 2>&1" || true
}
trap cleanup EXIT

node "$here/dev/screenshots/build.js" "$work"
ssh "$host" "docker rm -f $name >/dev/null 2>&1; rm -rf $remote && mkdir -p $remote"
tar -C "$work" -c . | ssh "$host" "tar -C $remote -x && chmod 755 $remote && chmod 644 $remote/*"
ssh "$host" "docker run -d --name $name -p $port:9222 -v $remote:/w:ro $image >/dev/null"
for _ in $(seq 1 30); do curl -fsS "http://$address:$port/json/version" >/dev/null 2>&1 && break; sleep 1; done
mkdir -p "$here/docs/images"
node "$here/dev/screenshots/capture.js" "http://$address:$port" /w "$here/docs/images" $(cd "$work" && ls *.html | sed 's/\.html$//')
