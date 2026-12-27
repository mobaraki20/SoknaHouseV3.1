#!/usr/bin/env python3
"""Pin and examine a full SOURCE snapshot before packaging (no edits or deployment).

This is deliberately separate from audit.py: accepted full SOURCE ZIPs may carry
old VERSION.txt (release stamping happens later), and are NEVER installer ZIPs.
"""
from __future__ import annotations

import argparse
import io
import json
import pathlib
import sys
import zipfile

from audit import hashes, issue, sha, check_public_root_clean, check_public_update, check_local_release
from local_web_tree import check_local_web_tree

HEX = set("0123456789abcdef")


def approved_local_clean_qa(checkpoint_id: str, item: dict, source: dict) -> bool:
    owner = source.get("owner_installable_update") or {}
    approval = source.get("owner_approval") or {}
    clean_path = (item.get("provenance") or {}).get("clean_install_path") or {}
    expected_route = {
        "SCM-OPS-LOCAL-R19-UX-READBACK-20261227": "local-r19-web-clean",
        "SCM-OPS-LOCAL-R20-GUEST-UI-PARITY-20261227": "local-r20-web-clean",
    }.get(checkpoint_id)
    status_prefix = "R20_WEB_CLEAN_QA_" if checkpoint_id.endswith("R20-GUEST-UI-PARITY-20261227") else "R19_WEB_CLEAN_QA_"
    return (
        item.get("status") == "OWNER_INSTALLABLE_QA_ONLY_DISTRIBUTED"
        and item.get("source_approved") is True
        and item.get("owner_approval_for_release") is True
        and item.get("development_only") is False
        and source.get("source_approved_for_release_preparation") is True
        and expected_route is not None
        and clean_path.get("route") == expected_route
        and clean_path.get("owner_authorized_scope") == "QA_ONLY_NOT_INSTALL"
        and str(clean_path.get("status", "")).startswith(status_prefix)
        and approval.get("status") == "APPROVED_FOR_RELEASE_PREPARATION"
        and approval.get("checkpoint") == checkpoint_id
        and approval.get("source_git_tree_sha") == source.get("git_tree_sha")
        and approval.get("source_archive_sha256") == source.get("zip_sha256")
        and approval.get("production_authorized") is False
        and approval.get("installation_authorized") is False
        and owner.get("status") == "PASS_OWNER_CONTROLLED_LOCAL_UPDATE"
        and owner.get("native_acceptance") == "PASS"
        and owner.get("owner_installable") is True
        and owner.get("distribution_authorized") is True
        and owner.get("production_authorized") is False
        and owner.get("live_cafe_installation") is False
        and owner.get("field_install_verified") is False
        and isinstance(owner.get("package_sha256"), str)
        and len(owner["package_sha256"]) == 64
        and all(ch in HEX for ch in owner["package_sha256"])
    )


def load_register(path: pathlib.Path, checkpoint: str, component: str, purpose: str = "source") -> dict:
    reg = json.loads(path.read_text(encoding="utf-8"))
    if reg.get("format") != "sokna-release-source-register-v1":
        raise ValueError("SOURCE_REGISTER_FORMAT_INVALID")
    if purpose not in ("source", "local-clean-qa"):
        raise ValueError("SOURCE_EXPORT_PURPOSE_INVALID")
    item = reg.get("checkpoints", {}).get(checkpoint)
    if not isinstance(item, dict):
        raise ValueError("SOURCE_CHECKPOINT_NOT_VERIFIED_SOURCE_ONLY")
    source = item.get("sources", {}).get(component)
    if not isinstance(source, dict):
        raise ValueError("SOURCE_COMPONENT_NOT_REGISTERED")
    source_only = item.get("status") == "SOURCE_ONLY_NOT_INSTALLABLE"
    clean_qa = purpose == "local-clean-qa" and component == "local" and approved_local_clean_qa(checkpoint, item, source)
    if not (source_only or clean_qa):
        raise ValueError("SOURCE_CHECKPOINT_NOT_VERIFIED_SOURCE_ONLY")
    for field in ("zip_sha256", "source_tree_sha256"):
        v = source.get(field, "")
        if len(str(v)) != 64 or any(c not in HEX for c in str(v)):
            raise ValueError("SOURCE_REGISTER_HASH_INVALID")
    if not isinstance(source.get("file_count"), int) or source["file_count"] <= 0:
        raise ValueError("SOURCE_REGISTER_COUNT_INVALID")
    return source


