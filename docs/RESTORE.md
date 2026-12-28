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
data and the container itself, virtual machine definitions, and its own settings.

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

## Afterwards

Restart the array, or reboot, for restored settings to take effect. Virtual disks are not part of
the backup: virtual machines are registered again but need their disks.
