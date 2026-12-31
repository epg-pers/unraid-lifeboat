# Lifeboat

Cloud backup and one-button disaster restore for Unraid, run entirely from the web UI.

The promise: the whole server is gone. You build a new one, install Lifeboat, enter your storage
keys and your password, press **Restore everything selected**, and your containers, their data,
your virtual machines, your chosen folders and your Unraid settings come back.

![The dashboard: protected, where the backups are, storage over time, and the history of runs](docs/images/dashboard.png)

The pictures on this page are the real interface drawn with made-up sample data.

## Status

Lifeboat is new. It is tested by an automated suite and by live backup, destroy and restore runs
on one Unraid 7.2 server, and it is in nightly use there. It has not yet been through a real
bare-metal rebuild, and Backblaze B2, Amazon S3 and other S3 services have not been tried against
real accounts. Until it has more miles on it, keep a second copy of anything you cannot lose, and
do a test restore before you rely on it. What has and has not been tested is listed in
[docs/TESTING.md](docs/TESTING.md) and [docs/DESIGN.md](docs/DESIGN.md#known-limits).

## What it does

**Backs up**

- Each container's data folders, the Unraid flash configuration and virtual machine definitions,
  encrypted on the server before upload.
- Virtual machine disks while the machine keeps running, using a temporary snapshot that is merged
  back afterwards. Each machine is opt-in, because disks are large.
- Any other folder you add, such as documents or the backups another program writes.
- The whole flash drive as a ZIP, the same files as Unraid's own flash backup, to write to a new
  USB stick if the old one fails.
- A container's image when it exists only on the server (built or loaded there), and any other
  image you tick. A container made without an Unraid template has its settings saved too.

**Looks after the server while it does**

- Stops each container while it is copied (or leaves it running, per container) and always starts
  it again. The container the server uses for DNS is never stopped.
- Runs on a schedule (daily at 03:00 unless you change it) and keeps 7 daily, 4 weekly and 6
  monthly backups by default.
- Checks backup integrity every week and test-restores one item every month.
- Raises an Unraid notification when a backup fails, or when there has been no good backup for
  three days.
- Takes a folder you no longer want out of the backups already made, and frees the space.
- Charts how much storage the backups take over time, and lists what each item weighs and how
  much new data it adds.

**Restores**

- One container, one virtual machine, one folder, chosen Unraid settings, or everything, from any
  backup still kept.
- A container or machine that no longer exists is created again. A saved image is loaded if the
  server no longer has it.
- Keeps the data it replaces beside the restored copy unless you say otherwise.
- Hands you the flash drive ZIP from any backup, ready for Unraid's USB tool.
- Produces a printable recovery kit holding everything needed to restore from nothing.
- Does not tie you to Lifeboat: instructions kept beside the backups explain how to open them on
  any computer with the free restic program and your encryption password.

**Stays out of the way**

- Everything is done in the web UI. There is no command line step in normal use.
- A new version is offered in the web UI and installed with one button. Settings show the
  installed version and can check for a newer one on demand.

### Storage

Cloudflare R2, Backblaze B2, Amazon S3, any S3-compatible service, or a local folder or USB drive.
More than one destination can be used at once. A provider is one JSON file, see
[docs/DESIGN.md](docs/DESIGN.md).

## A look around

### Setting up

A four-step wizard: where backups go, what to back up, when, and the encryption password.

![The first wizard step: choosing a storage provider](docs/images/wizard.png)

### Choosing what to back up

Containers, virtual machines and extra folders are one list. Each container shows its folders and
whether its image is saved. Open a container to see how big each folder is before deciding to
include it; a large share is measured in the background and its size appears when ready.

Unticking a folder only stops future backups from including it. Once the change is saved, a folder
that is still in earlier backups gets a **Remove from existing backups** button. It asks first,
because it cannot be undone, then takes that folder out of every backup and frees the space. The
rest of the container's folders, and everything else, stay as they were. A folder that contains,
or lies inside, another folder you still back up cannot be removed on its own.

![Settings: destinations, the list of things to back up, schedule, retention, alerts](docs/images/choose.png)

### While a backup runs

![A backup in progress, with its current step and details](docs/images/running.png)

### Restoring

Pick a backup, tick what to bring back. Each line says what will happen to that item on this
server.

![The restore tab: a backup chosen and its items listed](docs/images/restore.png)

## Install

Lifeboat needs Unraid 7.0 or later.

### From a link

1. In the Unraid web UI open **Plugins**, then **Install Plugin**.
2. Paste this address and press **Install**:

   ```
   https://github.com/epg-pers/unraid-lifeboat/releases/latest/download/lifeboat.plg
   ```

3. Open **Settings**, then **Lifeboat**.

Updates then appear on the Plugins page and as a banner inside Lifeboat.

### Manually

1. On the [releases page](https://github.com/epg-pers/unraid-lifeboat/releases) download the two
   files of the latest release: `lifeboat.plg` and `lifeboat-<version>-noarch-1.txz`.
2. Copy them onto the server's flash drive (over the network through the `flash` share, or with
   `scp`):

   | File | Goes to |
   |---|---|
   | `lifeboat-<version>-noarch-1.txz` | `/boot/config/plugins/lifeboat/` (create the folder) |
   | `lifeboat.plg` | `/boot/config/plugins/` |

3. Open the Unraid web terminal and run:

   ```
   plugin install /boot/config/plugins/lifeboat.plg
   ```

4. Open **Settings**, then **Lifeboat**.

The installer also downloads the backup engine (restic) from its own release page and checks it
against a known checksum, so the server needs internet access.

To update manually, repeat the steps with the newer files, running `plugin remove lifeboat.plg`
first. Settings, history and backups are kept.

### From a checkout

`bash dev/deploy.sh <ssh-host>` builds the package on the server and installs it. It is what the
developers use.

### Removing

**Plugins**, then remove Lifeboat. Its settings stay in `/boot/config/plugins/lifeboat/` so that
reinstalling picks up where it left off; that folder holds your storage keys and encryption
password, so delete it too if you are not coming back. Backups in your storage are never touched.

## What it does not do yet

- Physical disks passed through to a virtual machine are not backed up, only disk image files.
- Files cannot be left out of an extra folder from the web UI.
- Providers that need a browser sign-in (Google Drive, OneDrive, Dropbox) are not supported.
- It is not listed in Community Applications.

The limits of what has been tested are in [docs/DESIGN.md](docs/DESIGN.md#known-limits).

## Built on

Lifeboat is a front end and a set of safety rules around [restic](https://restic.net), which does
the encryption, deduplication and storage. Restic is not included in this repository or in the
plugin package: the installer downloads the official release onto your server. See
[THIRD-PARTY.md](THIRD-PARTY.md).

Lifeboat is not affiliated with or endorsed by Lime Technology, the makers of Unraid, or by any
storage provider named here.

## Licence

[MIT](LICENSE). Use it, change it and pass it on, as long as the copyright notice stays with it.

## Documents

| Document | What it covers |
|---|---|
| [docs/DESIGN.md](docs/DESIGN.md) | How it is built and why |
| [docs/RESTORE.md](docs/RESTORE.md) | Restoring after losing the server |
| [docs/TESTING.md](docs/TESTING.md) | The test layers and how to run them |
| [CONTRIBUTING.md](CONTRIBUTING.md) | Workflow, standards and the review checklist |
| [SECURITY.md](SECURITY.md) | What is protected, what is not, and how secrets are handled |
| [THIRD-PARTY.md](THIRD-PARTY.md) | Other people's software Lifeboat relies on |
| [CHANGELOG.md](CHANGELOG.md) | Release history |
