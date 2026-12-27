# Disaster restore

Starting point: the server and its USB stick are gone.

1. Write a fresh Unraid USB stick and boot the new server.
2. Transfer the licence to the new stick through Unraid's site (licences are tied to the stick).
3. Assign the drives and start the array.
4. Install Lifeboat.
5. Enter the storage keys and the encryption password from the recovery kit.
6. Press **Restore everything**.

Lifeboat then, in order:

1. Reads the newest manifest and shows the plan.
2. Restores the flash config (shares, network, Docker templates, plugins).
3. Recreates Docker networks.
4. Restores each container's data, pulls its image and recreates it from its template, in start order.
5. Restores VM definitions, and VM disks if they were included.
6. Restores its own settings, so scheduled backups resume.

Steps 1 to 3 cannot be automated: Lifeboat cannot run before Unraid has an array.
