# Lifeboat

Cloud backup and one-button disaster restore for Unraid, run entirely from the web UI.

The promise: the whole server is gone. You build a new one, install Lifeboat, enter your storage
keys and your password, press **Restore everything selected**, and your containers, their data,
your Unraid settings and your virtual machine definitions come back.

## What it does

- Backs up each container's data folders, the Unraid flash configuration and virtual machine
  definitions to cloud storage, encrypted on the server before upload.
- Stops each container while it is copied (or leaves it running, per container) and always starts
  it again.
- Restores one container, chosen settings, or everything, from any backup still kept. A container
  that no longer exists is recreated from its saved template.
- Runs on a schedule, removes old backups by a retention policy, checks backup integrity weekly and
  test-restores one item monthly.
- Raises an Unraid notification when a backup fails or backups stop happening.
- Produces a printable recovery kit holding everything needed to restore from nothing.

Storage providers: Cloudflare R2, Backblaze B2, Amazon S3, any S3-compatible service, or a local
folder or USB drive. A provider is one JSON file, see [docs/DESIGN.md](docs/DESIGN.md).

## What it does not do yet

- Virtual disks are not backed up, only virtual machine definitions.
- Providers that need a browser sign-in (Google Drive, OneDrive, Dropbox) are not supported.
- Folder sizes are not shown when choosing what to back up.

## Install

The repository is private, so Unraid cannot download the plugin by URL. Build and install it over
SSH with `dev/deploy.sh <ssh-host>`, then open **Settings → Lifeboat**.

## Documents

| Document | What it covers |
|---|---|
| [docs/DESIGN.md](docs/DESIGN.md) | How it is built and why |
| [docs/RESTORE.md](docs/RESTORE.md) | Restoring after losing the server |
| [docs/TESTING.md](docs/TESTING.md) | The test layers and how to run them |
| [CONTRIBUTING.md](CONTRIBUTING.md) | Workflow, standards and the review checklist |
| [SECURITY.md](SECURITY.md) | What is protected, what is not, and how secrets are handled |
| [CHANGELOG.md](CHANGELOG.md) | Release history |
