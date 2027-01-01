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
| `flash-zip` | Everything on the flash drive, as one ZIP |
| `vms` | `/etc/libvirt/qemu` (definitions and NVRAM) |
| `vm:<name>` | That machine's disk image files and its UEFI settings file |
| `folder:<id>` | One folder chosen by the user, inside a share or pool |
| `manifest` | A JSON document describing the run |

The manifest lists every item with its snapshot id, and for each container its image, network,
whether it was running, and the full text of its Unraid template. For each virtual machine it holds
the libvirt definition, the disk paths, and whether it was running and set to autostart. Restore
reads the manifest first and plans from it, so a container or machine can be rebuilt on a server
that has never seen it.

## Virtual machine disks

A running machine is never stopped. For each disk image Lifeboat asks libvirt for an external,
disk-only snapshot: the machine's writes go to a new overlay file next to the image
(`<image>.lifeboat-snapshot`), so the image itself stops changing. The image is backed up, then the
overlay is merged back into it (`blockcommit`, active, with pivot) and deleted.

- If the guest agent answers, filesystems are frozen for the instant of the snapshot. Without it
  the copy is crash-consistent: what the disk would hold after a power cut.
- The snapshot is taken without libvirt metadata, so it never appears in Unraid's snapshot list,
  and the merge names its base explicitly, so snapshots the user made are never flattened.
- An image that already depends on other images (a user snapshot) is backed up with all of them.
  The image format is taken from the machine's definition and never guessed from the file, so a
  guest cannot name a file on the server as part of its own disk.
- An overlay is only ever deleted after checking that no machine's disk depends on it. If the user
  takes a snapshot of their own while the backup runs, the overlay has become part of the disk and
  is left alone.
- A merge that was cut off is finished, or dropped and started again, before a new one is tried.
- If the machine list or a machine's state cannot be read, the item fails. It is never read as
  "not here" or "not running".
- A machine that is shut off is copied as it is. If it is started during the copy, the run reports
  that the copy may be unusable.
- The overlay is written to the journal before the snapshot. If the worker dies, the recovery pass
  merges it. If the server reboots, the machine boots from the overlay, which is why it sits on
  permanent storage, and the next backup merges it before taking a new one.
- If the machine is shut down while on the overlay, nothing can be merged until it runs again.
  The run says so and names the file, which must not be deleted.
- A restore is refused when the machine's disks no longer match the backup (a snapshot taken
  since, or different disk files), or when another running machine uses the same files: a
  restored disk under a newer snapshot would destroy the machine.
- Restoring shuts the machine down (forced after two minutes), moves the current disks aside,
  writes the backed-up ones as sparse files, registers the machine if it is missing, and starts it
  if it was running.
- Nothing is restored to a path under `/mnt/<disk>` when that disk or pool is not mounted: the
  write would land in memory.

## The whole flash drive

The `flash` item holds the settings, so parts of them can be restored to a running server. The
`flash-zip` item holds the whole stick as one ZIP, so a new stick can be written from it.

Unraid makes such a ZIP itself (Main, Flash, Flash Backup). Its script is not run: it builds the ZIP
in memory, folder by folder, copying what it has so far each time. On the live server that took
about 1.9 GB to make a 1 GB file, too much to do every night beside running machines. Instead the same
program (`zip`) is given the same files, and its output is streamed straight into the backup as
`unraid-flash.zip`. Nothing is written to disk or held in memory.

- Like Unraid, it leaves out hidden files at the top of the stick, and `prev` and `previous` (the
  version of Unraid before this one).
- The same files give the same bytes, so an unchanged part of the ZIP is not uploaded again.
- If a file disappears while it is being read, `zip` reports it and the attempt is thrown away and
  made once more. Half a ZIP is never stored. If it fails again the item fails, and the message
  names the file.
- It is only downloaded, never restored onto the running server. The download is sent as it
  arrives from storage, by `download.php`, which has the same login and token checks as `api.php`.

## Instructions beside the backups

After each run whose index was saved, `HOW-TO-RESTORE.txt` is written next to the repository's own
files: how to open the backups with plain restic. The backup engine ignores files it does not know.
It is plain text on purpose, and names the server and the storage address but no password or key.
For online storage it is sent with `curl`, which signs the request itself; the key is passed through
standard input. If the settings name no region and the upload is refused, the storage is asked which
region the bucket is in. A failure is logged and changes nothing else.

## Containers the backup depends on

