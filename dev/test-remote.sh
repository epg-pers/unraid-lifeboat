#!/bin/bash
# Runs the test suite on a remote Docker host (the dev machine here cannot run PHP).
# Usage: dev/test-remote.sh [ssh-host] [phpunit args...]
set -euo pipefail
HOST="${1:-unraid}"; shift || true
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
tar -C "$ROOT" --exclude=.git --exclude=.env --exclude=vendor --exclude=node_modules -cf - . | ssh -o BatchMode=yes "$HOST" '
  set -e
  rm -rf /tmp/lifeboat-dev && mkdir -p /tmp/lifeboat-dev /tmp/lifeboat-dev-tools && tar -C /tmp/lifeboat-dev -xf -
  [ -f /tmp/lifeboat-dev-tools/phpunit.phar ] || curl -sL -o /tmp/lifeboat-dev-tools/phpunit.phar https://phar.phpunit.de/phpunit-11.phar
'
# shellcheck disable=SC2029
ssh -o BatchMode=yes "$HOST" "docker run --rm --network none -v /tmp/lifeboat-dev:/app -v /tmp/lifeboat-dev-tools:/tools:ro \
  -v /usr/local/sbin/lifeboat-restic:/usr/local/bin/restic:ro -w /app php:8.3-cli-alpine \
  php /tools/phpunit.phar $*" 2>&1 | grep -v hostfile
