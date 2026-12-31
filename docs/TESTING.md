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

### Virtual machines

```
php dev/e2e_vm.php
```

Run it on the Unraid server itself, from a copy of the repository. It creates a 64 MB machine named
`lifeboat-e2e-vm`, backs it up while it runs, destroys it, restores it and compares the disk bit
for bit, then proves that a snapshot left by a killed backup or a reboot is merged. It uses its own
settings and storage under `/tmp`, so the installed Lifeboat and its backups are not touched.

### The whole flash drive

```
LIFEBOAT_DEST='{"id":"e2e","name":"E2E","provider":"r2","settings":{...}}' php dev/e2e_flash.php
```

Run it on the Unraid server itself. It backs up the real flash drive twice as a ZIP, checks that the
second time stores almost nothing, downloads it through `download.php`, and compares it with the
stick. The stick is only read. It writes about 1 GB to the storage given and removes it again, so
give it a folder of its own; the empty repository and the instructions file stay behind there.

## What is not tested automatically

- Freezing a guest's filesystems through the guest agent: the test machine has none.

- Writing a USB stick from the flash drive ZIP and starting a server with it.
- The restore instructions on Windows. Their commands are run on Linux by the tests.
- Restoring onto a blank server. The integration tests simulate it; no test wipes a real server.
- Applying restored network, user and system settings, which need a reboot.
- Each cloud provider. Only the S3 mapping is unit tested; R2 was exercised by hand.