def source_tree(file_hashes: dict[str, tuple[str, int]]) -> str:
    # This is the already-used R233 source_tree() contract, distinct from the
    # installer's managed-tree SHA (which uses pathname + NUL).
    return sha("".join(path + ":" + file_hash + "\n"
                       for path, (file_hash, _size) in sorted(file_hashes.items())).encode())


def inspect(path: pathlib.Path, checkpoint: str, component: str, register: pathlib.Path,
            candidate: pathlib.Path | None = None, route: str | None = None, purpose: str = "source") -> dict:
    result = {
        "format": "sokna-source-admission-result-v1",
        "checkpoint": checkpoint, "component": component,
        "file": path.name, "sha256": "", "source_integrity": "FAIL",
        "source_only": True, "release_authorized": False,
        "errors": [], "release_blockers": [], "not_proven": [],
    }
    try:
        pin = load_register(register, checkpoint, component, purpose=purpose)
        data = path.read_bytes()
        result["sha256"] = sha(data)
        if result["sha256"] != pin["zip_sha256"]:
            issue(result, "SOURCE_ZIP_SHA256_NOT_PINNED")
        with zipfile.ZipFile(io.BytesIO(data)) as z:
            files = hashes(z, result)
            result["file_count"] = len(files)
            result["source_tree_sha256"] = source_tree(files)
            if len(files) != pin["file_count"]:
                issue(result, "SOURCE_FILE_COUNT_DRIFT")
            if result["source_tree_sha256"] != pin["source_tree_sha256"]:
                issue(result, "SOURCE_TREE_SHA256_DRIFT")
            old_version = z.read("VERSION.txt").decode("utf-8").strip() if "VERSION.txt" in files else ""
            result["original_version"] = old_version
            if old_version != pin.get("original_version"):
                issue(result, "SOURCE_ORIGINAL_VERSION_CHANGED")
            migration_count = len([n for n in files if n.startswith("database/migrations/") and n.endswith(".sql")])
            result["migration_count"] = migration_count
            if migration_count != pin.get("migration_count"):
                issue(result, "SOURCE_MIGRATION_COUNT_DRIFT")
            if any(n in files for n in ("config.php", "install.lock")):
                issue(result, "SOURCE_CONTAINS_MUTABLE_INSTALL_STATE")
            if component == "local":
                name = "resources/local-managed-files-v1.json"
                if name not in files:
                    result["release_blockers"].append("LOCAL_MANAGED_FILE_INVENTORY_MISSING")
                else:
                    inventory = json.loads(z.read(name)).get("files", [])
                    missing = sorted(set(files).difference(inventory))
                    extras = sorted(set(inventory).difference(files))
                    result["inventory_missing"] = missing
                    result["inventory_extras"] = extras
                    if (len(inventory) != len(set(inventory)) or missing or extras):
                        result["release_blockers"].append("LOCAL_MAINTENANCE_TARGET_INVENTORY_INCOMPLETE")
            elif component == "public":
                name = "src/Update/emergency-owner-v1.json"
                if name in files:
                    meta = json.loads(z.read(name))
                    if meta.get("release_version") != old_version:
                        result["release_blockers"].append("PUBLIC_RELEASE_OWNER_VERSION_STAMP_REQUIRED")
                else:
                    result["release_blockers"].append("PUBLIC_RELEASE_OWNER_METADATA_ABSENT")
            else:
                issue(result, "SOURCE_COMPONENT_UNKNOWN")
            if candidate is not None:
                if not route:
                    issue(result, "CANDIDATE_ROUTE_REQUIRED")
                else:
                    result["candidate_comparison"] = compare_candidate(z, files, candidate, component, route, result, pin, register)
        result["source_integrity"] = "PASS" if not result["errors"] else "FAIL"
    except (OSError, ValueError, KeyError, TypeError, AttributeError, RuntimeError, zipfile.BadZipFile, json.JSONDecodeError) as exc:
        issue(result, "SOURCE_INSPECTION_ERROR_" + type(exc).__name__ + ":" + str(exc))
    result["errors"].sort()
    result["release_blockers"].sort()
    result["not_proven"] = [
        "SOURCE_SNAPSHOT_IS_NOT_INSTALLABLE",
        "RELEASE_VERSION_AND_PACKAGE_QA_REQUIRED",
        "INSTALLED_HOST_OR_WINDOWS_QUALIFICATION_NOT_RUN",
    ]
    result["release_authorized"] = False
    return result


