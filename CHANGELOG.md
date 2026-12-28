# Changelog

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Versions are date based.

## [Unreleased]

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
