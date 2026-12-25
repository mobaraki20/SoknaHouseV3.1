#!/usr/bin/env python3
"""Derive immutable Local R15 source and shared-UI pins from the exact checkout.
This is source registration evidence only; it creates no installable package.
"""
from __future__ import annotations
import argparse
import copy
import hashlib
import io
import json
from pathlib import Path
import subprocess
import zipfile

ROOT = Path(__file__).resolve().parents[2]
R14_COMMIT = "785490db5f0610ebfe053b9edcde75d1c0e855c3"
R14_LOCAL_TREE = "55dad757bbef8a4aecccc2f627a5a77b5eb221ed"
R14_SHARED = ROOT / "release-ops/inputs/local-c82-r11-shared-manifest.json"
SOURCE_FILE = "SOKNA-LOCAL-SCM-OPS-C82-R15C-SOFTWARE-ONLY.zip"
CHECKPOINT = "SCM-OPS-LOCAL-C82-R15C-SOFTWARE-ONLY-20261225"
R15B_LOCAL_TREE = "319256559b86873b16d08b3e725a5bbc40229641"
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


def derive_shared(local: dict[str, bytes], public: dict[str, bytes]) -> dict:
    manifest = json.loads(R14_SHARED.read_text(encoding="utf-8"))
    common = []
    exceptions = copy.deepcopy(manifest["host_exceptions"])
    converted = []
    for original in manifest["files"]:
        row = dict(original)
        lp, pp = row["local_path"], row["public_path"]
        if lp not in local or pp not in public:
            raise ValueError("SHARED_FILE_MISSING:" + lp)
        lb, pb = local[lp], public[pp]
        if lb == pb:
            row["sha256"] = H(lb)
            row["size"] = len(lb)
            common.append(row)
        else:
            converted.append({
                "comparison": "host-adapter-with-shared-visual-contract",
                "local_path": lp,
                "local_sha256": H(lb),
                "local_size_bytes": len(lb),
                "owner": "local-subscriber-archive-filter",
                "public_path": pp,
                "public_sha256": H(pb),
                "public_size_bytes": len(pb),
                "reason": "Local adds an administrator-only archived-customer status filter. Public retains its separate projected and permission-gated subscriber workflow; preserve this Local-only archive capability as a host exception.",
                "reviewed_at": "2026-12-25",
            })
    if [x["local_path"] for x in converted] != ["resources/shared-staff-ui/subscribers-workspace.php"]:
        raise ValueError("UNEXPECTED_SHARED_HOST_DRIFT:" + repr([x["local_path"] for x in converted]))
    for row in exceptions:
        lp, pp = row["local_path"], row["public_path"]
        if lp not in local or pp not in public:
            raise ValueError("HOST_EXCEPTION_FILE_MISSING:" + lp)
        row["local_sha256"] = H(local[lp])
        row["local_size_bytes"] = len(local[lp])
        row["public_sha256"] = H(public[pp])
        row["public_size_bytes"] = len(public[pp])
    common.sort(key=lambda x: x["local_path"])
    exceptions.extend(converted)
    exceptions.sort(key=lambda x: x["local_path"])
    manifest["files"] = common
    manifest["host_exceptions"] = exceptions
    manifest["artifact_sha256"] = H("".join(
        x["local_path"] + "\0" + x["sha256"] + "\n"
        for x in sorted(common, key=lambda x: x["local_path"])
    ).encode())
    manifest["local_version"] = local["VERSION.txt"].decode("utf-8").strip()
    manifest["classification_note"] = (
        "Local R15 cumulative QA source, 2026-12-25: refresh the exact shared staff UI ledger. "
        "Common files remain byte-identical across Local/Public; the Local administrator-only "
        "subscriber archive filter is explicitly retained as a host exception. This ledger proves "
        "byte identity, not visual or behavioral acceptance."
    )
    return manifest


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--out", required=True, type=Path)
    args = parser.parse_args()
    args.out.mkdir(parents=True, exist_ok=False)

    local_tree, local, local_blobs = tree_bytes("HEAD:apps/local")
    public_tree, public, _ = tree_bytes("HEAD:apps/public")
    old_tree, _, old_blobs = tree_bytes(R14_LOCAL_TREE)
    if git("rev-parse", "HEAD").decode().strip() == "":
        raise ValueError("HEAD_REQUIRED")
    if len(local) != 638 or sum(
        p.startswith("database/migrations/") and p.endswith(".sql") for p in local
    ) != 101:
        raise ValueError("UNEXPECTED_LOCAL_SOURCE_INVENTORY")
    if "resources/H297_MENU_PRODUCT_MODEL_V2.json" in local:
        raise ValueError("PRIVATE_RESOURCE_MUST_REMAIN_EXCLUDED")
    inventory = json.loads(local["resources/local-managed-files-v1.json"])
    generated = {"resources/release-identity-v1.json", "resources/build-provenance.json"}
    if set(inventory["files"]) != set(local) | generated:
        raise ValueError("LOCAL_MANAGED_INVENTORY_MISMATCH")

    changed = sorted(
        p for p in set(old_blobs) | set(local_blobs)
        if old_blobs.get(p) != local_blobs.get(p)
    )
    unchanged = sum(1 for p, oid in old_blobs.items() if local_blobs.get(p) == oid)
    _, _, prior_blobs = tree_bytes(R15B_LOCAL_TREE)
    r15c_delta = sorted(p for p in set(prior_blobs) | set(local_blobs) if prior_blobs.get(p) != local_blobs.get(p))
    expected_delta = ["public/assets/staff-app/preparation-workspace.js", "src/Domain/Preparation/PreparationService.php"]
    if r15c_delta != expected_delta:
        raise ValueError("UNEXPECTED_R15C_DELTA:" + repr(r15c_delta))
    if len(changed) != 29 or "database/migrations/0101_local_followups_marketing_subscribers.sql" not in changed:
        raise ValueError("UNEXPECTED_R15C_CUMULATIVE_DELTA")
    migration_changes = [p for p in changed if p.startswith("database/migrations/") and p.endswith(".sql")]

    digest = H("".join(
        path + ":" + H(data) + "\n" for path, data in sorted(local.items())
    ).encode())
    raw_zip = source_zip(local)
    (args.out / SOURCE_FILE).write_bytes(raw_zip)
    manifest = derive_shared(local, public)
    manifest_bytes = (json.dumps(manifest, ensure_ascii=False, sort_keys=True, indent=2) + "\n").encode()
    manifest_sha = H(manifest_bytes)
    (args.out / "local-c82-r15-shared-manifest.json").write_bytes(manifest_bytes)

    pin = {
        "checkpoint": CHECKPOINT,
        "base_commit": R14_COMMIT,
        "parent_checkpoint": "SCM-OPS-LOCAL-C82-R15B-SOFTWARE-ONLY-20261225",
        "parent_local_tree": R15B_LOCAL_TREE,
        "preview_delta": r15c_delta,
        "base_local_tree": R14_LOCAL_TREE,
        "local_git_tree_sha": local_tree,
        "public_git_tree_sha": public_tree,
        "source_file": SOURCE_FILE,
        "source_zip_sha256": H(raw_zip),
        "source_tree_sha256": digest,
        "file_count": len(local),
        "migration_count": len(migration_changes) + 100,
        "original_version": local["VERSION.txt"].decode("utf-8").strip(),
        "changed_files": changed,
        "unchanged_files": unchanged,
        "migration_changes": migration_changes,
        "shared_manifest_file": "release-ops/inputs/local-c82-r15-shared-manifest.json",
        "shared_manifest_sha256": manifest_sha,
        "shared_common_files": len(manifest["files"]),
        "shared_host_exceptions": len(manifest["host_exceptions"]),
        "converted_shared_host_exceptions": [x["local_path"] for x in manifest["host_exceptions"] if x.get("owner") == "local-subscriber-archive-filter"],
        "source_approved": False,
        "owner_approval_for_release": False,
        "development_only": True,
    }
    (args.out / "local-r15-source-pin.json").write_text(
        json.dumps(pin, ensure_ascii=False, sort_keys=True, indent=2) + "\n", encoding="utf-8"
    )
    print("BEGIN_R15C_SOURCE_PIN")
    print(json.dumps(pin, ensure_ascii=False, sort_keys=True, indent=2))
    print("END_R15C_SOURCE_PIN")
    print("BEGIN_R15_SHARED_MANIFEST")
    print(manifest_bytes.decode("utf-8"), end="")
    print("END_R15_SHARED_MANIFEST")


if __name__ == "__main__":
    main()