def pinned_public_metadata(candidate, outer, actual, source_files, path, version, route, pin, result):
    """Recognize only reviewed, exact QA package metadata; never grant release authority.

    No general metadata exemption: source ZIP, candidate ZIP, version, named
    generated/restamped file bytes and current official layout checks must agree.
    Any unregistered candidate continues through the original strict comparison.
    """
    contracts = (pin or {}).get("qa_candidate_metadata")
    if contracts is None:
        return set(), set()
    if not isinstance(contracts, dict) or route not in contracts:
        issue(result, "PUBLIC_QA_METADATA_CONTRACT_MISSING")
        return set(), set()
    c = contracts[route]
    allowed = {"resources/SHARED_STAFF_UI_MANIFEST.json", "resources/build-provenance.json",
               "resources/release-identity-v1.json"}
    generated = {"tools/clean-install-identity-v1.json"} if route == "public-root-clean" else set()
    if (not isinstance(c, dict) or set(c) != {"package_sha256", "version", "restamped", "generated"}
        or c["package_sha256"] != sha(path.read_bytes()) or c["version"] != version
        or not isinstance(c["restamped"], dict) or set(c["restamped"]) != allowed
        or not isinstance(c["generated"], dict) or set(c["generated"]) != generated
        or not allowed.issubset(source_files) or generated.intersection(source_files)):
        issue(result, "PUBLIC_QA_METADATA_CONTRACT_MISMATCH")
        return set(), set()
    for name, digest in {**c["restamped"], **c["generated"]}.items():
        if (not isinstance(digest, str) or len(digest) != 64 or any(ch not in HEX for ch in digest)
            or actual.get(name, (None, 0))[0] != digest):
            issue(result, "PUBLIC_QA_METADATA_FILE_PIN_MISMATCH")
            return set(), set()
    # Reuse the current official layout/ownership/tree checks rather than
    # accepting a generated identity or protected file purely by filename.
    prior_errors = len(result["errors"])
    if route == "public-root-clean":
        check_public_root_clean(candidate, outer, result)
    else:
        check_public_update(candidate, outer, result)
    if len(result["errors"]) != prior_errors:
        return set(), set()
    result["exact_qa_candidate_metadata_verified"] = True
    result["qa_candidate_package_sha256"] = c["package_sha256"]
    return allowed, generated


def registered_local_restamp(c, pin, version, source_files, actual, actual_data, register):
    """Verify only the existing registered builder's deterministic metadata transformation."""
    shared = "resources/SHARED_STAFF_UI_MANIFEST.json"
    allowed = {"VERSION.txt", shared}
    spec = c["shared_manifest_input"]
    if (register is None or c["source_pins_sha256"] != pin["zip_sha256"]
        or set(c["restamped"]) != allowed or not isinstance(spec, dict)
        or set(spec) != {"file", "sha256"}):
        return None
    path = pathlib.PurePosixPath(spec["file"])
    if (len(path.parts) != 2 or path.parts[0] != "inputs" or path.suffix != ".json"
        or not path.name or path.name in (".", "..")):
        return None
    input_path = register.parent / path
    if input_path.is_symlink() or not input_path.resolve().is_relative_to(register.parent.resolve()):
        return None
    raw = input_path.read_bytes()
    if sha(raw) != spec["sha256"]:
        return None
    sm = json.loads(raw)
    if (sm.get("schema") != 2 or sm.get("contract") != "shared-staff-ui-v2"
        or sm.get("runtime_dependency_on_local_assets") is not False
        or sm.get("artifact_sha256_algorithm") != "shared-local-path-sha256-ledger-v2"):
        return None
    rows, exceptions = sm["files"], sm["host_exceptions"]
    if not rows or len({r["local_path"] for r in rows + exceptions}) != len(rows + exceptions):
        return None
    if any(source_files.get(r["local_path"]) != (r["sha256"], r["size"]) for r in rows):
        return None
    if any(source_files.get(r["local_path"]) != (r["local_sha256"], r["local_size_bytes"]) for r in exceptions):
        return None
    ledger = sha("".join(r["local_path"] + "\0" + r["sha256"] + "\n"
                         for r in sorted(rows, key=lambda x: x["local_path"])).encode())
    if ledger != sm["artifact_sha256"]:
        return None
    sm["local_version"] = version
    expected = {shared: (json.dumps(sm, ensure_ascii=False, sort_keys=True, indent=2) + "\n").encode(),
                "VERSION.txt": (version + "\n").encode()}
    if any(n not in source_files or actual_data.get(n) != b or c["restamped"].get(n) != sha(b)
           for n, b in expected.items()):
        return None
    return allowed


