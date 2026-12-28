# Security

Lifeboat runs as root on your server and holds the keys to your backups. This is what it does about that.

## What is protected

- **Backups are encrypted on the server** with your password before upload. The storage provider
  cannot read them.
- **The web API is only reachable when logged in to Unraid,** and every request must carry Unraid's
  anti-forgery token. Lifeboat adds no login of its own and opens no port.
- **Secrets never go to the browser.** Storage keys and the password are blanked in every response
  except the recovery kit, which you ask for explicitly.
- **Input is validated on the server:** item ids, folder paths, destination ids, snapshot ids and
  provider settings are checked before they reach a path or a command line.
- **Commands run without a shell,** with arguments passed as a list, so values cannot be
  interpreted as commands.
- **The backup engine is verified** against its published SHA-256 checksum when installed.

## What is not protected

- **Settings are stored in plain text on the flash drive** (`/boot/config/plugins/lifeboat/config.json`),
  including storage keys and the encryption password. The flash drive is FAT-formatted and has no
  file permissions. Anyone with root on the server, or the USB stick in their hand, can read them.
  This is the same position as Unraid's own stored secrets.
- **A compromised server can delete its own backups** if the storage keys allow deletion. For
  protection against that, use a provider's object lock or versioning on the bucket.
- **The recovery kit is as sensitive as the backups.** Keep it off the server.

## Reporting a problem

Open a private security advisory on the repository, or contact the owner directly. Please do not
open a public issue for a vulnerability.