A container whose address is in the server's `/etc/resolv.conf` is the server's DNS. Stopping it
would leave the backup unable to find its storage, and the house without name lookups, so it is
always copied while running. As a second line of defence, after any container is stopped Lifeboat
checks that every internet destination's host name still resolves; if not, the container is
started again at once and copied while running.

Restoring that container from an internet destination is refused while it is the server's DNS:
its data cannot be replaced while it runs, and cannot be downloaded while it is stopped. Point
Unraid at another DNS server for the restore.

## Container images

A restore normally downloads each image again from its registry. An image with no registry digest
was built or loaded on the server and can be downloaded from nowhere, so it is saved by default.
When Docker cannot describe an image, it is treated as local.
Any other image is saved only when ticked. The choice per container is `image`: `auto` (save when
local), `always` or `never`.

The image saved is the one the container runs, by its id, which need not be what its name points
at today. It is streamed from `docker save` straight into the backup as one file, `image.tar`, in its
own snapshot tagged `item=image:<name>` and listed in the manifest as the item's `imageSnapshot`.
Nothing is written to disk or held in memory. It is saved after the container is running again.
An unchanged image is read in full every run but stores almost nothing new. A failure to save an
image is a warning; the container's data is still backed up, and old backups are not removed from
that destination on that run, because one of them may hold the only copy of the image.

A container with no folders at all can still be backed up for its image alone: the image snapshot
is then the item's snapshot, and restore writes nothing to disk for it.

On restore, when the container no longer exists and its image is not on the server, the saved
image is streamed into `docker load` and given its name back before the container is created. The
pipe runs with `pipefail`, so a download that breaks off fails, and in its own process group, so
cancelling stops both programs.

A container without an Unraid template cannot be recreated by Unraid. For those only, the manifest
also holds the settings read from `docker inspect`, less whatever the image already sets:
variables, folders and mounts, ports, network (another container's network by that container's
name), an address fixed by hand, host name, restart rule, devices, added and dropped capabilities,
read-only root, security options, sysctls, DNS servers, memory limit, shared memory size, CPU
pinning, labels, user, working folder, terminal settings, entry point and command. Restore runs
`docker create` from them and fails the item if that fails.

What cannot be put back is recorded and named in the restore's result: networks beyond the first,
graphics cards given with `--gpus`, ulimits, user namespaces, volumes shared from another
container. Not kept and not reported: health checks, log settings, a fixed MAC address, the
contents of named volumes. A container that shares another's network is only created if that
other container already exists when its turn comes.

## Storage figures

Nothing on the dashboard asks the storage provider for anything when the page is opened, apart
from the destination's total size, which is cached for an hour.

- **Storage over time.** After each backup that saved something, while the backup engine's index
  is already on the server, Lifeboat asks it for the destination's total and appends one point to
  `usage.json` on the flash drive: a time and a number per destination. One point a day is kept,
  400 at most, so the file stays at a few kilobytes. A failure to measure or to save is logged
  and ignored, and measuring one destination may take two minutes at most. The chart counts only
  destinations still in the settings.
- **What takes the space.** Worked out in the browser from the run history that is already kept:
  an item's full size is what the backup engine read at the newest good backup, without the
  container's image, and what it sent to storage is the sum over the backups listed. Because
  unchanged data is stored once and compressed, the sizes add up to more than the storage used;
  the page says so. When a folder is removed from existing backups, what each of them sent for
  that item is cut to what the remaining data can have added, because the folder's own part was
  never recorded. A backup that is no longer in storage is taken to be no larger than the largest
  one without the folder. Backups made before the image's part was
  recorded keep their figure if the container's image was saved with them.

There is no per-item share of the stored total, because deduplicated data does not belong to one
item.

## Removing a folder from existing backups

Unticking a folder stops future backups from including it; the copies in earlier backups stay
until those backups age out, which can be months. The settings offer to remove such a folder
from every backup made so far. It is a job like a backup or a restore: it holds the job lock,
shows progress, can be cancelled, and is recorded in the history.

For each backup whose index lists the folder for that item:

1. The backup engine writes a copy of the item's snapshot without the folder (`restic rewrite`).
   Nothing is uploaded: the copy points at data already stored.
2. A new index is saved that points at the copy and no longer lists the folder. It carries the
   date of the one it replaces, and is read back and compared before anything is deleted.
3. The old index is forgotten.