def pinned_local_metadata(candidate, outer, actual, actual_data, source_files, path, version, route, pin, result, register=None):
    """Only a registered, quarantined Local candidate may supply generated Web metadata.

    This is exact source-to-QA byte comparison, not release or install qualification.
    The recovered source is already QA-stamped; final release stamping stays required.
    """
    contracts = (pin or {}).get("qa_candidate_metadata")
    if contracts is None:
        return set()
    generated = {"resources/build-provenance.json", "resources/release-identity-v1.json"}
    if not isinstance(contracts, dict) or set(contracts) != {"local-maintenance-update"} or route not in contracts:
        issue(result, "LOCAL_QA_METADATA_CONTRACT_MISSING")
        return set()
    c = contracts[route]
    fields = {"package_sha256", "web_sha256", "version", "source_pins_sha256", "generated"}
    if (not isinstance(c, dict) or set(c) not in (fields, fields | {"restamped", "shared_manifest_input"})
        or c["package_sha256"] != sha(path.read_bytes()) or c["version"] != version
        or c["web_sha256"] != outer.get("artifacts/local/web.zip", (None, 0))[0]
        or not isinstance(c["source_pins_sha256"], str) or len(c["source_pins_sha256"]) != 64
        or any(ch not in HEX for ch in c["source_pins_sha256"])
        or not isinstance(c["generated"], dict) or set(c["generated"]) != generated
        or generated.intersection(source_files) or set(actual) != set(source_files) | generated):
        issue(result, "LOCAL_QA_METADATA_CONTRACT_MISMATCH")
        return set()
    for name, digest in c["generated"].items():
        if (not isinstance(digest, str) or len(digest) != 64 or any(ch not in HEX for ch in digest)
            or actual.get(name, (None, 0))[0] != digest):
            issue(result, "LOCAL_QA_METADATA_FILE_PIN_MISMATCH")
            return set()
    # Already-stamped historical profile remains exact. A registered-builder
    # profile must prove its two deterministic restamps from the pinned input.
    restamped = set()
    if "restamped" in c:
        if not isinstance(c["restamped"], dict):
            issue(result, "LOCAL_QA_REGISTERED_RESTAMP_MISMATCH")
            return set()
        restamped = registered_local_restamp(c, pin, version, source_files, actual, actual_data, register)
        if restamped is None:
            issue(result, "LOCAL_QA_REGISTERED_RESTAMP_MISMATCH")
            return set()
    if any(actual[n] != source_files[n] for n in source_files if n not in restamped):
        issue(result, "LOCAL_QA_CANONICAL_SOURCE_BYTE_DRIFT")
        return set()
    m = json.loads(candidate.read("release-set.json"))
    provenance = json.loads(actual_data["resources/build-provenance.json"])
    if (m.get("status") != "QA_ONLY_NOT_INSTALL" or m.get("for_install") is not False
        or m.get("production_pass") is not False or m.get("signature", "missing") is not None
        or provenance.get("consolidated_source_sha256") != c["source_pins_sha256"]):
        issue(result, "LOCAL_QA_METADATA_QUARANTINE_OR_SOURCE_PIN_MISMATCH")
        return set()
    # Reuse both official archive and Web identity checks without changing them.
    check = {"errors": [], "not_proven": []}
    check_local_release(candidate, outer, check)
    with zipfile.ZipFile(io.BytesIO(candidate.read("artifacts/local/web.zip"))) as inner:
        check_local_web_tree(inner, actual, check)
    if check["errors"]:
        for error in check["errors"]:
            issue(result, error)
        return set()
    result["exact_qa_candidate_metadata_verified"] = True
    result["qa_candidate_package_sha256"] = c["package_sha256"]
    result["qa_candidate_web_sha256"] = c["web_sha256"]
    result["qa_generated_metadata_paths"] = sorted(generated)
    if restamped:
        result["qa_registered_restamp_paths"] = sorted(restamped)
    return generated | restamped


