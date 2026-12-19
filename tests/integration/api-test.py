#!/usr/bin/env python3
"""HTTP/WebDAV integration and bounded directory performance checks."""
from __future__ import annotations

import argparse
import base64
import concurrent.futures
import hashlib
import http.client
import json
import os
import re
import subprocess
import threading
import tempfile
import time
import uuid
import urllib.error
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET
from pathlib import Path

PROJECT = "apc-nc35-integration"
COMPOSE = Path(__file__).with_name("compose.yaml")
WORKER_CLASS = "OCA\\ApplePhotosConnector\\BackgroundJob\\ScanWorkerJob"
CATALOG_WORKER_CLASS = "OCA\\ApplePhotosConnector\\BackgroundJob\\MetadataCatalogWorkerJob"
OC_NS = "{http://owncloud.org/ns}"


def ensure_user(user: str, password: str) -> None:
    env = os.environ.copy()
    env["OC_PASS"] = password
    base = ["docker", "compose", "--project-name", PROJECT, "-f", str(COMPOSE),
            "exec", "-T", "-e", "OC_PASS", "-u", "www-data", "web", "php", "occ"]
    info = subprocess.run(base + ["user:info", user], stdout=subprocess.DEVNULL,
                          stderr=subprocess.DEVNULL, check=False)
    if info.returncode != 0:
        subprocess.run(base + ["user:add", "--password-from-env", user], env=env,
                       check=True, stdout=subprocess.DEVNULL)


class Client:
    def __init__(self, base: str, user: str, password: str):
        self.base = base.rstrip("/")
        self.user = user
        self.host_header = os.environ.get("APC_IT_HOST_HEADER")
        token = base64.b64encode(f"{user}:{password}".encode()).decode()
        self.auth = "Basic " + token
        self.api = self.base + "/apps/apple_photos_connector/api/v1/reconciliation"
        self.dav_root = self.base + "/remote.php/dav/files/" + urllib.parse.quote(user, safe="")

    def request(self, url: str, method: str = "GET", body: bytes | None = None,
                content_type: str | None = None, extra: dict[str, str] | None = None,
                authenticated: bool = True):
        headers = {"Authorization": self.auth} if authenticated else {}
        if self.host_header:
            headers["Host"] = self.host_header
        if content_type:
            headers["Content-Type"] = content_type
        if extra:
            headers.update(extra)
        req = urllib.request.Request(url, data=body, method=method, headers=headers)
        try:
            with urllib.request.urlopen(req, timeout=60) as response:
                return response.status, response.read(), response.headers
        except urllib.error.HTTPError as error:
            return error.code, error.read(), error.headers

    def api_call(self, path: str, method: str = "GET", payload=None):
        body = None if payload is None else json.dumps(payload).encode()
        status, raw, _ = self.request(self.api + path, method, body,
                                      "application/json" if body is not None else None)
        try:
            data = json.loads(raw) if raw else {}
        except json.JSONDecodeError:
            raise AssertionError(f"API {method} {path} returned non-JSON HTTP {status}")
        return status, data

    def catalog_call(self, path: str, method: str = "GET", payload=None):
        body = None if payload is None else json.dumps(payload).encode()
        url = self.base + "/apps/apple_photos_connector/api/v1/catalog" + path
        status, raw, _ = self.request(url, method, body,
                                      "application/json" if body is not None else None)
        try:
            data = json.loads(raw) if raw else {}
        except json.JSONDecodeError:
            raise AssertionError(f"Catalog API {method} {path} returned non-JSON HTTP {status}")
        return status, data

    def dav(self, path: str, method: str, body: bytes = b"", extra=None):
        encoded = "/".join(urllib.parse.quote(part, safe="") for part in path.strip("/").split("/"))
        return self.request(self.dav_root + "/" + encoded, method, body,
                            "application/octet-stream" if method == "PUT" else None, extra)

    def make_dir(self, path: str) -> None:
        status, _, _ = self.dav(path, "MKCOL")
        if status not in (201, 405):
            raise AssertionError(f"MKCOL {path} returned HTTP {status}")

    def put(self, path: str, data: bytes) -> None:
        status, _, _ = self.dav(path, "PUT", data)
        if status not in (201, 204):
            raise AssertionError(f"PUT {path} returned HTTP {status}")

    def folder_id(self, path: str) -> int:
        body = (b'<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
                b'<d:prop><oc:fileid/><d:resourcetype/></d:prop></d:propfind>')
        status, raw, _ = self.dav(path, "PROPFIND", body, {"Depth": "0", "Content-Type": "application/xml"})
        if status != 207:
            raise AssertionError(f"PROPFIND {path} returned HTTP {status}")
        root = ET.fromstring(raw)
        value = root.find(f".//{OC_NS}fileid")
        if value is None or not value.text or not value.text.isdigit():
            raise AssertionError(f"Nextcloud did not return a folder file ID for {path}")
        return int(value.text)


