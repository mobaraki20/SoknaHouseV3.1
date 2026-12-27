#!/usr/bin/env python3
"""Finalize an already successful Local native canary without rerunning it.

The native receipt set is immutable input. This step only verifies it, binds the
same-run owner package hash, and emits delivery receipts; it never installs to
the live cafe or changes business data.
"""
from __future__ import annotations

import argparse
import hashlib
import json
from pathlib import Path
import shutil
import zipfile


def read_json(path: Path) -> dict:
    return json.loads(path.read_text(encoding="utf-8-sig"))


def write_json(path: Path, value: dict) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(value, ensure_ascii=False, sort_keys=True, indent=2) + "\n", encoding="utf-8")


def sha(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def need(condition: bool, code: str) -> None:
    if not condition:
        raise ValueError(code)


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--exact-target", required=True, type=Path)
    ap.add_argument("--native-evidence", required=True, type=Path)
    ap.add_argument("--owner-delivery", required=True, type=Path)
    ap.add_argument("--native-run-id", required=True, type=int)
    ap.add_argument("--checkpoint", required=True)
    args = ap.parse_args()

    exact = args.exact_target.resolve()
    native = args.native_evidence.resolve() / "_temp"
    owner = args.owner_delivery.resolve()
    request = read_json(Path(__file__).with_name("factory-request.json"))
    build = read_json(exact / "factory-build-receipt.json")
    source_review = read_json(exact / "source-to-candidate.json")
    baseline_receipt = read_json(exact / "baseline-normalization-receipt.json")
    controlled = read_json(native / "r15c-controlled-package.json")
    matrix_path = native / "matrix-receipt.json"
    core_path = native / "r15c-activation-core-receipt.json"
    full_path = native / "r15c-activation-full-receipt.json"
    clone_path = native / "clone-migration-receipt.json"
    hist_path = native / "r15c-origin-evidence" / "historical-engine-reuse.json"
    qual_path = native / "r15c-origin-evidence" / "qualification-evidence.json"
    pin_path = native / "r15dqb-native-matrix-pin.json"

    matrix = read_json(matrix_path)
    core = read_json(core_path)
    full = read_json(full_path)
    clone = read_json(clone_path)
    historical = read_json(hist_path)
    qualification = read_json(qual_path)
    matrix_pin = read_json(pin_path)

    qa_file = exact / build["update_file"]
    baseline_file = exact / request["rehearsal"]["baseline_file"]
    source_archive = exact / "source-archive.zip"
    qa_sha = sha(qa_file)
    baseline_sha = sha(baseline_file)
    source_sha = sha(source_archive)
    web_sha = build["web_sha256"]
    need(args.checkpoint == request["checkpoint"] == build["checkpoint"], "FINALIZE_CHECKPOINT_MISMATCH")
    need(build["native_acceptance"] == "NOT_RUN" and build["production_authorized"] is False
         and build["operator_authorized"] is False, "FINALIZE_STATIC_CANDIDATE_SCOPE")
    need(qa_sha == build["update_sha256"] and source_sha == build["source_sha256"]
         and source_review["source_integrity"] == "PASS"
         and source_review["candidate_comparison"]["functional_drift_count"] == 0,
         "FINALIZE_SOURCE_TO_CANDIDATE_LINEAGE")
    need(baseline_sha == request["rehearsal"]["baseline_source_sha256"]
         and baseline_receipt["status"] == "PASS_EXACT_PREVIOUS_OWNER_INSTALLABLE_BASELINE"
         and baseline_receipt["source_package_sha256"] == baseline_sha
         and baseline_receipt["normalized_package_sha256"] == baseline_sha
         and baseline_receipt["native_acceptance"] == "PASS"
         and baseline_receipt["owner_installable"] is True
         and baseline_receipt["distribution_authorized"] is True
         and baseline_receipt["production_authorized"] is False
         and baseline_receipt["live_cafe_installation"] is False,
         "FINALIZE_EXACT_BASELINE_ATTESTATION")

    need(matrix["status"] == "PASS" and matrix["origin"] == "R15DQB"
         and matrix["candidate_sha256"] == qa_sha and matrix["migrations"] == 101
         and matrix["phase"] == "R15C_OPERATOR_PANEL_ACTIVATED"
         and matrix["quarantine_stage_rejected"] is True
         and matrix["exact_quarantine_refusal"] is True
         and matrix["stage_did_not_mutate_active_web"] is True
         and matrix["operator_upload_stage_tested"] is True
         and matrix["actual_panel_activation_tested"] is True
         and matrix["target_web_cutover_tested"] is True
         and matrix["http_health_readback_tested"] is True
         and matrix["database_forward_migration_tested"] is True
         and matrix["idempotent_replay_tested"] is True
         and matrix["independent_restore"] is True
         and matrix["account_rows_unchanged"] is True
         and matrix["restored_account_rows_unchanged"] is True
         and matrix["financial_rows_unchanged"] is True
         and matrix["customer_balance_preserved"] is True
         and matrix["media_witness_unchanged"] is True
         and matrix["normal_print_queue_unchanged"] is True
         and matrix["isolated_clone_migration_tested"] is True
         and matrix["distribution_authorized"] is False
         and matrix["disposable_only"] is True
         and matrix["origin_tree_sha256"] == build["origins"][0]["identity"]["managed_tree_sha256"],
         "FINALIZE_NATIVE_MATRIX_RECEIPT")

    need(clone["status"] == "PASS" and clone["package_sha256"] == qa_sha
         and clone["before"] == 101 and clone["after"] == 101
         and clone["applied"] == [] and clone["reapply_noop"] is True
         and clone["active_database_mutated"] is False
         and clone["activation_tested"] is False
         and clone["distribution_authorized"] is False
         and clone["photo_bundle_marker_present"] is True
         and clone["photo_asset_count"] >= 36,
         "FINALIZE_CLONE_MIGRATION_RECEIPT")

    need(historical["status"] == "PASS"
         and historical["failure_matrix_cases_required"] == 308
         and historical["historical_source_ref"] == "d4bf92845de03dbf781510deb34d313fe7b09724"
         and historical["current_maintenance_source_ref"] == "a72325a1828b019cecdb71d7e72e98c6df0797a0"
         and historical["byte_identical_common_files"] == 83,
         "FINALIZE_HISTORICAL_ENGINE_REUSE")
    need(qualification["status"] == "PASS_PRECANARY_QUALIFICATION_EVIDENCE"
         and qualification["candidate_sha256"] == qa_sha
         and qualification["web_sha256"] == web_sha
         and qualification["qualification"]["failure_matrix_cases_required"] == 308
         and qualification["qualification"]["real_windows"] is True
         and qualification["qualification"]["real_mariadb"] is True
         and qualification["qualification"]["recovery_console_web_down"] is True
         and qualification["qualification"]["business_backup_consistency_real_mariadb"] is True,
         "FINALIZE_PRECANARY_QUALIFICATION")
    need(matrix_pin["status"] == "PASS" and matrix_pin["candidate_sha256"] == qa_sha
         and matrix_pin["matrix_expected_sha256"] == qa_sha
         and matrix_pin["matrix_target_bound_to_current_qa"] is True
         and matrix_pin["matrix_pack_variable_bound_to_target"] is True,
         "FINALIZE_NATIVE_MATRIX_PACKAGE_PIN")

    owner_result_path = owner / "factory-result.json"
    owner_result = read_json(owner_result_path)
    package = owner / owner_result["candidate_file"]
    package_sha = sha(package)
    need(package_sha == controlled["candidate_sha256"]
         and controlled["qa_candidate_sha256"] == qa_sha
         and controlled["web_sha256"] == web_sha
         and controlled["target_version"] == build["version"]
         and controlled["status"] == "CONTROLLED_LOCAL_OWNER_INSTALLABLE_FIELD_ACCEPTANCE_PENDING"
         and controlled["distribution_authorized"] is True
         and controlled["owner_installable"] is True
         and controlled["live_cafe_installation"] is False
         and controlled["production_authorized"] is False
         and controlled["field_install_verified"] is False,
         "FINALIZE_OWNER_PACKAGE_NATIVE_HASH_BINDING")

    with zipfile.ZipFile(package, "r") as z:
        manifest = json.loads(z.read("release-set.json"))
        need(set(z.namelist()) == {"release-set.json", "artifacts/local/web.zip"}
             and hashlib.sha256(z.read("artifacts/local/web.zip")).hexdigest() == web_sha,
             "FINALIZE_OWNER_PACKAGE_CONTENTS")
    with zipfile.ZipFile(baseline_file, "r") as z:
        base_manifest = json.loads(z.read("release-set.json"))
    need(manifest["for_install"] is True and manifest["production_pass"] is True
         and manifest["status"] == "CONTROLLED_LOCAL_OWNER_INSTALLABLE_FIELD_ACCEPTANCE_PENDING"
         and manifest["qualification"]["canary"] is True
         and manifest["qa_notes"]["operator_install_allowed"] is True
         and manifest["qa_notes"]["distribution_authorized"] is True
         and manifest["qa_notes"]["cafe_production_approved"] is False
         and manifest["qa_notes"]["production_deployment_authorized"] is False
         and manifest["qa_notes"]["live_cafe_installation"] is False
         and manifest["supported_baselines"] == [{"local": base_manifest["targets"]["local"]}],
         "FINALIZE_OWNER_PACKAGE_RELEASE_SET")

    need(core["status"] == "PASS" and core["candidate_sha256"] == package_sha
         and core["target_version"] == build["version"]
         and core["baseline_version"] == base_manifest["targets"]["local"]["version"]
         and core["database_mutation_performed"] is False
         and core["activation_performed"] is True
         and core["idempotent_replay"] is True
         and core["distribution_authorized"] is False
         and core["live_cafe_installation"] is False
         and core["stage_id"] == full["operation"]["package_ref"]
         and core["operation_id"] == full["operation"]["operation_id"],
         "FINALIZE_ACTIVATION_CORE_RECEIPT")
    need(full["operation"]["state"] == "committed"
         and full["operation"]["operation_type"] == "update.local-code-only-activate"
         and full["operation"]["operation_type"] == "update.local-code-only-activate"
         and full["operation"]["result_code"] == "CODE_ONLY_INSTALLED_READBACK_VERIFIED"
         and full["operation"]["database_mutation_performed"] is False
         and full["operation"]["activation_performed"] is True
         and full["reconciled"] is True,
         "FINALIZE_ACTIVATION_FULL_RECEIPT")

    matrix_sha = sha(matrix_path)
    quarantine = {
        "status": "PASS",
        "package_sha256": qa_sha,
        "origin": matrix["origin"],
        "stage_rejected": True,
        "stage_or_sequence_created": False,
        "actual_panel_activation_tested": False,
        "distribution_authorized": False,
        "evidence_mode": "DERIVED_FROM_SAME_RUN_NATIVE_MATRIX",
        "evidence_source": "matrix-receipt.json",
        "matrix_receipt_sha256": matrix_sha,
        "native_run_id": args.native_run_id,
        "derivation": "The same-run native matrix records quarantine_stage_rejected=true and exact_quarantine_refusal=true before the separate successful Stage/Activate operation."
    }
    quarantine_path = owner / "quarantine-admission-receipt.json"
    write_json(quarantine_path, quarantine)

    panel = {
        "status": "PASS",
        "candidate_sha256": package_sha,
        "qa_candidate_sha256": qa_sha,
        "web_sha256": web_sha,
        "baseline_migrations": clone["before"],
        "target_migrations": clone["after"],
        "operator_upload_stage_tested": True,
        "stage_did_not_mutate_active_web": True,
        "actual_panel_activation_tested": True,
        "target_web_cutover_tested": True,
        "http_health_readback_tested": True,
        "database_forward_migration_tested": True,
        "idempotent_replay_tested": True,
        "distribution_authorized": False,
        "live_cafe_installation": False,
        "native_run_id": args.native_run_id,
        "matrix_receipt_sha256": matrix_sha,
        "activation_core_receipt_sha256": sha(core_path),
        "activation_full_receipt_sha256": sha(full_path),
        "clone_migration_receipt_sha256": sha(clone_path)
    }
    panel_path = owner / "panel-canary-receipt.json"
    write_json(panel_path, panel)

    receipt_name = package.stem + "-RECEIPT.json"
    owner_receipt_path = owner / receipt_name
    delivery = read_json(owner_receipt_path)
    need(delivery["package_sha256"] == package_sha
         and delivery["qa_candidate_sha256"] == qa_sha
         and delivery["web_sha256"] == web_sha
         and delivery["baseline_sha256"] == baseline_sha
         and delivery["native_acceptance"] == "PENDING_SAME_RUN_CANARY",
         "FINALIZE_OWNER_DELIVERY_RECEIPT_INPUT")
    delivery.update({
        "status": "PASS_OWNER_CONTROLLED_LOCAL_UPDATE",
        "native_acceptance": "PASS",
        "native_run_id": args.native_run_id,
        "package_sha256": package_sha,
        "distribution_authorized": True,
        "owner_installable": True,
        "panel_canary_receipt_sha256": sha(panel_path),
        "quarantine_admission_receipt_sha256": sha(quarantine_path),
        "activation_full_receipt_sha256": sha(full_path),
        "clone_migration_receipt_sha256": sha(clone_path),
        "matrix_receipt_sha256": matrix_sha,
        "field_install_verified": False,
        "cafe_production_approved": False,
        "production_deployment_authorized": False,
        "live_cafe_installation": False,
        "production_authorized": False
    })
    write_json(owner_receipt_path, delivery)

    owner_result.update({
        "status": "PASS_OWNER_CONTROLLED_LOCAL_UPDATE",
        "native_acceptance": "PASS",
        "native_run_id": args.native_run_id,
        "candidate_sha256": package_sha,
        "distribution_authorized": True,
        "operator_install_allowed": True,
        "field_install_verified": False,
        "installation_authorized": False,
        "production_authorized": False
    })
    write_json(owner_result_path, owner_result)

    finalization = {
        "status": "PASS_OWNER_CONTROLLED_LOCAL_UPDATE",
        "native_run_id": args.native_run_id,
        "checkpoint": args.checkpoint,
        "baseline_version": base_manifest["targets"]["local"]["version"],
        "target_version": build["version"],
        "baseline_package_sha256": baseline_sha,
        "source_archive_sha256": source_sha,
        "qa_candidate_sha256": qa_sha,
        "owner_installable_package_sha256": package_sha,
        "web_sha256": web_sha,
        "migration_ledger": {"before": clone["before"], "after": clone["after"], "applied": clone["applied"]},
        "database_mutation_performed": False,
        "native_activation": "PASS",
        "quarantine_refusal": "PASS_DERIVED_FROM_SAME_RUN_NATIVE_MATRIX",
        "independent_restore": True,
        "business_data_preserved": True,
        "field_install_verified": False,
        "live_cafe_installation": False,
        "production_authorized": False,
        "distribution_authorized": True,
        "receipts": {
            "matrix_sha256": matrix_sha,
            "activation_core_sha256": sha(core_path),
            "activation_full_sha256": sha(full_path),
            "clone_migration_sha256": sha(clone_path),
            "historical_engine_reuse_sha256": sha(hist_path),
            "qualification_evidence_sha256": sha(qual_path),
            "native_matrix_pin_sha256": sha(pin_path),
            "quarantine_receipt_sha256": sha(quarantine_path),
            "panel_receipt_sha256": sha(panel_path),
            "owner_delivery_receipt_sha256": sha(owner_receipt_path)
        }
    }
    finalization_path = owner / "finalization-receipt.json"
    write_json(finalization_path, finalization)

    # Recreate the established owner-artifact layout consumed by the next
    # Local static update workflow; keep the exact historical _temp paths.
    artifact_root = owner.parent / "owner-artifact"
    temp_root = artifact_root / "_temp"
    local_delivery = temp_root / "local-owner-delivery"
    origin_evidence = temp_root / "r15c-origin-evidence"
    baseline_root = artifact_root / "SoknaHouseV3.1" / "SoknaHouseV3.1" / "c07-root" / "baseline"
    exact_root = artifact_root / "SoknaHouseV3.1" / "SoknaHouseV3.1" / "c07-root" / "exact-target"
    for folder in (local_delivery, origin_evidence, baseline_root, exact_root):
        folder.mkdir(parents=True, exist_ok=True)

    def copy(src: Path, dst: Path) -> None:
        dst.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(src, dst)

    copy(package, local_delivery / package.name)
    copy(owner_receipt_path, local_delivery / owner_receipt_path.name)
    copy(owner_result_path, local_delivery / owner_result_path.name)
    copy(matrix_path, temp_root / "matrix-receipt.json")
    copy(core_path, temp_root / "r15c-activation-core-receipt.json")
    copy(full_path, temp_root / "r15c-activation-full-receipt.json")
    copy(clone_path, temp_root / "clone-migration-receipt.json")
    copy(native / "r15c-controlled-package.json", temp_root / "r15c-controlled-package.json")
    copy(pin_path, temp_root / "r15dqb-native-matrix-pin.json")
    copy(hist_path, origin_evidence / "historical-engine-reuse.json")
    copy(qual_path, origin_evidence / "qualification-evidence.json")
    copy(quarantine_path, temp_root / "quarantine-admission-receipt.json")
    copy(panel_path, temp_root / "r15c-panel-canary-receipt.json")
    copy(finalization_path, temp_root / "finalization-receipt.json")
    copy(baseline_file, baseline_root / baseline_file.name)
    copy(exact / "baseline-normalization-receipt.json", baseline_root / "baseline-normalization-receipt.json")
    for name in ("factory-build-receipt.json", "factory-result.json", "source-to-candidate.json", "candidate-registration-metadata.json"):
        candidate_file = exact / name
        if candidate_file.is_file():
            copy(candidate_file, exact_root / name)

    print(json.dumps(finalization, ensure_ascii=False, indent=2))
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except (OSError, ValueError, KeyError, TypeError, zipfile.BadZipFile) as exc:
        print(json.dumps({"status": "FAIL", "reason": str(exc)}, ensure_ascii=False, indent=2))
        raise SystemExit(2)
