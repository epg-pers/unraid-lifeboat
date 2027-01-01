# Changelog

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Versions are date based.

## [2027.01.01]

### Fixed

- After a folder is removed from existing backups, the dashboard no longer counts what it had once
  added to storage. Removals made with an earlier version keep the old figure, and so do older
  backups of a container whose image was saved.

### Changed

- The storage table says **Full size** and **Sent to storage** instead of Size and New data, and
  explains them above the table.

## [2026.12.31]

### Added

- **The whole flash drive as a ZIP.** Each backup can hold a complete copy of the Unraid USB stick,
  laid out like Unraid's own flash backup, so a replacement stick can be written from it. On for
  new setups; tick **Whole flash drive (ZIP)** in the settings to add it to an existing one.
- **Download flash backup** on the Restore tab saves that ZIP from any backup still kept.
- **Instructions for restoring without Lifeboat.** `HOW-TO-RESTORE.txt` is written beside the
  backups after each run, and is part of the recovery kit. It explains how to open the backups on
  any computer with the free restic program. It holds no password and no key.

## [2026.12.28i]

### Added

- **Remove from existing backups.** A folder of a container that is no longer selected, but is
  still in earlier backups, can be taken out of all of them from the settings. The space is
  freed, the rest of each backup is untouched, and it is safe to interrupt and run again.

## [2026.12.28h]

### Fixed

- Checking for updates from the web page always reported no answer, so the update banner never
  appeared on its own. Details of the web request were being passed on to Unraid's plugin tool,
  which then printed nothing. Commands Lifeboat runs no longer receive them.

### Added

- The list of things to back up shows the size of each folder: a container's folders when its
  list is opened, and extra folders straight away. Sizes are measured in the background at low
  priority and remembered for a day.

## [2026.12.28g]

### Fixed

- After updating, the About section said the last check for updates got no answer when it had.
- A problem saving or measuring the storage figures can no longer mark a good backup as failed,
  and measuring waits two minutes per destination at most. The job shows "Measuring storage".
- The storage chart leaves out destinations that have been removed from the settings, and a
  size the backup engine could not report is skipped instead of drawn as zero.
- An item that failed in the last backup stays in "What takes the space" with its last good size.
- Keyboard focus stays on Check for updates when the update banner appears; the chart's read-out
  no longer hangs over the edge of the card.

## [2026.12.28f]

### Added

- A storage card on the dashboard: a chart of what the backups take up over time, and a list of
  what each item weighs and how much new data it has added. The chart starts from the first
  backup made with this version.
- An About section in the settings with the installed version and a button to check for updates.

### Fixed

- Boxes side by side in the settings (schedule, performance) no longer sit at different heights.

## [2026.12.28e]

### Changed

- First release from the public repository, under the MIT licence. Installing by link and updating
  from inside Lifeboat now work. Nothing in the plugin itself changed.

## [2026.12.28d]

### Added

- Container images. An image that exists only on the server is saved with its container by
  default; any other image can be ticked under the container's folders. Restore loads a saved
  image when the server no longer has it.
- A container made without an Unraid template is created again from its saved settings. Settings
  that cannot be put back are named in the restore's result.
- A container that keeps no data outside itself can be backed up for its image alone.
- A banner in the web UI when a newer version is published, with one button to install it.

## [2026.12.28c]

### Fixed

- After an install or reinstall, Unraid had not loaded the plugin's schedule, so scheduled backups
  did not run until the settings were next saved or the server rebooted. It is now loaded shortly
  after the install finishes.

## [2026.12.28b]

### Fixed

- Removing and reinstalling the plugin lost the backup schedule until the settings were next saved,
  while the dashboard still showed a next backup time. Installing now re-creates it.

## [2026.12.28a]

### Added

- Backup and restore of virtual machine disks. A running machine is copied from a temporary
  snapshot and is never stopped; the snapshot is merged back afterwards, also after a cancelled or
  killed backup or a reboot. Each machine is opt-in.
- Extra folders: any folder inside a share or pool can be added to the backup with a folder picker.
- Restore of a virtual machine that no longer exists: its disks are written back, the machine is
  registered and started.

### Fixed

- A backup no longer stops the container that provides the server's DNS. Stopping it left the
  backup unable to reach its storage while the container stayed down. If stopping any container
  makes the storage unreachable, it is now started again at once and copied while running.
- A restore refuses to write under `/mnt/<disk>` when that disk or pool is not mounted, instead of
  filling memory.

## [2026.12.28]

### Added

- Backup of container data folders, the Unraid flash configuration and virtual machine definitions.
- Restore of single items, chosen settings or everything, including recreating missing containers
  from their saved templates.
- Disaster restore from a blank install using only the storage details and the encryption password.
- Storage providers: Cloudflare R2, Backblaze B2, Amazon S3, S3-compatible services, local folder.
- Scheduling, retention, weekly integrity check, monthly test restore and stale-backup warning.
- Setup wizard, dashboard, restore, settings and recovery kit screens.
- Recovery from cancelled and killed jobs: containers are started again and half-restored data is
  put back.
- Retention by whole backup runs, paused while any item is failing.