def check(condition: bool, message: str) -> None:
    if not condition:
        raise AssertionError(message)
    print("PASS: " + message, flush=True)


def worker_once(job_class: str = WORKER_CLASS) -> None:
    command = ["docker", "compose", "--project-name", PROJECT, "-f", str(COMPOSE),
               "exec", "-T", "-u", "www-data", "web", "php", "occ",
               "background-job:worker", "--once", job_class]
    subprocess.run(command, check=True, timeout=90, stdout=subprocess.DEVNULL)


def worker_concurrently(scan_id: str) -> None:
    command = ["docker", "compose", "--project-name", PROJECT, "-f", str(COMPOSE),
               "exec", "-T", "-e", "APC_IT_SCAN_ID", "-u", "www-data", "web", "php", "/opt/apc-it/process-scan.php"]
    processes = []
    for _ in range(2):
        env = os.environ.copy()
        env["APC_IT_SCAN_ID"] = scan_id
        processes.append(subprocess.Popen(command, env=env, stdout=subprocess.DEVNULL))
    statuses = [process.wait(timeout=90) for process in processes]
    check(statuses == [0, 0], "two Nextcloud PHP processes race on the same scan without failure")


def postgres_scalar(query: str) -> str:
    command = ["docker", "compose", "--project-name", PROJECT, "-f", str(COMPOSE),
               "exec", "-T", "db", "psql", "-At", "-v", "ON_ERROR_STOP=1",
               "-U", "nextcloud", "-d", "nextcloud", "-c", query]
    result = subprocess.run(command, check=True, capture_output=True, text=True)
    return result.stdout.strip()


def concurrent_index_upsert() -> None:
    command = ["docker", "compose", "--project-name", PROJECT, "-f", str(COMPOSE),
               "exec", "-T", "-e", "APC_IT_UPSERT_VARIANT", "-u", "www-data", "web", "php", "/opt/apc-it/upsert-index.php"]
    processes = []
    for variant in ("a", "b"):
        env = os.environ.copy()
        env["APC_IT_UPSERT_VARIANT"] = variant
        processes.append(subprocess.Popen(command, env=env, stdout=subprocess.DEVNULL))
    statuses = [process.wait(timeout=90) for process in processes]
    check(statuses == [0, 0], "parallel Nextcloud setValues writes both complete without a unique-key failure")
    path_key = hashlib.sha256(b"APC-Integration/ConcurrentUpsert/synthetic.bin").hexdigest()
    rows = postgres_scalar("SELECT count(*) FROM oc_apc_external_files WHERE user_id='apc_owner' "
                           "AND file_id=900000000000 AND path_key='" + path_key + "'")
    sha = postgres_scalar("SELECT sha256 FROM oc_apc_external_files WHERE user_id='apc_owner' "
                          "AND file_id=900000000000 AND path_key='" + path_key + "'")
    check(rows == "1" and sha in (hashlib.sha256(b"upsert-a").hexdigest(),
                                   hashlib.sha256(b"upsert-b").hexdigest()),
          "parallel setValues writes leave one valid user/file/path row")


def recover_expired_jobs() -> None:
    recovery_class = "OCA\\ApplePhotosConnector\\BackgroundJob\\ScanRecoveryJob"
    job_id = postgres_scalar("SELECT id FROM oc_jobs WHERE class='" + recovery_class + "' LIMIT 1")
    check(job_id.isdigit(), "timed recovery job is registered with Nextcloud")
    command = ["docker", "compose", "--project-name", PROJECT, "-f", str(COMPOSE),
               "exec", "-T", "-u", "www-data", "web", "php", "occ",
               "background-job:execute", "--force-execute", job_id]
    subprocess.run(command, check=True, timeout=90, stdout=subprocess.DEVNULL)


