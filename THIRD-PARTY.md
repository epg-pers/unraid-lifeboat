# Other people's software

## What runs on your server

| Software | Used for | Licence | How it gets there |
|---|---|---|---|
| [restic](https://github.com/restic/restic) 0.20.0 | Encrypting, deduplicating, storing and restoring every backup | BSD 2-Clause, © 2014 Alexander Neumann | The plugin's installer downloads the official release from restic's GitHub releases and checks its SHA-256 before using it |

Restic is not copied into this repository or into the plugin package. Lifeboat runs the unmodified
program and talks to it through its command line. Restic's licence asks that its copyright notice
and licence text accompany any redistribution of it; because nothing here redistributes it, this
page and the link above are a courtesy and not a requirement. If a future version ever ships
restic inside the package, its `LICENSE` file must ship with it.

Lifeboat also calls programs that are part of Unraid itself and are not supplied by Lifeboat:
Docker, libvirt (`virsh`), QEMU (`qemu-img`), PHP, `zip`, `curl` and Unraid's plugin manager.

The web UI uses no libraries, fonts or files from anyone else. The life-ring icon is the one
Unraid already ships.

## What is only used to develop and test

None of these are in the plugin package.

| Software | Licence |
|---|---|
| PHPUnit | BSD 3-Clause |
| PHPStan | MIT |
| PHP-CS-Fixer | MIT |
| ESLint, @eslint/js, globals | MIT |
| jsdom | MIT |

## What depending on restic means

- **Your backups are in restic's format.** They can be read with restic alone, without Lifeboat:
  the repository address, the storage keys and the password are all that is needed. The recovery
  kit prints them. This is deliberate.
- **The version is pinned.** Lifeboat installs exactly one restic version, by checksum, and moves
  to a newer one only in a Lifeboat release that has been tested against it.
- **Restic's bugs are Lifeboat's bugs.** Its release notes should be read before the pinned
  version is raised, and security fixes in restic call for a Lifeboat release.

## Names

Unraid is a trademark of Lime Technology, Inc. Cloudflare, Backblaze and Amazon are trademarks of
their owners. They are named to say what Lifeboat works with; none of them is affiliated with or
endorses it.
