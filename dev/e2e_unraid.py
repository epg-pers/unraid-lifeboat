#!/usr/bin/env python3
"""End-to-end test against a real Unraid server.

Creates a throwaway container, backs it up through Lifeboat's own web API,
destroys the container and its data, restores it, and checks the result.
Leaves the server as it found it (Lifeboat's settings are put back).

Environment:
  UNRAID_HOST        ssh host alias (default: unraid)
  UNRAID_URL         web UI address, e.g. http://192.168.1.107
  UNRAID_USER/PASS   web UI login
  LIFEBOAT_DEST      JSON for the destination to test with
                     (default: a local folder under /tmp on the server)
"""
import hashlib
import http.cookiejar
import json
import os
import subprocess
import sys
import time
import urllib.parse
import urllib.request

HOST = os.environ.get("UNRAID_HOST", "unraid")
URL = os.environ["UNRAID_URL"].rstrip("/")
NAME = "lifeboat-e2e"
DATA = f"/mnt/user/appdata/{NAME}"
TEMPLATE = f"/boot/config/plugins/dockerMan/templates-user/my-{NAME}.xml"
CONFIG = "/boot/config/plugins/lifeboat/config.json"
REBUILD = "/usr/local/emhttp/plugins/dynamix.docker.manager/scripts/rebuild_container"
DEST = json.loads(os.environ.get("LIFEBOAT_DEST") or json.dumps(
    {"id": "e2e", "name": "E2E", "provider": "local", "settings": {"path": "/tmp/lifeboat-e2e-repo"}}))
PASSWORD = "e2e-" + hashlib.sha256(os.urandom(16)).hexdigest()[:24]

XML = f"""<?xml version="1.0"?>
<Container version="2">
  <Name>{NAME}</Name>
  <Repository>busybox:stable</Repository>
  <Registry/>
  <Network>bridge</Network>
  <MyIP/>
  <Shell>sh</Shell>
  <Privileged>false</Privileged>
  <Support/><Project/>
  <Overview>Throwaway container used by the Lifeboat end-to-end test.</Overview>
  <Category/><WebUI/><TemplateURL/><Icon/>
  <ExtraParams/>
  <PostArgs>sleep 1000000</PostArgs>
  <CPUset/><DateInstalled>0</DateInstalled><DonateText/><DonateLink/><Requires/>
  <Config Name="Data" Target="/data" Default="" Mode="rw" Description="" Type="Path" Display="always" Required="false" Mask="false">{DATA}</Config>
</Container>
"""


def ssh(script, check=True):
    result = subprocess.run(["ssh", "-o", "BatchMode=yes", HOST, "bash -s"], input=script, capture_output=True, text=True)
    if check and result.returncode != 0:
        raise SystemExit(f"ssh failed: {result.stderr.strip() or result.stdout.strip()}")
    return result.stdout.strip()


class Api:
    def __init__(self):
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        form = urllib.parse.urlencode({"username": os.environ["UNRAID_USER"], "password": os.environ["UNRAID_PASS"]}).encode()
        self.opener.open(URL + "/login", form, timeout=30)
        page = self.opener.open(URL + "/Settings/Lifeboat", timeout=60).read().decode(errors="replace")
        self.csrf = page.split('data-csrf="', 1)[1].split('"', 1)[0]

    def call(self, action, payload=None):
        form = urllib.parse.urlencode({"csrf_token": self.csrf, "action": action, "payload": json.dumps(payload or {})}).encode()
        reply = json.loads(self.opener.open(URL + "/plugins/lifeboat/api.php", form, timeout=300).read())
        if not reply["ok"]:
            raise SystemExit(f"{action} failed: {reply['error']}")
        return reply["data"]

    def until_stopped(self, limit=300):
        """Waits until the running job has stopped the test container; returns the worker's pid."""
        deadline = time.time() + limit
        while time.time() < deadline:
            job = self.call("job")["job"]
            if job and job["status"] != "running":
                raise SystemExit(f"the job ended before it could be interrupted: {job['step']}")
            if job and any(f"Stopping {NAME}" in line for line in job["log"]):
                # The log line comes first; wait until Docker has really stopped it.
                if ssh(f"docker inspect -f '{{{{.State.Running}}}}' {NAME}") == "false":
                    return job["pid"]
            time.sleep(0.5)
        raise SystemExit("the container was never stopped")

    def wait(self, what, limit=900, expect="success"):
        deadline = time.time() + limit
        job = None
        while time.time() < deadline:
            job = self.call("job")["job"]
            if job and job["status"] != "running":
                print(f"  {what}: {job['status']} - {job['step']}")
                if job["status"] != expect:
                    print("\n".join(job["log"][-25:]))
                    raise SystemExit(f"{what} did not succeed")
                return job
            time.sleep(2)
        raise SystemExit(f"{what} timed out; last state: {job}")