def run_scan(owner: Client, profile_id: int, worker_limit: int = 10000, concurrent_first: bool = False):
    status, response = owner.api_call("/scans", "POST", {"profileId": profile_id})
    check(status == 202, f"scan queued (HTTP {status})")
    scan_id = response["scan"]["scanId"]
    first = True
    for _ in range(worker_limit):
        status, current = owner.api_call(f"/scans/{scan_id}")
        check(status == 200, "scan status is owner-readable")
        scan = current["scan"]
        if scan["state"] in ("completed", "failed", "cancelled"):
            return scan_id, scan
        if first and concurrent_first:
            worker_concurrently(scan_id)
            # The direct competing calls leave the separately queued Nextcloud job
            # in the queue; execute it once to verify the registered worker path too.
            worker_once()
        else:
            worker_once()
        first = False
    raise AssertionError(f"Scan {scan_id} exceeded {worker_limit} worker invocations")


def profile(owner: Client, name: str, folder_id: int, methods=None):
    status, body = owner.api_call("/profiles", "POST", {
        "name": name, "folderIds": [folder_id], "includeSubfolders": True,
        "methods": methods or ["sha256"]})
    check(status == 201, f"profile '{name}' created")
    return body["profile"]["id"]


def smoke(args) -> None:
    owner = Client(args.url, "apc_owner", args.owner_password)
    second = Client(args.url, "apc_second", args.second_password)
    ensure_user(owner.user, args.owner_password)
    ensure_user(second.user, args.second_password)
    root = "APC-Integration-" + uuid.uuid4().hex[:8]
    owner.make_dir(root)
    owner.make_dir(root + "/Exact")
    owner.make_dir(root + "/Cancel")
    owner.make_dir(root + "/SameNameA")
    owner.make_dir(root + "/SameNameB")
    owner.make_dir(root + "/Move")
    owner.make_dir(root + "/Catalog")
    owner.make_dir(root + "/Catalog/Nested")
    run_nonce = uuid.uuid4().bytes
    pair_content = b"same synthetic content\x00" + run_nonce
    changed_pair_content = b"same synthetic content\x01" + run_nonce
    owner.put(root + "/Exact/a.bin", pair_content)
    owner.put(root + "/Exact/b.bin", pair_content)
    owner.put(root + "/Exact/delete-a.bin", b"delete fixture content" + run_nonce)
    owner.put(root + "/Exact/delete-b.bin", b"delete fixture content" + run_nonce)
    owner.put(root + "/Exact/different-a.bin", b"AAAA" + run_nonce)
    owner.put(root + "/Exact/different-b.bin", b"BBBB" + run_nonce)
    owner.put(root + "/SameNameA/same.bin", b"name collision A")
    owner.put(root + "/SameNameB/same.bin", b"name collision B")
    owner.put(root + "/Cancel/one.bin", b"cancel and resume fixture")
    owner.put(root + "/Move/old.bin", b"move fixture content")
    owner.put(root + "/Catalog/Nested/synthetic.jpg", b"synthetic catalog metadata only")
    owner.put(root + "/Catalog/ignored.txt", b"synthetic unsupported metadata fixture")
    root_id = owner.folder_id(root)
    exact_id = owner.folder_id(root + "/Exact")
    cancel_id = owner.folder_id(root + "/Cancel")
    move_id = owner.folder_id(root + "/Move")
    catalog_id = owner.folder_id(root + "/Catalog")

    status, listing = owner.api_call("/profiles")
    check(status == 200 and isinstance(listing.get("profiles"), list), "profile list uses HTTP API")
    status, folders = owner.api_call(f"/folders?parentId={root_id}&offset=0&limit=100")
    check(status == 200 and len(folders.get("folders", [])) >= 2, "visible folder listing resolves Nextcloud IDs")
    status, _ = owner.api_call("/profiles", "POST", {
        "name": "bad method", "folderIds": [exact_id], "includeSubfolders": True, "methods": ["bogus"]})
    check(status == 400, "invalid profile method is rejected")
    status, before_bad_folder = owner.api_call("/profiles")
    check(status == 200, "profile list is readable before unavailable-folder validation")
    status, bad_folder = owner.api_call("/profiles", "POST", {
        "name": "bad folder", "folderIds": [999999999], "includeSubfolders": True, "methods": ["sha256"]})
    after_status, after_bad_folder = owner.api_call("/profiles")
    check(status == 403 and bad_folder.get("error", {}).get("code") == "folder_unavailable"
          and after_status == 200 and before_bad_folder.get("profiles") == after_bad_folder.get("profiles"),
          "unavailable folder ID returns 403 without creating a profile")
    status, _ = owner.api_call("/profiles", "POST", {
        "name": "bad body", "folderIds": "not-a-list", "includeSubfolders": True, "methods": ["sha256"]})
    check(status == 400, "non-list folder IDs are rejected")
    status, _ = owner.api_call("/profiles", "GET")
    check(status == 200, "Basic authenticated request succeeds without a CSRF token")
    status, _ = second.api_call("/profiles")
    check(status == 200, "second test user has a separate profile collection")
    status, _ = second.api_call("/scans/11111111-1111-4111-8111-111111111111")
    check(status == 404, "second user cannot read another user's scan")
    status, _, _ = owner.request(owner.api + "/profiles", authenticated=False)
    check(status == 401, "request without Basic authentication is rejected")
    concurrent_index_upsert()

    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        starts = list(pool.map(lambda _: owner.catalog_call("/scans", "POST", {"folderId": catalog_id}), range(2)))
    catalog_ids = [result.get("scan", {}).get("scanId") for status, result in starts if status == 202]
    check(len(catalog_ids) == 2 and catalog_ids[0] == catalog_ids[1],
          "parallel duplicate catalog starts return the same user/folder job")
    catalog_scan_id = catalog_ids[0]
    for _ in range(20):
        worker_once(CATALOG_WORKER_CLASS)
        catalog_status, catalog_result = owner.catalog_call(f"/scans/{catalog_scan_id}")
        if catalog_result.get("scan", {}).get("state") in ("completed", "failed"):
            break
    catalog_scan = catalog_result.get("scan", {})
    check(catalog_status == 200 and catalog_scan.get("state") == "completed"
          and catalog_scan.get("counters", {}).get("filesCatalogued") == 1
          and catalog_scan.get("counters", {}).get("unsupported") == 1,
          "Nextcloud background worker catalogs nested supported media and skips unsupported MIME")
    catalog_rows = postgres_scalar("SELECT count(*) FROM oc_apc_metadata_catalog WHERE user_id='apc_owner' "
                                   "AND scope_folder_id=" + str(catalog_id) + " AND last_scan_id='" + catalog_scan_id + "'")
    check(catalog_rows == "1", "PostgreSQL contains exactly one metadata-only catalog row for the scan")
    foreign_catalog_status, _ = second.catalog_call(f"/scans/{catalog_scan_id}")
    check(foreign_catalog_status == 404, "second test user cannot read another user's catalog scan")

    profile_id = profile(owner, "exact-match-smoke", exact_id)
    status, updated = owner.api_call(f"/profiles/{profile_id}", "PUT", {
        "name": "exact-match-smoke-updated", "folderIds": [exact_id],
        "includeSubfolders": True, "methods": ["sha256"]})
    check(status == 200 and updated["profile"]["name"] == "exact-match-smoke-updated", "profile update persists")
    scan_id, scan = run_scan(owner, profile_id, concurrent_first=True)
    check(scan["state"] == "completed" and not scan["incomplete"], "exact-match scan completes without omissions")
    status, first_page = owner.api_call(f"/scans/{scan_id}/results?limit=1&category=exact")
    groups = first_page.get("items", [])
    if first_page.get("nextCursor") is not None:
        next_status, next_page = owner.api_call(
            f"/scans/{scan_id}/results?after={first_page['nextCursor']}&limit=1&category=exact")
        check(next_status == 200, "result pagination advances by group ID")
        groups.extend(next_page.get("items", []))
    check(status == 200 and len(groups) == 2 and all(len(group["files"]) == 2 for group in groups),
          "two byte-identical pairs form two exact groups")
    check(all("paths" in file for group in groups for file in group["files"]), "result returns current user-visible paths")
    status, foreign = second.api_call(f"/scans/{scan_id}/results")
    check(status == 404, "second user cannot read another user's result groups")

    # Same-size content change invalidates the previous byte-identity group.
    owner.put(root + "/Exact/b.bin", changed_pair_content)
    changed_scan_id, changed_scan = run_scan(owner, profile_id)
    status, changed_results = owner.api_call(f"/scans/{changed_scan_id}/results?category=exact")
    check(status == 200 and changed_scan["state"] == "completed" and len(changed_results["items"]) == 1,
          "same-size content change cannot retain a stale SHA-256 match")

    # Deleting one file after the first result hides that now-singleton group.
    status, _, _ = owner.dav(root + "/Exact/delete-b.bin", "DELETE")
    check(status == 204, "synthetic delete fixture can be removed via WebDAV")
    status, after_delete = owner.api_call(f"/scans/{changed_scan_id}/results?category=exact")
    check(status == 200 and after_delete["items"] == [],
          "result retrieval hides a group after one of its files is deleted")

    move_profile_id = profile(owner, "move-cache-smoke", move_id)
    _, first_move_scan = run_scan(owner, move_profile_id)
    check(first_move_scan["state"] == "completed", "pre-move inventory scan completes")
    destination = owner.dav_root + "/" + root + "/Move/renamed.bin"
    status, _, _ = owner.dav(root + "/Move/old.bin", "MOVE", b"",
                             {"Destination": destination, "Overwrite": "F"})
    check(status in (201, 204), "synthetic file is renamed through WebDAV MOVE")
    _, moved_scan = run_scan(owner, move_profile_id)
    check(moved_scan["state"] == "completed", "post-move inventory scan completes")
    old_path = root + "/Move/old.bin"
    new_path = root + "/Move/renamed.bin"
    old_rows = postgres_scalar("SELECT count(*) FROM oc_apc_external_files WHERE user_id='apc_owner' AND path='" + old_path + "'")
    new_rows = postgres_scalar("SELECT count(*) FROM oc_apc_external_files WHERE user_id='apc_owner' AND path='" + new_path + "'")
    check(old_rows == "1" and new_rows == "1", "moved file records the new path while retaining historical cache evidence")

    cancel_profile_id = profile(owner, "cancel-resume-smoke", cancel_id)
    status, queued = owner.api_call("/scans", "POST", {"profileId": cancel_profile_id})
    check(status == 202, "second scan is queued")
    cancel_scan_id = queued["scan"]["scanId"]
    status, _ = owner.api_call(f"/scans/{cancel_scan_id}/cancel", "POST", {})
    check(status == 200, "API accepts a cancellation request")
    worker_once()
    status, cancelled = owner.api_call(f"/scans/{cancel_scan_id}")
    check(status == 200 and cancelled["scan"]["state"] == "cancelled", "queued scan reaches cancelled state")
    status, _ = owner.api_call(f"/scans/{cancel_scan_id}/resume", "POST", {})
    check(status == 202, "cancelled scan resumes through API")
    for _ in range(20):
        worker_once()
        _, current = owner.api_call(f"/scans/{cancel_scan_id}")
        if current["scan"]["state"] in ("completed", "failed", "cancelled"):
            break
    check(current["scan"]["state"] == "completed", "resumed scan completes through Nextcloud worker")

    recovery_profile_id = profile(owner, "expired-lease-smoke", cancel_id)
    status, queued = owner.api_call("/scans", "POST", {"profileId": recovery_profile_id})
    check(status == 202, "expired-lease fixture scan is queued")
    recovery_scan_id = queued["scan"]["scanId"]
    postgres_scalar("UPDATE oc_apc_scan_jobs SET state='running', lease_until='2000-01-01T00:00:00Z', "
                    "started_at='2000-01-01T00:00:00Z' WHERE scan_id='" + recovery_scan_id + "'")
    recover_expired_jobs()
    for _ in range(50):
        worker_once()
        status, recovered = owner.api_call(f"/scans/{recovery_scan_id}")
        if recovered.get("scan", {}).get("state") in ("completed", "failed", "cancelled"):
            break
    check(status == 200 and recovered["scan"]["state"] == "completed"
          and recovered["scan"]["counters"]["filesIndexed"] == 1,
          "expired lease is requeued by recovery and completed by the Nextcloud worker")

    status, _ = owner.api_call(f"/profiles/{profile_id}", "DELETE")
    check(status == 200, "owner can delete the scan profile")
    for profile_id_to_delete in (move_profile_id, cancel_profile_id, recovery_profile_id):
        status, _ = owner.api_call(f"/profiles/{profile_id_to_delete}", "DELETE")
        check(status == 200, "owner can delete a completed scan profile")
    print("SMOKE RESULT: profile/API, exact matching, user isolation, cancellation and resume passed.")


