# Lifeboat

Cloud backup and one-button disaster restore for Unraid, run entirely from the web UI.

**Status:** development skeleton. The plugin installs and shows a read-only page listing containers and their data folders. Nothing is backed up yet.

## The promise

The whole server is gone. You build a new one, install Lifeboat, enter your storage keys and your
password, press **Restore everything**, and your containers, their data, your settings and your VMs
come back.

## Principles

- **No terminal, ever.** Every action, log and error lives in the Unraid web UI.
- **Asks little by default.** A four-step wizard: where, what, when, password. Everything else is optional.
- **Restore is the product.** Backups are tested by restoring them, automatically and on a schedule.
- **Storage is pluggable.** A provider is a small definition file, so new ones can be added without touching the backup code.
- **Your keys, your data.** Everything is encrypted on the server before upload.

## How it works

| Part | Choice |
|---|---|
| Engine | [restic](https://restic.net), bundled and driven by the plugin (encrypted, deduplicated, incremental) |
| UI | Unraid plugin pages, modern and responsive, matching Unraid's light and dark themes |
| Worker | Background service, so jobs survive closing the browser |
| Providers at launch | Cloudflare R2, Backblaze B2, any S3-compatible service |
| Providers later | Google Drive, OneDrive, Dropbox, SFTP and others through rclone |

See [docs/DESIGN.md](docs/DESIGN.md) for the full design and [docs/RESTORE.md](docs/RESTORE.md) for the disaster-restore walkthrough.

## Roadmap

1. Engine and provider layer, proven on one container, with a bare status page.
2. Setup wizard and the what-to-back-up list: all containers and the flash config.
3. Restore page and disaster restore, tested by wiping a throwaway Unraid VM and bringing it back.
4. Schedule, alerts, cost estimate and the recovery kit.
5. VMs, more providers through rclone, multiple destinations.