def compare_candidate(z, source_files: dict, path: pathlib.Path, component: str,
                      route: str, result: dict, pin: dict | None = None, register: pathlib.Path | None = None) -> dict:
    valid = {
        "local": ("local-legacy-update", "local-maintenance-update"),
        "public": ("public-update", "public-root-clean"),
    }
    if route not in valid[component]:
        issue(result, "CANDIDATE_ROUTE_WRONG_COMPONENT")
        return {}
    with zipfile.ZipFile(path) as candidate:
        outer = hashes(candidate, result)
        if route == "local-maintenance-update":
            if set(outer) != {"release-set.json", "artifacts/local/web.zip"}:
                issue(result, "CANDIDATE_MAINTENANCE_RELEASE_SET_REQUIRED")
                return {}
            with zipfile.ZipFile(io.BytesIO(candidate.read("artifacts/local/web.zip"))) as inner:
                actual = hashes(inner, result)
                version = inner.read("VERSION.txt").decode().strip()
                actual_data = {n: inner.read(n) for n in actual}
        elif route in ("local-legacy-update", "public-update"):
            if "manifest.json" not in outer:
                issue(result, "CANDIDATE_COMPONENT_MANIFEST_MISSING")
                return {}
            m = json.loads(candidate.read("manifest.json"))
            if m.get("component") != ("local" if component == "local" else "public-edge"):
                issue(result, "CANDIDATE_COMPONENT_IDENTITY_MISMATCH")
            actual = {n[8:]: v for n, v in outer.items() if n.startswith("payload/")}
            version = m.get("version")
            actual_data = {n: candidate.read("payload/" + n) for n in actual}
        else:
            # Canonical R233 Public root clean is intentionally flat and has no
            # generated manifest; not the same format as public deploy package v1.
            actual = outer
            version = candidate.read("VERSION.txt").decode().strip()
            actual_data = {n: candidate.read(n) for n in actual}
        if "VERSION.txt" not in actual or not version:
            issue(result, "CANDIDATE_TARGET_VERSION_MISSING")
        if actual_data.get("VERSION.txt", b"").decode("utf-8").strip() != version:
            issue(result, "CANDIDATE_TARGET_VERSION_MISMATCH")
        old_version = z.read("VERSION.txt").decode("utf-8").strip()
        if version == old_version:
            result["release_blockers"].append("CANDIDATE_OLD_SOURCE_VERSION_NOT_STAMPED")
        expected = set(source_files)
        if route == "public-update":
            excluded = {"config.php", "install.lock", "README.md", "manifest.json",
                        "emergency.php", "resources/update-trust-v1.json"}
            expected = {n for n in expected if n not in excluded and not n.startswith(
                ("src/Emergency/", "storage/", "tools/", "Q3_P1_"))}
        exact_metadata, exact_generated = set(), set()
        if component == "public":
            exact_metadata, exact_generated = pinned_public_metadata(
                candidate, outer, actual, source_files, path, version, route, pin, result)
            expected.update(exact_generated)
        local_contract = component == "local" and (pin or {}).get("qa_candidate_metadata") is not None
        if local_contract:
            exact_generated = pinned_local_metadata(
                candidate, outer, actual, actual_data, source_files, path, version, route, pin, result, register)
            expected.update(exact_generated)
        if route == "local-maintenance-update":
            # Different managed-file owners are possible. An explicit inventory
            # is authoritative; never expect all source-only tools in a slot.
            inv = "resources/local-managed-files-v1.json"
            if inv not in actual_data:
                issue(result, "MAINTENANCE_CANDIDATE_INVENTORY_MISSING")
            else:
                rows = json.loads(actual_data[inv]).get("files", [])
                if set(rows) != set(actual) or len(rows) != len(set(rows)):
                    issue(result, "MAINTENANCE_CANDIDATE_INVENTORY_MISMATCH")
            if not set(actual).issubset(expected):
                issue(result, "MAINTENANCE_CANDIDATE_UNKNOWN_FILES")
            if (not local_contract or exact_generated) and not any(k in result["errors"] for k in (
                "MAINTENANCE_CANDIDATE_INVENTORY_MISSING",
                "MAINTENANCE_CANDIDATE_INVENTORY_MISMATCH",
                "MAINTENANCE_CANDIDATE_UNKNOWN_FILES")):
                result["release_blockers"] = [x for x in result["release_blockers"]
                    if x != "LOCAL_MAINTENANCE_TARGET_INVENTORY_INCOMPLETE"]
        elif set(actual) != expected:
            issue(result, "CANDIDATE_SOURCE_FILE_SET_MISMATCH")
        # Every shared executable/asset/SQL must preserve exact source bytes.
        # Only target release metadata is allowed to change; no guessed merge.
        exceptions = {"VERSION.txt"} | exact_metadata | (exact_generated if component == "local" else set())
        if component == "public":
            exceptions.add("src/Update/emergency-owner-v1.json")
            owner = "src/Update/emergency-owner-v1.json"
            code = "src/Update/EmergencyOwnerCandidate.php"
            if owner not in actual_data or code not in actual_data:
                issue(result, "CANDIDATE_PUBLIC_OWNER_METADATA_OR_CODE_MISSING")
            else:
                meta = json.loads(actual_data[owner])
                if (not isinstance(meta, dict) or meta.get("release_version") != version
                    or meta.get("sha256") != sha(actual_data[code])):
                    issue(result, "CANDIDATE_PUBLIC_OWNER_RELEASE_IDENTITY_STALE")
                else:
                    result["release_blockers"] = [x for x in result["release_blockers"]
                        if x != "PUBLIC_RELEASE_OWNER_VERSION_STAMP_REQUIRED"]
        if route == "local-maintenance-update":
            exceptions.update((
                "resources/local-managed-files-v1.json",
                "resources/build-provenance.json",
                "resources/release-identity-v1.json",
            ))
        changed = [n for n in set(actual) & set(source_files)
                   if n not in exceptions and actual[n][0] != source_files[n][0]]
        if changed:
            issue(result, "SOURCE_TO_CANDIDATE_FUNCTIONAL_BYTE_DRIFT")
        return {
            "route": route,
            "target_version": version,
            "source_files": len(source_files),
            "candidate_files": len(actual),
            "functional_drift_count": len(changed),
            "functional_drift_sample": sorted(changed)[:15],
        }


