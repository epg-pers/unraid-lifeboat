# Design

## Shape

```
Browser (assets/app.js) ──POST──▶ api.php ──▶ Lifeboat\Api ──┬─▶ Config, Inventory, History (files)
                                                             └─▶ spawns bin/lifeboat-worker
cron ──▶ bin/lifeboat-worker ──▶ BackupJob / RestoreJob / Maintenance ──▶ Restic ──▶ storage
```

- **Engine:** [restic](https://restic.net), downloaded by the installer and verified against its
  published checksum. It provides client-side encryption, deduplication, incremental uploads and
  integrity checks. Lifeboat never shows it to the user.
- **Backend:** PHP, because Unraid ships PHP and nothing else suitable. No runtime dependencies.
- **Front end:** plain JavaScript with no build step. All text reaches the page through
  `textContent`, never as HTML.
- **Worker:** one background process at a time, guarded by a file lock. It writes its progress to a
  small JSON file that the UI polls, so a job survives closing the browser.

## Where things live

| What | Where | Why |
|---|---|---|
| Settings, history, schedule | `/boot/config/plugins/lifeboat/` | Survives reboots; is itself backed up |
| Job progress, lock, journal, restore requests | `/var/lib/lifeboat/` (RAM) | Short-lived; a restore request holds secrets and is deleted as soon as the worker has read it, or at once if the worker cannot start |
| Logs | `/var/log/lifeboat/` (RAM) | Last 20 runs |
| Engine cache and scratch space | `/tmp/lifeboat/` (RAM) | Rebuilt on demand |

## What a backup contains

Each item is one restic snapshot per run, tagged `lifeboat` and `item=<id>`:

| Item id | Source |
|---|---|
| `container:<name>` | The folders chosen for that container |
| `flash` | `/boot/config` |
| `vms` | `/etc/libvirt/qemu` (definitions and NVRAM) |
| `manifest` | A JSON document describing the run |

The manifest lists every item with its snapshot id, and for each container its image, network,
whether it was running, and the full text of its Unraid template. Restore reads the manifest first
and plans from it, so a container can be rebuilt on a server that has never seen it.

## Rules the code keeps

- One item failing never stops the others.
- A container stopped for its backup is started again in a `finally` block; if that fails an alert
  is raised. Cancelling stops the backup engine only: Docker commands are never cancelled.
- Every stop and every move is written to a journal first. If the worker is killed, the next run
  (or a check every five minutes) starts the containers and puts the data back.
- A restore moves the current data aside before writing, so a failed restore puts it back.
- A restore only replaces folders the backup actually contains, and never deletes the previous
  copy when the backup left files out.
- Retention works on whole runs: a backup that is still listed always has every one of its items.
- Old backups are only removed after a run in which everything was saved. While an item keeps
  failing, the runs holding its last good copy are kept.
- Restoring settings never overwrites Lifeboat's own configuration unless it is a disaster restore.
- The encryption password cannot be changed once set: existing backups could not be read.
- Secrets are never sent to the browser. The UI sends blanks, and the server keeps the stored value.

## Storage providers

A provider is one JSON file in `providers/`:

```json
{
  "id": "r2",
  "name": "Cloudflare R2",
  "order": 10,
  "engine": "s3",
  "fields": [{"key": "bucket", "label": "Bucket name", "type": "text", "required": true}],
  "endpoint": "https://{account_id}.r2.cloudflarestorage.com",
  "pricing": {"storagePerGbMonthUsd": 0.0185, "freeGb": 10, "checked": "2026-12-28", "source": "..."}
}
```

`engine` is `s3` or `local`. `fields` drive the form. `endpoint` and optional `region` are
templates filled from the fields. `pricing` is optional and only feeds the cost estimate: include it
only with a figure read from the provider's own pricing page, with the date and the page.

## Restore order

1. Docker networks that containers need and that Unraid does not create itself.
2. Unraid settings, by category (templates, shares, user scripts, plugins, users, system).
3. Containers, in Unraid's autostart order.
4. Virtual machine definitions that are not already present.
5. In a disaster restore, Lifeboat's own settings, so the schedule resumes.

## Known limits

- Restic keeps the very first run until the retention policy's history is full.
- The monthly test restore only restores an item smaller than 512 MB, because the scratch space is
  in memory. If every item is larger, a 2% sample of the stored data is read back and verified instead.
- The journal is held in memory. After a power cut during a restore, the half-restored folder is
  not rolled back automatically; the previous data is beside it, in a folder ending
  `.lifeboat-previous-<time>`.
- Two servers must not share one folder or bucket prefix: their runs would be pruned together.
- A folder shared by two containers is backed up under both; deduplication makes the second copy free.
- "Keep running" backups of databases can capture a file mid-write. "Stop while copying" is the default.
