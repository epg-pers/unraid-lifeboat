#!/bin/bash
# Builds Lifeboat and installs it on an Unraid server over SSH, the same way a user install runs.
# Usage: dev/deploy.sh [ssh-host]
set -euo pipefail
HOST="${1:-unraid}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
tar -C "$ROOT" -cf - plugin | ssh -o BatchMode=yes "$HOST" '
  set -e
  rm -rf /tmp/lifeboat-build && mkdir -p /tmp/lifeboat-build /boot/config/plugins/lifeboat
  tar -C /tmp/lifeboat-build -xf -
  bash /tmp/lifeboat-build/plugin/build.sh /tmp/lifeboat-build/dist >/dev/null
  [ -f /boot/config/plugins/lifeboat.plg ] && plugin remove lifeboat.plg >/dev/null 2>&1 || true
  cp /tmp/lifeboat-build/dist/*.txz /boot/config/plugins/lifeboat/
  cp /tmp/lifeboat-build/dist/lifeboat.plg /boot/config/plugins/lifeboat.plg
  plugin install /boot/config/plugins/lifeboat.plg 2>&1 | tail -6
  rm -rf /tmp/lifeboat-build
'