class StatsSampler:
    def __init__(self):
        self.stop = threading.Event()
        self.peak_memory = 0
        self.peak_memory_text = "unavailable"
        self.peak_cpu = 0.0
        self.thread = threading.Thread(target=self.sample, daemon=True)

    @staticmethod
    def memory_bytes(value: str) -> int:
        match = re.search(r"([0-9.]+)\s*(B|kB|KB|MB|GB|KiB|MiB|GiB)", value)
        if not match:
            return 0
        scale = {"B": 1, "kB": 1000, "KB": 1000, "MB": 1000**2, "GB": 1000**3,
                 "KiB": 1024, "MiB": 1024**2, "GiB": 1024**3}[match.group(2)]
        return int(float(match.group(1)) * scale)

    def sample(self):
        while not self.stop.is_set():
            result = subprocess.run(["docker", "stats", "--no-stream", "--format", "{{.MemUsage}}|{{.CPUPerc}}", "apc-nc35-it-web"],
                                    capture_output=True, text=True, check=False)
            if result.returncode == 0 and "|" in result.stdout:
                memory, cpu = result.stdout.strip().split("|", 1)
                current = self.memory_bytes(memory.split("/")[0].strip())
                if current > self.peak_memory:
                    self.peak_memory = current
                    self.peak_memory_text = memory
                match = re.search(r"([0-9.]+)%", cpu)
                if match:
                    self.peak_cpu = max(self.peak_cpu, float(match.group(1)))
            self.stop.wait(1)

    def __enter__(self):
        self.thread.start()
        return self

    def __exit__(self, *_):
        self.stop.set()
        self.thread.join(timeout=5)


