# Security

Lifeboat runs as root on your server and holds the keys to your backups. This is what it does about that.

## What is protected

- **Backups are encrypted on the server** with your password before upload. The storage provider
  cannot read them.
- **The web API is only reachable when logged in to Unraid,** and every request must carry Unraid's
  anti-forgery token. Lifeboat adds no login of its own and opens no port.
- **Secrets are kept from the browser.** Secret keys and the encryption password are blanked in
  every response except the recovery kit, which you ask for explicitly. Non-secret identifiers,
  such as an access key ID or a bucket name, are shown so they can be edited.
- **Input is validated on the server:** item ids, folder paths, destination ids, snapshot ids and
  provider settings are checked before they reach a path or a command line.
- **Values are kept away from the shell.** The backup engine, Docker and libvirt are run directly
  with arguments passed as a list. A shell is used in three places only: to start the background
  worker (for a job, or to measure folders, which takes no values at all) and the updater, built
  from fixed text and a file name Lifeboat generates itself; and to
  join the backup engine to `docker load` when a saved image is restored, where every word is
  quoted and the only outside value is a snapshot id already checked to be hexadecimal.
- **Removing a folder from existing backups deletes data for good.** The web UI asks before
  doing it. The server accepts it only for a container's folder that is not selected for backup,
  and the folder is matched literally, never as a pattern.
- **Commands do not see the web request.** The variables the web server sets to describe a
  request, including `HTTP_PROXY` (which a browser can set with a `Proxy` header), are removed
  from the environment of everything Lifeboat runs.
- **Folder sizes are only measured for folders the server itself offers:** those a container
  uses, those already chosen in the settings, and folders inside a share or pool that the folder
  chooser would accept. Any other path sent by the browser is ignored.
- **The restore instructions kept beside the backups hold no secret.** They are not encrypted, so
  that they can be read when everything else is lost. They name the server and the storage address.
- **Nothing read from a backup is trusted.** Container names, folders and snapshot ids in a
  backup's index are validated before a restore uses them.
- **The backup engine is verified** against its published SHA-256 checksum when installed.

## What is not protected

- **Anyone who can log in to the Unraid web UI controls Lifeboat,** including reading the recovery
  kit. Lifeboat relies entirely on Unraid's login.

- **Settings are stored in plain text on the flash drive** (`/boot/config/plugins/lifeboat/config.json`),
  including storage keys and the encryption password. The flash drive is FAT-formatted and has no
  file permissions. Anyone with root on the server, or the USB stick in their hand, can read them.
  This is the same position as Unraid's own stored secrets.
- **A compromised server can delete its own backups** if the storage keys allow deletion. For
  protection against that, use a provider's object lock or versioning on the bucket.
- **The recovery kit is as sensitive as the backups.** Keep it off the server.
- **A downloaded flash drive ZIP is as sensitive as the recovery kit.** It holds the licence, the
  logins and Lifeboat's own settings, with the storage keys and the encryption password. Inside the
  backups it is encrypted like everything else; once downloaded it is not.

## Reporting a problem

Open a private security advisory on the repository, or contact the owner directly. Please do not
open a public issue for a vulnerability.
