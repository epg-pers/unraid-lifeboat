# Testing

| Layer | What it proves | Command |
|---|---|---|
| PHP unit tests | Settings validation, provider mapping, schedule, manifest, inventory | `composer test` |
| PHP integration tests | Real backups and restores through restic, with fake Docker and VMs | `composer test` (needs `restic` on the path) |
| UI unit tests | Formatting, health, selection logic | `npm test` |
| UI simulation tests | The real UI code driven in jsdom against a fake API | `npm test` |
| Static checks | PHPStan level 6, PSR-12, ESLint, ShellCheck | `composer stan`, `composer cs`, `npm run lint` |
| End-to-end | A real container on a real Unraid server: back up, destroy, restore, compare | `dev/e2e_unraid.py` |

All but the last run in CI on every pull request.

## Running the PHP tests without PHP

`dev/test-remote.sh <ssh-host>` copies the tree to a Docker host and runs PHPUnit there in a
`php:8.3-cli-alpine` container.

## End-to-end test

```
UNRAID_URL=http://tower UNRAID_USER=root UNRAID_PASS=... python3 dev/e2e_unraid.py
```

It creates a container named `lifeboat-e2e`, drives Lifeboat through its web API, and removes
everything it made. Lifeboat's own settings are saved first and put back afterwards. By default it
backs up to a folder under `/tmp` on the server; set `LIFEBOAT_DEST` to a destination entry (JSON)
to test a cloud provider.

## What is not tested automatically

- Restoring onto a blank server. The integration tests simulate it; no test wipes a real server.
- Applying restored network, user and system settings, which need a reboot.
- Each cloud provider. Only the S3 mapping is unit tested; R2 was exercised by hand.