def performance(args) -> None:
    owner = Client(args.url, "apc_owner", args.owner_password)
    ensure_user(owner.user, args.owner_password)
    root = "APC-Performance-" + uuid.uuid4().hex[:8]
    owner.make_dir(root)
    sizes = [100, 1000, 4999, 5001]
    for amount in sizes:
        folder = f"{root}/N{amount}"
        owner.make_dir(folder)
        base_id = owner.folder_id(folder)
        started = time.monotonic()

        def upload(index: int):
            payload = f"synthetic-{amount}-{index:05d}".encode() + b"\x00" * 48
            owner.put(f"{folder}/f-{index:05d}.bin", payload)

        with concurrent.futures.ThreadPoolExecutor(max_workers=8) as pool:
            for done, _ in enumerate(pool.map(upload, range(amount)), start=1):
                if done % 1000 == 0:
                    print(f"uploaded {done}/{amount} into {folder}", flush=True)
        upload_time = time.monotonic() - started
        profile_id = profile(owner, f"directory-{amount}", base_id)
        scan_start = time.monotonic()
        with StatsSampler() as stats:
            scan_id, scan = run_scan(owner, profile_id, worker_limit=max(500, amount // 10))
        scan_time = time.monotonic() - scan_start
        counters = scan["counters"]
        if amount <= 5000:
            check(scan["state"] == "completed" and counters["filesIndexed"] == amount and not scan["incomplete"],
                  f"{amount}-file directory scanned completely")
        else:
            check(scan["state"] == "completed" and scan["incomplete"] and counters["skipped"] >= 1,
                  "5,001-entry directory is explicitly incomplete and not reported as fully scanned")
        print(json.dumps({"folderEntries": amount, "uploadSeconds": round(upload_time, 2),
                          "scanSeconds": round(scan_time, 2), "state": scan["state"],
                          "incomplete": scan["incomplete"], "counters": counters,
                          "webPeakMemory": stats.peak_memory_text,
                          "webPeakCpuPercent": stats.peak_cpu}, sort_keys=True), flush=True)
        show_job_history()
        status, _ = owner.api_call(f"/profiles/{profile_id}", "DELETE")
        check(status == 200, f"temporary {amount}-entry scan profile removed")
    print("PERFORMANCE RESULT: all requested directory thresholds completed.")


def show_job_history() -> None:
    command = ["docker", "compose", "--project-name", PROJECT, "-f", str(COMPOSE),
               "exec", "-T", "-u", "www-data", "web", "php", "occ",
               "background-job:history", "-c", WORKER_CLASS, "-l", "5"]
    result = subprocess.run(command, check=False, capture_output=True, text=True, timeout=60)
    print("Nextcloud worker history (includes PHP job duration/peak memory when available):", flush=True)
    print(result.stdout.strip() or result.stderr.strip() or "No worker history rows returned.", flush=True)


def put_large_file(client: Client, path: str, size: int) -> None:
    parsed = urllib.parse.urlsplit(client.dav_root)
    connection = http.client.HTTPConnection(parsed.hostname, parsed.port or 80, timeout=120)
    encoded = "/".join(urllib.parse.quote(part, safe="") for part in path.strip("/").split("/"))
    destination = urllib.parse.urlsplit(client.dav_root + "/" + encoded).path
    with tempfile.TemporaryFile() as source:
        source.truncate(size)
        source.seek(0)
        connection.putrequest("PUT", destination, skip_host=bool(client.host_header))
        if client.host_header:
            connection.putheader("Host", client.host_header)
        connection.putheader("Authorization", client.auth)
        connection.putheader("Content-Type", "application/octet-stream")
        connection.putheader("Content-Length", str(size))
        connection.endheaders()
        remaining = size
        while remaining:
            chunk = source.read(min(1024 * 1024, remaining))
            if not chunk:
                raise AssertionError("Temporary large-file fixture ended early")
            connection.send(chunk)
            remaining -= len(chunk)
        response = connection.getresponse()
        response.read()
        if response.status not in (201, 204):
            raise AssertionError(f"Large synthetic WebDAV PUT returned HTTP {response.status}")
    connection.close()


def large_file(args) -> None:
    owner = Client(args.url, "apc_owner", args.owner_password)
    ensure_user(owner.user, args.owner_password)
    root = "APC-Large-File-" + uuid.uuid4().hex[:8]
    owner.make_dir(root)
    owner_id = owner.folder_id(root)
    byte_count = 256 * 1024 * 1024 + 1
    started = time.monotonic()
    put_large_file(owner, root + "/over-256-MiB.bin", byte_count)
    upload_seconds = time.monotonic() - started
    profile_id = profile(owner, "hash-deferred-large-file", owner_id)
    scan_id, scan = run_scan(owner, profile_id)
    check(scan["state"] == "completed" and scan["incomplete"]
          and scan["counters"]["hashDeferred"] == 1,
          "file over 256 MiB is hashDeferred and scan is marked incomplete")
    status, result = owner.api_call(f"/scans/{scan_id}/results?category=exact")
    check(status == 200 and result["items"] == [], "hashDeferred file cannot form an exact identity group")
    print(json.dumps({"fileBytes": byte_count, "uploadSeconds": round(upload_seconds, 2),
                      "scanState": scan["state"], "incomplete": scan["incomplete"],
                      "counters": scan["counters"]}, sort_keys=True))


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--mode", choices=("smoke", "performance", "large-file"), required=True)
    parser.add_argument("--url", required=True)
    parser.add_argument("--owner-password", default=os.environ.get("APC_IT_OWNER_PASSWORD"))
    parser.add_argument("--second-password", default=os.environ.get("APC_IT_SECOND_PASSWORD"))
    args = parser.parse_args()
    if not args.owner_password or not args.second_password:
        parser.error("set APC_IT_OWNER_PASSWORD and APC_IT_SECOND_PASSWORD, or pass test-only password options")
    if args.mode == "smoke":
        smoke(args)
    elif args.mode == "performance":
        performance(args)
    else:
        large_file(args)


if __name__ == "__main__":
    try:
        main()
    except Exception as error:
        print(f"FAIL: {type(error).__name__}: {error}", flush=True)
        raise
