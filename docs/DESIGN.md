# Design

## What gets backed up

| Item | Source | Notes |
|---|---|---|
| Flash config | `/boot/config` | Array layout, shares, network, Docker templates, plugins, licence key |
| Container data | each container's appdata paths | Per container; stop, snapshot, start, one at a time. Database dump where possible |
| Docker layout | custom networks, autostart order, image tags and digests | Stored in the manifest |
| VM definitions | libvirt XML, NVRAM | Small, always included |
| VM disks | `domains` share | Optional, off by default (large) |
| Lifeboat's own config | plugin settings | So a restore brings the schedule and selections back |

## Manifest

Every backup run writes a manifest: one JSON document listing each container (template, image,
network, IP, start order, data paths, snapshot id), each VM, the Unraid version and the Lifeboat
version. Restore reads the manifest first and builds its plan from it.

## Screens

- **Setup wizard:** destination, selection, schedule, password and recovery kit.
- **Dashboard:** last and next backup, stored size, estimated monthly cost, health.
- **Backups:** history by date; browse and restore a container, a folder or everything.
- **Settings:** destinations, per-item options (stop or live, excludes, retention), throttling, alerts.
- **Disaster restore:** shown when Lifeboat starts with no config; connects to a destination and lists what it finds.

## Storage providers

A provider is one JSON file in `providers/`: display name, the fields the UI should ask for, and
how those map onto the engine's repository settings. The UI builds its form from the file. See
`providers/r2.json`.

## Safety

- Client-side encryption; the password never leaves the server.
- Retention rules (daily, weekly, monthly) with safe defaults.
- Weekly integrity check; monthly automatic test restore of one item to a scratch folder.
- Alerts through Unraid notifications when a backup fails or the newest one is too old.
- Upload and disk throttling, so a backup does not starve the array.
- Optional append-only keys, so a compromised server cannot delete old backups.

## Recovery kit

A one-page printable document generated at setup: the provider, bucket, access keys, encryption
password and restore steps. It must be kept off the server. Without the password the backups
cannot be read by anyone.

## Open questions

- Database-aware dumps: which engines to detect automatically.
- How to distribute while the repository is private.
- Minimum Unraid version to support.
