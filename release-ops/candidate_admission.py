#!/usr/bin/env python3
"""One read-only candidate contract for all builders; fail closed, never deploy.

Use the precise Actions artifact selected by a version-controlled contract, or
locally inspect an explicitly pinned Workspace producer contract. Workspace
construction and Actions transport are distinct. Passing is only EXACT-BYTES QA,
never operational release authorization or installed-host acceptance.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import pathlib
import re
import sys
import zipfile

from audit import audit
from trace_external_public_candidate import trace

HEX = re.compile(r"^[a-f0-9]{64}$")
NAME = re.compile(r"^[A-Za-z0-9_.-]{1,200}$")
RUN_ID = re.compile(r"^[1-9][0-9]{0,18}$")
KINDS = {
    "public": {"public-update", "public-clean"},
    "local": {"local-update", "local-legacy-update", "local-clean"},
}


def workspace_origin(spec, raw, expected_sha, contract, artifacts,
                     run_id, artifact_name, factory_run_id, transport_artifact_id):
    """Explicit, separately pinned Workspace provenance; no inferred Actions IDs."""
    def need(ok, reason):
        if not ok:
            raise ValueError(reason)
    need(isinstance(expected_sha, str) and HEX.fullmatch(expected_sha)
         and hashlib.sha256(raw).hexdigest() == expected_sha,
         "WORKSPACE_CONTRACT_SHA_REQUIRED_OR_MISMATCH")
    need(contract.is_file() and not contract.is_symlink()
         and not contract.resolve().is_relative_to(artifacts.resolve()),
         "WORKSPACE_CONTRACT_MUST_BE_EXTERNAL_PINNED_FILE")
    p = spec["producer"]
    need(spec.get("schema") == "sokna-candidate-contract-v1"
         and spec.get("component") == "local"
         and set(p) == {"kind", "run_id", "artifact", "build_commit", "library_file_id",
                        "build_receipt_sha256"}
         and p["kind"] == "workspace" and p["run_id"] is None and p["artifact"] is None
         and re.fullmatch(r"[0-9a-f]{40}", p["build_commit"])
         and re.fullmatch(r"libfile_[0-9a-f]{32}", p["library_file_id"])
         and HEX.fullmatch(p["build_receipt_sha256"]), "WORKSPACE_PRODUCER_IDENTITY")
    need(spec.get("source_authority", {}).get("source_approved_for_release") is False,
         "WORKSPACE_SOURCE_APPROVAL_MUST_REMAIN_UNPROVEN")
    t = spec.get("transport")
    if t is None:
        need(not any((run_id, artifact_name, factory_run_id)) and transport_artifact_id is None,
             "WORKSPACE_NO_ACTIONS_IDS_WITHOUT_TRANSPORT")
    else:
        need(isinstance(t, dict) and set(t) == {"run_id", "artifact", "artifact_id"}
             and type(t["run_id"]) is int and type(t["artifact_id"]) is int
             and RUN_ID.fullmatch(str(t["artifact_id"])) and RUN_ID.fullmatch(run_id)
             and RUN_ID.fullmatch(factory_run_id) and NAME.fullmatch(artifact_name)
             and t["run_id"] == int(run_id) and t["artifact"] == artifact_name
             and type(transport_artifact_id) is int and t["artifact_id"] == transport_artifact_id,
             "WORKSPACE_TRANSPORT_IDENTITY_MISMATCH")
    return p, t


def verify_workspace_build(spec, artifacts, packages, supporting, inspections):
    """Tie immutable original builder and evidence index to the shared audit."""
    def need(ok, reason):
        if not ok:
            raise ValueError(reason)
    p = spec["producer"]
    pins = {row["file"]: row["sha256"] for row in supporting}
    need(len(packages) == len(inspections) == 1 and packages[0]["kind"] == "local-update",
         "WORKSPACE_LOCAL_UPDATE_SINGLE_PACKAGE_REQUIRED")
    need(pins.get("factory-build-receipt.json") == p["build_receipt_sha256"]
         and "evidence-index.json" in pins, "WORKSPACE_BUILDER_EVIDENCE_REQUIRED")
    b = json.loads((artifacts / "factory-build-receipt.json").read_bytes())
    e = json.loads((artifacts / "evidence-index.json").read_bytes())
    row, a = packages[0], inspections[0]
    with zipfile.ZipFile(artifacts / row["file"]) as z:
        m = json.loads(z.read("release-set.json"))
    need(m["for_install"] is False and m["production_pass"] is False
         and m["status"] == "QA_ONLY_NOT_INSTALL" and m["signature"] is None,
         "WORKSPACE_QUARANTINE_REQUIRED")
    source = spec["source_authority"]
    d = a["declared_update_contract"]
    need(b["status"] == "REGISTERED_SOURCE_LOCAL_UPDATE_QA_ONLY"
         and b["production_authorized"] is False and b["operator_authorized"] is False
         and b["native_acceptance"] == "NOT_RUN"
         and b["exact_maintenance_pair_qualification"] == "NOT_RUN"
         and b["checkpoint"] == source["approved_checkpoint"]
         and b["source_sha256"] == source["source_sha256"]
         and b["update_file"] == row["file"] and b["update_sha256"] == row["sha256"]
         and b["version"] == row["version"] and b["target"] == d["target_identity"]
         and b["web_sha256"] == d["local_web_sha256"]
         and b["migrations"] == d["payload_sql_file_count"]
         and b["requirements"] == d["declared_component_minimums"]
         and [{k: x["identity"][k] for k in y} for x, y in
              zip(b["origins"], d["declared_baseline_identities"])] == d["declared_baseline_identities"]
         and len(b["origins"]) == len(d["declared_baseline_identities"]),
         "WORKSPACE_BUILDER_RECEIPT_MISMATCH")
    need(e["scope"] == "QA_BUILD_EVIDENCE_ONLY_NOT_INSTALLABLE"
         and e["head"] == p["build_commit"] and e["package_sha256"] == row["sha256"]
         and e["source_sha256"] == source["source_sha256"]
         and e["factory_used"] == "NO_WORKSPACE_OFFICIAL_BUILDER_ONLY"
         and e["factory_workflow_executed"] is False and e["production_authorized"] is False
         and e["files"]["factory-build-receipt.json"] == p["build_receipt_sha256"]
         and all(e["files"].get(n) == h for n, h in pins.items() if n != "evidence-index.json"),
         "WORKSPACE_EVIDENCE_INDEX_MISMATCH")


def inspect(contract: pathlib.Path, artifacts: pathlib.Path, run_id: str,
            artifact_name: str, factory_run_id: str, *, workspace_contract_sha256=None,
            transport_artifact_id=None) -> dict:
    result = {
        "schema": "sokna-unified-factory-candidate-receipt-v1",
        "profile": None,
        "component": None,
        "producer_run_id": run_id,
        "producer_artifact": artifact_name,
        "factory_gate_run_id": factory_run_id,
        "factory_gate_used": bool(factory_run_id),
        "built_inside_factory": bool(run_id and run_id == factory_run_id),
        "factory_validated_exact_bytes": False,
        "candidate_zip_sha256": [],
        "package_inputs": [],
        "supporting_file_sha256": [],
        "database_migration_path": "NOT_PROVEN",
        "source_approved": False,
        "field_host_backup_restore": "NOT_RUN",
        "field_host_activation": "NOT_RUN",
        "operator_release_authorized": False,
        "production_authorized": False,
        "status": "BLOCKED_INCOMPLETE_OR_INVALID_PROOF",
        "errors": [],
        "not_proven": [],
    }
    errors = result["errors"]
    try:
        raw = contract.read_bytes()
        spec = json.loads(raw)
        if not isinstance(spec, dict):
            raise ValueError("CONTRACT_MUST_BE_OBJECT")
        workspace = (spec.get("producer") or {}).get("kind") == "workspace"
        claimed_run_id = (spec.get("producer") or {}).get("run_id")
        if workspace:
            result.update(producer_run_id=None, producer_artifact=None,
                          factory_gate_run_id=None, factory_gate_used=False,
                          built_inside_factory=False, workspace_gate_validated_exact_bytes=False)
            producer, transport = workspace_origin(spec, raw, workspace_contract_sha256,
                                                    contract, artifacts, run_id, artifact_name, factory_run_id,
                                                    transport_artifact_id)
            result.update(producer_kind="workspace", workspace_origin=producer,
                          workspace_contract_sha256=workspace_contract_sha256,
                          transport_run_id=run_id or None, transport_artifact=artifact_name or None,
                          transport_artifact_id=transport["artifact_id"] if transport else None,
                          factory_gate_run_id=factory_run_id or None, factory_gate_used=bool(transport))
        else:
            if workspace_contract_sha256 is not None or transport_artifact_id is not None or spec.get("transport") is not None:
                raise ValueError("WORKSPACE_PROVENANCE_WITHOUT_WORKSPACE_PRODUCER")
            if not RUN_ID.fullmatch(run_id) or not RUN_ID.fullmatch(factory_run_id):
                raise ValueError("REAL_GITHUB_RUN_IDS_REQUIRED")
            if not NAME.fullmatch(artifact_name):
                raise ValueError("ARTIFACT_NAME_INVALID")
            if (claimed_run_id != int(run_id) and not (
                    claimed_run_id == "same_run" and run_id == factory_run_id)):
                raise ValueError("PRODUCER_RUN_ID_NOT_PINNED_BY_CONTRACT")
            if spec["producer"].get("artifact") != artifact_name:
                raise ValueError("ARTIFACT_NAME_NOT_PINNED_BY_CONTRACT")
        if spec.get("production_authorized") is not False:
            raise ValueError("UNSUPPORTED_PRODUCTION_AUTHORIZATION")
        if not artifacts.is_dir():
            raise ValueError("ACTUAL_ACTIONS_ARTIFACT_DIRECTORY_REQUIRED")
        if spec.get("schema") == "sokna-candidate-provenance-v1":
            if spec.get("family") != "SOKNA-R268-PUBLIC-EMERGENCY-HOST-CANDIDATE":
                raise ValueError("UNREGISTERED_LEGACY_EMERGENCY_EXCEPTION")
            result["profile"] = "legacy-public-r265-r266"
            result["component"] = "public"
            checked = trace(contract, artifacts)
            if checked["errors"] or not checked["report_status"].startswith("EXTERNAL_QA_BYTES_VERIFIED"):
                raise ValueError("LEGACY_PACKAGE_BYTES_OR_SCHEMA_INVALID:" +
                                 ",".join(checked["errors"])[:180])
            if (len(checked["steps"]) != 2 or
                [x["migrations"] for x in checked["steps"]] != [8, 11]):
                raise ValueError("LEGACY_8_TO_11_MIGRATION_SEQUENCE_INVALID")
            result["candidate_zip_sha256"] = [x["sha256"] for x in checked["steps"]]
            result["database_migration_path"] = "ISOLATED_R268_EMERGENCY_8_TO_11_QA_ONLY"
            result["source_approved"] = False
            result["not_proven"].extend([
                "CURRENT_APPROVED_WORKSPACE_AND_REG003_SOURCE",
                "REAL_HOST_BACKUP_RESTORE",
                "ACTUAL_INSTALLED_LEGACY_EMERGENCY_CAPABILITY_READBACK",
                "POST_ACTIVATION_PUBLIC_HEALTH_AND_SYNC",
            ])
        elif spec.get("schema") == "sokna-candidate-contract-v1":
            result["profile"] = "generic-static-v1"
            component = spec.get("component")
            result["component"] = component
            if component not in KINDS:
                raise ValueError("COMPONENT_NOT_SUPPORTED")
            packs = spec.get("packages")
            if not isinstance(packs, list) or not (1 <= len(packs) <= 8):
                raise ValueError("ONE_TO_EIGHT_CANDIDATE_PACKAGES_REQUIRED")
            if (spec.get("source_authority") or {}).get("approved_checkpoint") in (None, ""):
                raise ValueError("SOURCE_APPROVAL_CHECKPOINT_REQUIRED")
            source_sha = (spec.get("source_authority") or {}).get("source_sha256", "")
            if not isinstance(source_sha, str) or not HEX.fullmatch(source_sha):
                raise ValueError("SOURCE_SHA256_REQUIRED")
            if any((x.get("component") != component or
                    x.get("kind") not in KINDS[component] or
                    not NAME.fullmatch(x.get("file", "")) or
                    not HEX.fullmatch(x.get("sha256", "")) or
                    not x.get("version")) for x in packs if isinstance(x, dict)) or \
               any(not isinstance(x, dict) for x in packs):
                raise ValueError("INVALID_PACKAGE_LINE")
            supporting = spec.get("supporting_files", [])
            if (not isinstance(supporting, list) or len(supporting) > 20
                or any(not isinstance(x, dict) or not NAME.fullmatch(x.get("file", ""))
                       or not x["file"].endswith((".json", ".md", ".txt"))
                       or not HEX.fullmatch(x.get("sha256", "")) for x in supporting)):
                raise ValueError("SUPPORTING_FILES_MUST_BE_SHA_PINNED_SMALL_TEXT_ONLY")
            registered_names = [x["file"] for x in packs] + [x["file"] for x in supporting]
            if len(set(registered_names)) != len(registered_names):
                raise ValueError("DUPLICATE_REGISTERED_ARTIFACT_NAME")
            # For same-run producers, the generated SHA contract may travel
            # inside the exact Actions artifact AFTER the ZIP was built. It
            # is a producer assertion, not a signed source-approval proof.
            # The only extra file allowed is the exact one being validated.
            contract_inside = contract.resolve().is_relative_to(artifacts.resolve())
            expected_contract = contract.name if contract_inside else None
            if contract_inside and (contract.name != "candidate-contract.json"
                                    or run_id != factory_run_id
                                    or claimed_run_id != "same_run"):
                raise ValueError("UNTRUSTED_EMBEDDED_CONTRACT")
            files = sorted(p.name for p in artifacts.rglob("*") if p.is_file())
            if expected_contract:
                files.remove(expected_contract)
            if sorted(registered_names) != files:
                raise ValueError("ARTIFACT_CONTAINS_MISSING_OR_UNDECLARED_FILES")
            if len(set(files)) != len(files):
                raise ValueError("DUPLICATE_PACKAGE_FILENAMES")
            for row in supporting:
                p = artifacts / row["file"]
                if not p.is_file() or p.is_symlink() or p.stat().st_size > 1048576:
                    raise ValueError("SUPPORTING_FILE_NOT_SMALL_REGULAR_FILE")
                actual = hashlib.sha256(p.read_bytes()).hexdigest()
                if actual != row["sha256"]:
                    raise ValueError("SUPPORTING_FILE_SHA_MISMATCH:" + row["file"])
                result["supporting_file_sha256"].append(actual)
            inspections = []
            for row in packs:
                p = artifacts / row["file"]
                if workspace and (not p.is_file() or p.is_symlink()):
                    raise ValueError("WORKSPACE_PACKAGE_NOT_REGULAR_FILE")
                actual = hashlib.sha256(p.read_bytes()).hexdigest()
                if actual != row["sha256"]:
                    raise ValueError("EXACT_ZIP_SHA_MISMATCH:" + row["file"])
                inspection = audit(p, expected_kind=row["kind"],
                                   expected_sha=row["sha256"],
                                   registry=pathlib.Path(__file__).with_name("version-registry.json"))
                if inspection["static"] != "PASS" or inspection.get("version") != row["version"]:
                    raise ValueError("GENERIC_COMPONENT_STATIC_AUDIT_FAILED:" +
                                     ",".join(inspection["errors"])[:100])
                inspections.append(inspection)
                result["candidate_zip_sha256"].append(actual)
                result["package_inputs"].append({
                    "file": row["file"], "sha256": actual, "kind": inspection["kind"],
                    "version": inspection["version"],
                    "declared_update_contract": inspection["declared_update_contract"],
                })
            if workspace:
                verify_workspace_build(spec, artifacts, packs, supporting, inspections)
                result["workspace_builder_evidence_matches"] = True
                if not transport:
                    result["not_proven"].append("ACTUAL_ACTIONS_TRANSPORT_AND_FACTORY_RUN_NOT_RUN")
            result["not_proven"].extend([
                "SOURCE_ZIP_BYTES_AND_ACCEPTED_FIX_MATRIX_NEED_SEPARATE_INTAKE",
                "ACTUAL_BASELINE_COMPATIBILITY_AND_DB_FORWARD_NEED_OWNER_QA",
                "WINDOWS_OR_PUBLIC_HOST_INSTALL_AND_RESTORE_NEED_FIELD_EVIDENCE",
            ])
            result["database_migration_path"] = "NOT_PROVEN_BY_STATIC_AUDIT"
        else:
            raise ValueError("UNSUPPORTED_CONTRACT_SCHEMA")
        if workspace and not transport:
            result["workspace_gate_validated_exact_bytes"] = True
            result["status"] = "QA_WORKSPACE_EXACT_BYTES_PASS_TRANSPORT_AND_HOST_BLOCKED"
        else:
            result["factory_validated_exact_bytes"] = True
            result["status"] = "QA_EXACT_BYTES_PASS_FIELD_AND_SOURCE_APPROVAL_BLOCKED"
    except (OSError, TypeError, KeyError, ValueError, AttributeError, zipfile.BadZipFile, json.JSONDecodeError) as exc:
        errors.append(type(exc).__name__ + ":" + str(exc)[:240])
    return result


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--contract", required=True, type=pathlib.Path)
    ap.add_argument("--artifact-dir", required=True, type=pathlib.Path)
    ap.add_argument("--producer-run-id", default="", help="Actions artifact source run (transport run for Workspace origin)")
    ap.add_argument("--artifact-name", default="")
    ap.add_argument("--factory-run-id", default="")
    ap.add_argument("--workspace-contract-sha256")
    ap.add_argument("--transport-artifact-id", type=int)
    ap.add_argument("--report", required=True, type=pathlib.Path)
    args = ap.parse_args()
    report = inspect(args.contract, args.artifact_dir, args.producer_run_id,
                     args.artifact_name, args.factory_run_id,
                     workspace_contract_sha256=args.workspace_contract_sha256,
                     transport_artifact_id=args.transport_artifact_id)
    args.report.parent.mkdir(parents=True, exist_ok=True)
    args.report.write_text(json.dumps(report, indent=2, ensure_ascii=False, sort_keys=True) + "\n")
    print(json.dumps(report, indent=2, ensure_ascii=False, sort_keys=True))
    return 0 if (report["factory_validated_exact_bytes"] or report.get("workspace_gate_validated_exact_bytes")) and not report["errors"] else 2


if __name__ == "__main__":
    sys.exit(main())