When every backup in a destination is done, the item's snapshots that no index of their backup
points at any more are forgotten, and the data nothing uses is deleted (`prune`). This server's
own history stops listing the folder only once the removal has finished everywhere.

The order makes an interruption harmless: at every point each index points at a snapshot that
exists. Stopped before step 3, the backup is restorable through its old index, and running the
removal again clears that index away. Stopped after it, the old snapshot is merely left over,
and running the removal again forgets it and frees the space.

Some backups are deliberately left as they are, and the result says so:

- the folder is the only one saved for the item in that backup;
- another saved folder of the item contains it or lies inside it. Taking out the outer folder
  would take the inner one's files with it; taking out the inner one would leave a backup whose
  restore replaces the outer folder and so deletes the live inner one.

The request is refused while the folder is still ticked, since the next backup would add it
back, and when it overlaps a folder that is still ticked.

Only folders of containers can be removed this way. Whole items leave the backups through the
normal retention.

## Folder sizes

The list of things to back up shows how big each folder is, so a large one can be left out.
Measuring means reading every entry in the folder, which can take minutes on a full share, so
the page never waits for it:

- The page asks about a container's folders when its list is opened, and about extra folders
  when the list is drawn. The server answers at once with what it remembers.
- Anything not measured in the last day is marked as waiting and a background worker is started.
  It measures one folder at a time with `du`, at the lowest processor and disk priority, for five
  minutes at most per folder; a folder that takes longer is reported as too large to measure
  quickly.
- The page asks again every few seconds until nothing is waiting.

Answers are kept in the state folder in memory (`/var/lib/lifeboat`), not on the flash drive.
Only folders the server itself offers are measured, or ones the folder chooser would accept
(a folder just added is not in the settings yet). While a folder is measured again, its last
figure stays on show. The size is of the files as they are, before
exclusions, compression and deduplication.

## Updates

The web UI asks Unraid's plugin manager (`plugin check lifeboat.plg`) whether a newer version is
published, at most every six hours and never while the page waits. When there is one, a banner
offers it; the button runs `plugin update lifeboat.plg` detached, and the page reloads when the
server answers with the new version. The settings page shows the installed version and has a button that checks at once, and says
when the last check got no answer. It is refused while a backup or restore holds the job lock; the plugin's installer checks the lock
again. A job that starts in the seconds between that check and the files being replaced is not
guarded against.

## Rules the code keeps

- One item failing never stops the others.
- A container stopped for its backup is started again in a `finally` block; if that fails an alert
  is raised. Cancelling stops the backup engine only: Docker commands are never cancelled.
- A virtual machine's snapshot is merged back in a `finally` block; if that fails an alert is
  raised and the recovery pass keeps trying.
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
4. Extra folders.
5. Virtual machine definitions that are not already present, then virtual machine disks.
6. In a disaster restore, Lifeboat's own settings, so the schedule resumes.

## Known limits

- No USB stick has yet been written from the flash drive ZIP and started.
- Restic keeps the very first run until the retention policy's history is full.
- The monthly test restore only restores an item smaller than 512 MB, because the scratch space is
  in memory. If every item is larger, a 2% sample of the stored data is read back and verified instead.
- The journal is held in memory. After a power cut during a restore, the half-restored folder is
  not rolled back automatically; the previous data is beside it, in a folder ending
  `.lifeboat-previous-<time>`.
- An image restored from a backup has no registry digest afterwards, so Lifeboat then treats it as
  local and saves it on every run, even if it was public to begin with.
- Every saved image is read in full on every run, which takes time for large images.
- Two servers must not share one folder or bucket prefix: their runs would be pruned together.
- The freeze-through-the-guest-agent path has only been exercised by automated tests with a
  pretend libvirt. The live test machine has no agent.
- A machine shut down while on its backup snapshot keeps using the overlay file until it next runs.
- A virtual TPM's state is not part of a machine's backup unless it lives in the libvirt folder
  that the definitions item covers. Where Unraid keeps it has not been checked.
- Restoring an extra folder that is a whole share renames the share aside first, so Unraid briefly
  shows a second share ending `.lifeboat-previous-<time>`.
- Machines whose names hold characters outside letters, digits, spaces and `_ . + ( ) -` are not
  offered for disk backup.
- Restoring a virtual machine needs free space for the restored disks while the previous ones are
  moved aside.
- A folder shared by two containers is backed up under both; deduplication makes the second copy free.
- "Keep running" backups of databases can capture a file mid-write. "Stop while copying" is the default.
