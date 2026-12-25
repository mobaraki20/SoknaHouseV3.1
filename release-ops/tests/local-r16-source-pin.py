#!/usr/bin/env python3
"""Derive the exact cumulative Local R16 source pin; QA-only, never install authority."""
from __future__ import annotations
import argparse
import hashlib
import io
import json
from pathlib import Path
import subprocess
import zipfile

ROOT = Path(__file__).resolve().parents[2]
R15_COMMIT = "ea39e805b56ac3d6c37f8988a1da4f3018e2d9fb"
R15_LOCAL_TREE = "975189f64179023cf457f87e6bdc32f15cc9b4f4"
R15_PUBLIC_TREE = "5f36dfb6390e9c9b88e2329617d75ebfd1bb3301"
R15_SHARED = ROOT / "release-ops/inputs/local-c82-r15-shared-manifest.json"
R15_SHARED_SHA = "f7ee40ab7ffecb86d68f4f83fb88208c593d68c7e5570f1797bdf489df1601b1"
SOURCE_FILE = "SOKNA-LOCAL-SCM-OPS-C82-R16-SOFTWARE-ONLY.zip"
CHECKPOINT = "SCM-OPS-LOCAL-C82-R16-SOFTWARE-ONLY-20261225"
EXPECTED_CHANGED = {
    "public/assets/scds/guest.js",
    "src/Domain/GuestLan/GuestLanGatewayService.php",
    "src/Domain/GuestLan/GuestLanPageRenderer.php",
}
H = lambda value: hashlib.sha256(value).hexdigest()

def git(*args: str) -> bytes:
    return subprocess.check_output(["git", "-C", str(ROOT), *args])

def tree_bytes(spec: str) -> tuple[str, dict[str, bytes], dict[str, str]]:
    tree_sha = git("rev-parse", spec).decode().strip()
    rows = git("ls-tree", "-r", "-z", tree_sha).split(b"\0")
    content: dict[str, bytes] = {}
    blobs: dict[str, str] = {}
    for raw in rows:
        if not raw:
            continue
        meta, raw_path = raw.split(b"\t", 1)
        mode, kind, oid = meta.decode("ascii").split()
        path = raw_path.decode("utf-8")
        if mode != "100644" or kind != "blob" or path in content:
            raise ValueError("UNSUPPORTED_SOURCE_TREE_ENTRY:" + path)
        content[path] = git("cat-file", "blob", oid)
        blobs[path] = oid
    return tree_sha, content, blobs

def source_zip(files: dict[str, bytes]) -> bytes:
    buffer = io.BytesIO()
    with zipfile.ZipFile(buffer, "w", compression=zipfile.ZIP_STORED) as archive:
        for path, data in sorted(files.items()):
            info = zipfile.ZipInfo(path, (1980, 1, 1, 0, 0, 0))
            info.create_system = 3
            info.external_attr = 0o100644 << 16
            archive.writestr(info, data)
    return buffer.getvalue()

def verify_shared(local: dict[str, bytes], public: dict[str, bytes]) -> dict:
    raw = R15_SHARED.read_bytes()
    if H(raw) != R15_SHARED_SHA:
        raise ValueError("R15_SHARED_MANIFEST_PIN")
    manifest = json.loads(raw)
    for row in manifest["files"]:
        if H(local[row["local_path"]]) != row["sha256"] or H(public[row["public_path"]]) != row["sha256"]:
            raise ValueError("SHARED_COMMON_DRIFT:" + row["local_path"])
    for row in manifest["host_exceptions"]:
        if H(local[row["local_path"]]) != row["local_sha256"] or H(public[row["public_path"]]) != row["public_sha256"]:
            raise ValueError("SHARED_HOST_EXCEPTION_DRIFT:" + row["local_path"])
    return manifest

def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--out", required=True, type=Path)
    args = parser.parse_args()
    args.out.mkdir(parents=True, exist_ok=False)
    local_tree, local, local_blobs = tree_bytes("HEAD:apps/local")
    public_tree, public, _ = tree_bytes("HEAD:apps/public")
    old_tree, _, old_blobs = tree_bytes(R15_LOCAL_TREE)
    if old_tree != R15_LOCAL_TREE or public_tree != R15_PUBLIC_TREE:
        raise ValueError("R15_BASE_OR_PUBLIC_TREE_DRIFT")
    if len(local) != 638 or sum(p.startswith("database/migrations/") and p.endswith(".sql") for p in local) != 101:
        raise ValueError("UNEXPECTED_LOCAL_SOURCE_INVENTORY")
    if "resources/H297_MENU_PRODUCT_MODEL_V2.json" in local:
        raise ValueError("PRIVATE_RESOURCE_MUST_REMAIN_EXCLUDED")
    inventory = json.loads(local["resources/local-managed-files-v1.json"])
    if set(inventory["files"]) != set(local):
        raise ValueError("LOCAL_MANAGED_INVENTORY_MISMATCH")
    changed = sorted(p for p in set(old_blobs) | set(local_blobs) if old_blobs.get(p) != local_blobs.get(p))
    if set(changed) != EXPECTED_CHANGED:
        raise ValueError("UNEXPECTED_R16_DELTA:" + repr(changed))
    migration_changes = [p for p in changed if p.startswith("database/migrations/") and p.endswith(".sql")]
    if migration_changes:
        raise ValueError("R16_MUST_NOT_ADD_OR_CHANGE_MIGRATIONS")
    manifest = verify_shared(local, public)
    source_digest = H("".join(path + ":" + H(data) + "\n" for path, data in sorted(local.items())).encode())
    raw_zip = source_zip(local)
    pin = {
        "checkpoint": CHECKPOINT,
        "base_commit": R15_COMMIT,
        "base_local_tree": R15_LOCAL_TREE,
        "local_git_tree_sha": local_tree,
        "public_git_tree_sha": public_tree,
        "source_file": SOURCE_FILE,
        "source_zip_sha256": H(raw_zip),
        "source_tree_sha256": source_digest,
        "file_count": len(local),
        "migration_count": 101,
        "original_version": local["VERSION.txt"].decode("utf-8").strip(),
        "changed_files": changed,
        "unchanged_files": len(local) - len(changed),
        "migration_changes": [],
        "shared_manifest_file": "release-ops/inputs/local-c82-r15-shared-manifest.json",
        "shared_manifest_sha256": R15_SHARED_SHA,
        "shared_common_files": len(manifest["files"]),
        "shared_host_exceptions": len(manifest["host_exceptions"]),
        "source_approved": False,
        "owner_approval_for_release": False,
        "development_only": True,
    }
    (args.out / "local-r16-source-pin.json").write_text(json.dumps(pin, ensure_ascii=False, sort_keys=True, indent=2) + "\n", encoding="utf-8")
    print("BEGIN_R16_SOURCE_PIN")
    print(json.dumps(pin, ensure_ascii=False, sort_keys=True, indent=2))
    print("END_R16_SOURCE_PIN")

if __name__ == "__main__":
    main()