def step(text):
    print(f"\n== {text}")


def main():
    saved_config = ssh(f"cat {CONFIG} 2>/dev/null || true")
    try:
        step("Create a throwaway container with known data")
        ssh(f"""set -e
docker rm -f {NAME} >/dev/null 2>&1 || true
rm -rf {DATA} && mkdir -p {DATA}/nested/deep
echo 'important record' > {DATA}/db.txt
head -c 3000000 /dev/urandom > {DATA}/nested/blob.bin
echo 'deep file' > {DATA}/nested/deep/note.txt
cat > {TEMPLATE} <<'XML'
{XML}XML
php {REBUILD} {NAME} >/dev/null 2>&1
docker start {NAME} >/dev/null
""")
        before = ssh(f"cd {DATA} && find . -type f -exec sha256sum {{}} + | sort -k2")
        assert ssh(f"docker inspect -f '{{{{.State.Running}}}}' {NAME}") == "true"
        print("  container is running;", len(before.splitlines()), "files")

        api = Api()
        step("Configure Lifeboat through its API")
        boot = api.call("bootstrap")
        assert boot["engineReady"], "backup engine missing"
        item = next(i for i in boot["items"] if i["id"] == f"container:{NAME}")
        assert item["dataPaths"] == [DATA], item
        print("  test:", api.call("testDestination", {"destination": DEST})["message"])
        config = {
            "setupComplete": True, "password": PASSWORD, "destinations": [DEST],
            "items": {"flash": {"enabled": True}, "vms": {"enabled": True},
                      f"container:{NAME}": {"enabled": True, "mode": "stop", "paths": [DATA]}},
            "schedule": {"enabled": False, "frequency": "daily", "time": "03:00", "weekday": 0},
        }
        api.call("saveConfig", {"config": config})

        step("Back up")
        api.call("runBackup")
        job = api.wait("backup")
        assert any("Stopping" in line for line in job["log"]) and any("Starting" in line for line in job["log"])
        assert ssh(f"docker inspect -f '{{{{.State.Running}}}}' {NAME}") == "true", "container was not started again"
        run = api.call("bootstrap")["history"][0]
        assert run["status"] == "success", run
        print("  items:", [(i["name"], i["status"]) for i in run["items"]], "uploaded", run["bytesAdded"], "bytes")

        step("Simulate a disaster: remove the container, its data and its template")
        ssh(f"docker rm -f {NAME} >/dev/null; rm -rf {DATA} {TEMPLATE}")

        step("Restore")
        runs = api.call("runs", {"destinationId": DEST["id"]})["runs"]
        detail = api.call("run", {"destinationId": DEST["id"], "snapshot": runs[0]["snapshot"]})
        entry = next(i for i in detail["items"] if i["id"] == f"container:{NAME}")
        assert entry["presentHere"] is False and entry["hasTemplate"] is True, entry
        api.call("restore", {"destinationId": DEST["id"], "snapshot": runs[0]["snapshot"], "items": [f"container:{NAME}"], "keepPrevious": False})
        api.wait("restore")

        step("Verify")
        after = ssh(f"cd {DATA} && find . -type f -exec sha256sum {{}} + | sort -k2")
        assert after == before, "restored data differs from the original"
        assert ssh(f"docker inspect -f '{{{{.State.Running}}}}' {NAME}") == "true", "container is not running after restore"
        assert ssh(f"test -f {TEMPLATE} && echo yes") == "yes", "template was not restored"
        assert ssh(f"docker exec {NAME} cat /data/db.txt") == "important record"
        print("  data identical, template back, container running and reading its data")

        step("Restore over live data keeps a copy when asked")
        ssh(f"echo 'changed after backup' > {DATA}/db.txt")
        api.call("restore", {"destinationId": DEST["id"], "snapshot": runs[0]["snapshot"], "items": [f"container:{NAME}"], "keepPrevious": True})
        api.wait("restore")
        assert ssh(f"cat {DATA}/db.txt") == "important record"
        assert ssh(f"cat {DATA}.lifeboat-previous-*/db.txt") == "changed after backup"
        assert ssh(f"docker inspect -f '{{{{.State.Running}}}}' {NAME}") == "true"
        print("  previous copy kept beside the restored data")

        step("Cancel a backup while the container is stopped")
        config["password"] = ""  # blank keeps the stored password
        config["limits"] = {"uploadKbps": 100, "stopTimeout": 60}  # slow enough to catch mid-copy
        api.call("saveConfig", {"config": config})
        ssh(f"head -c 4000000 /dev/urandom > {DATA}/nested/blob2.bin")
        api.call("runBackup")
        api.until_stopped()
        api.call("cancel")
        job = api.wait("cancelled backup", expect="cancelled", limit=120)
        assert "started again" in job["step"], job["step"]
        assert ssh(f"docker inspect -f '{{{{.State.Running}}}}' {NAME}") == "true", "container left stopped after cancel"
        print("  container was started again")

        step("Kill a backup outright, then let Lifeboat clean up")
        ssh(f"head -c 4000000 /dev/urandom > {DATA}/nested/blob3.bin")
        api.call("runBackup")
        pid = api.until_stopped()
        ssh(f"pkill -9 -P {pid}; kill -9 {pid}; sleep 1; test -f /var/lib/lifeboat/journal.json")
        assert ssh(f"docker inspect -f '{{{{.State.Running}}}}' {NAME}") == "false"
        ssh("/usr/local/emhttp/plugins/lifeboat/bin/lifeboat-worker recover")
        assert ssh(f"docker inspect -f '{{{{.State.Running}}}}' {NAME}") == "true", "recovery did not start the container"
        assert ssh("test -f /var/lib/lifeboat/journal.json && echo yes || echo no") == "no"
        assert api.call("job")["job"]["status"] == "failed"
        print("  the killed job was detected and the container started by the recovery pass")
        print("\nEND-TO-END TEST PASSED")
    finally:
        step("Clean up")
        ssh(f"docker rm -f {NAME} >/dev/null 2>&1; rm -rf {DATA} {DATA}.lifeboat-previous-* {TEMPLATE} /tmp/lifeboat-e2e-repo; sed -i '/^{NAME}/d' /var/lib/docker/unraid-autostart 2>/dev/null; true", check=False)
        if saved_config:
            ssh(f"cat > {CONFIG} <<'JSON'\n{saved_config}\nJSON\n", check=False)
        else:
            ssh(f"rm -f {CONFIG} /boot/config/plugins/lifeboat/history.json /boot/config/plugins/lifeboat/maintenance.json /boot/config/plugins/lifeboat/lifeboat.cron; /usr/local/sbin/update_cron", check=False)
        print("  done")


if __name__ == "__main__":
    sys.exit(main())
