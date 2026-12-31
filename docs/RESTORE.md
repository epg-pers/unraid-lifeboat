# Restoring after losing the server

You need your recovery kit: the storage details and the encryption password.

1. Write a fresh Unraid USB stick and boot the new server.
2. Transfer the licence to the new stick through Unraid's site. Licences are tied to the stick.
3. Assign the drives and start the array. Enable Docker.
4. Install Lifeboat and open **Settings → Lifeboat**.
5. Choose **Restore from a backup**, pick the provider and enter the details from the kit.
6. Press **Find my backups**. The newest backup is selected; older ones are in the list.
7. Press **Restore everything selected**.

Lifeboat then restores, in order: Docker networks, the chosen Unraid settings, each container's
data and the container itself, extra folders, virtual machine definitions, virtual machine disks,
and its own settings.

Steps 1 to 3 cannot be automated: Lifeboat cannot run before Unraid has an array.

## Which settings to restore

| Group | Default | Notes |
|---|---|---|
| Docker templates | on | Needed to recreate containers |
| Share settings | on | Takes effect after the array restarts |
| User scripts | on | |
| Plugins and their settings | off | Installed at the next reboot |
| Users, passwords and SSH keys | off | Replaces the current logins |
| Network and system settings | off | Only for a replacement server with the same hardware layout |

Disk assignments are never restored. Assign drives by hand.

## Making a new USB stick from the flash drive ZIP

If **Whole flash drive (ZIP)** was ticked, each backup holds the complete USB stick. A stick
written from it brings back the old settings, plugins, boot options and Lifeboat at once.

- **The server still runs:** open the **Restore** tab, pick a backup and press **Download flash
  backup**. Unraid runs from memory, so it can stay up after the stick fails. If Lifeboat then shows
  its welcome page, its settings can no longer be read: choose **Restore from a backup** there and
  enter the details from the recovery kit. The download button is on that page too.
- **The server does not start:** follow `HOW-TO-RESTORE.txt`, below, on another computer.

Write the ZIP to a stick with Unraid's USB tool, choosing the option to use a local ZIP. Unraid
then asks to transfer the licence to the new stick.

Once the server has started from it and the drives are checked, open Lifeboat's **Restore** tab and
choose what else to bring back. Containers, folders and machines on drives that survived are still
there and need no restore.

**If any drive was changed, moved or replaced since that backup, do not start the array until every
drive is in the right slot.** The ZIP remembers the old layout, and a data drive in a parity slot
is erased.

The ZIP holds the licence, the logins, the storage keys and the encryption password. Keep it private.

## Without Lifeboat

The backups are ordinary restic repositories. `HOW-TO-RESTORE.txt`, kept beside them and in the
recovery kit, lists the commands to open them on Windows, Mac or Linux. You need the encryption
password and, for online storage, an access key.

## Afterwards

Restart the array, or reboot, for restored settings to take effect.

A virtual machine whose disks were backed up comes back whole: its disks are written to their
original paths, it is registered, and it is started if it was running when the backup was made.
Its disk or pool must exist first, under the same name as before. A machine that was only backed
up as a definition is registered again but needs its disks.