def main() -> int:
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("--source", type=pathlib.Path, required=True)
    p.add_argument("--checkpoint", required=True)
    p.add_argument("--component", choices=("local", "public"), required=True)
    p.add_argument("--register", type=pathlib.Path, default=pathlib.Path(__file__).with_name("source-register.json"))
    p.add_argument("--candidate", type=pathlib.Path)
    p.add_argument("--route", choices=("local-legacy-update", "local-maintenance-update",
                                        "public-update", "public-root-clean"))
    p.add_argument("--report", type=pathlib.Path)
    p.add_argument("--require-output-ready", action="store_true",
                   help="Require source + candidate format/metadata continuity; does NOT qualify real install.")
    p.add_argument("--purpose", choices=("source", "local-clean-qa"), default="source")
    a = p.parse_args()
    result = inspect(a.source, a.checkpoint, a.component, a.register, a.candidate, a.route, a.purpose)
    text = json.dumps(result, ensure_ascii=False, sort_keys=True, indent=2)
    print(text)
    if a.report:
        a.report.parent.mkdir(parents=True, exist_ok=True)
        a.report.write_text(text + "\n", encoding="utf-8")
    if result["source_integrity"] != "PASS":
        return 2
    if a.require_output_ready and (a.candidate is None or result["release_blockers"]):
        return 3
    return 0


if __name__ == "__main__":
    sys.exit(main())
