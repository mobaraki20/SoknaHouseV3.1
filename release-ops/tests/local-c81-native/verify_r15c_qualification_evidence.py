#!/usr/bin/env python3
import argparse, hashlib, json, zipfile
from pathlib import Path

PRIOR_CANDIDATE_SHA="62000c84eec28430916e3a7591eadf49dd0a3d20665e3051546300ca0568b635"
PRIOR_WEB_SHA="96507a28bf7c44c70321a56c602952b8e2912d320c8ca7fb858bb21512a515af"
BASELINE_SHA="c82eb662b05ec096b6151fdc4e116927aa20eb7a417df514ea57b080acd18e4b"
MAINTENANCE_REF="a72325a1828b019cecdb71d7e72e98c6df0797a0"
CHECKPOINT="SCM-OPS-LOCAL-C82-R15C-GUEST-RENDERER-FIX-20261226"
PARENT_CHECKPOINT="SCM-OPS-LOCAL-C82-R15C-SOFTWARE-ONLY-20261225"
MATRIX_ID="R184_HISTORICAL_R162_MATRIX_PLUS_R185_12_WINDOWS_FAULTS_R186_EXACT_R153_TO_R184_ACTIVATION"
TARGET_VERSION="3.0.0-g6.2-workspace.232r15dqb-qa"
RENDERER="src/Domain/GuestLan/GuestLanPageRenderer.php"
RENDERER_SHA="6409d90b8b0a76cd95523a0f5dcbe719d6e272d0cacf2b862eb85d48b70dc5d6"

def need(v, code):
    if not v:
        raise SystemExit(code)

def read_json(p):
    return json.loads(Path(p).read_text(encoding="utf-8-sig"))

def find_json(root, name):
    xs=list(Path(root).rglob(name))
    need(len(xs)==1,"EVIDENCE_FILE_COUNT:"+name)
    return read_json(xs[0]),xs[0]

def sha(p):
    return hashlib.sha256(Path(p).read_bytes()).hexdigest()

def archive(path):
    with zipfile.ZipFile(path) as z:
        names=z.namelist()
        need(len(names)==len(set(names)) and z.testzip() is None,"ARCHIVE_INTEGRITY")
        need(all(not n.startswith("/") and "\\" not in n and ".." not in Path(n).parts for n in names),"ARCHIVE_PATH_SAFETY")
        return {n:z.read(n) for n in names if not n.endswith("/")}

def archive_bytes_renderer(web):
    import io
    with zipfile.ZipFile(io.BytesIO(web)) as z:
        names=z.namelist()
        need(len(names)==len(set(names)) and z.testzip() is None,"WEB_ARCHIVE_INTEGRITY")
        return {n:z.read(n) for n in names if not n.endswith("/")}

def main():
    ap=argparse.ArgumentParser()
    ap.add_argument("--repo",type=Path,required=True)
    ap.add_argument("--candidate",type=Path,required=True)
    ap.add_argument("--source-archive",type=Path,required=True)
    ap.add_argument("--source-to-candidate",type=Path,required=True)
    ap.add_argument("--build-receipt",type=Path,required=True)
    ap.add_argument("--c84-web-receipt",type=Path,required=True)
    ap.add_argument("--c84-web-package",type=Path,required=True)
    ap.add_argument("--evidence-root",type=Path,required=True)
    ap.add_argument("--historical-reuse",type=Path,required=True)
    ap.add_argument("--out",type=Path,required=True)
    ap.add_argument("--engine",type=Path,required=True)
    ap.add_argument("--supervisor",type=Path,required=True)
    a=ap.parse_args()

    package_sha=sha(a.candidate)
    build=read_json(a.build_receipt)
    need(build["status"]=="REGISTERED_SOURCE_LOCAL_UPDATE_QA_ONLY"
         and build["update_file"]==a.candidate.name
         and build["update_sha256"]==package_sha
         and build["version"]==TARGET_VERSION
         and build["checkpoint"]==CHECKPOINT
         and build["operator_authorized"] is False
         and build["production_authorized"] is False
         and build["native_acceptance"]=="NOT_RUN"
         and build["exact_maintenance_pair_qualification"]=="NOT_RUN",
         "R15DQB_FACTORY_BUILD_RECEIPT")

    active=read_json(a.repo/"release-ops/active-source.json")
    sr=read_json(a.repo/"release-ops/source-register.json")
    need(active["active_checkpoint"]==CHECKPOINT,"R15DQB_NOT_EXACT_ACTIVE_SOURCE")
    row=sr["checkpoints"][CHECKPOINT]
    src=row["sources"]["local"]
    approval=active["components"]["local"]["owner_approval"]
    provenance=row["provenance"]
    need(src["git_tree_sha"]=="21ad1191b899873378adaed61e86077b79ecc290"
         and src["zip_sha256"]=="42f1e4efbf07950cd3f493378e15afb818e7e846dbdf8caf92beefc73b5f63b1"
         and src["source_tree_sha256"]=="1bd33730802c40a6b9268ae9621b3b2e7f6df6d32c6316040778c969aba38f29"
         and src["file_count"]==638 and src["migration_count"]==101,
         "R15DQB_REGISTERED_SOURCE_PIN")
    need(provenance["parent_checkpoint"]==PARENT_CHECKPOINT
         and provenance["changed_files"]==[RENDERER]
         and provenance["unchanged_files"]==637
         and provenance["migrations_unchanged"]==101
         and provenance["migrations_added"]==0 and provenance["migrations_removed"]==0
         and provenance["migration_changes"]==[],
         "R15DQB_C84_CHANGE_SCOPE")
    patch=provenance["renderer_patch"]
    need(patch["corrected_renderer_sha256"]==RENDERER_SHA
         and patch["html_byte_identity"] is True
         and patch["warning_count_before"]==2 and patch["warning_count_after"]==0,
         "R15DQB_C84_RENDERER_PATCH_PROVENANCE")
    source_files=archive(a.source_archive)
    need(sha(a.source_archive)==src["zip_sha256"] and len(source_files)==638
         and len([n for n in source_files if n.startswith("database/migrations/") and n.endswith(".sql")])==101
         and hashlib.sha256(source_files[RENDERER]).hexdigest()==RENDERER_SHA,
         "R15DQB_EXACT_SOURCE_ARCHIVE")
    need(approval["status"]=="APPROVED_FOR_RELEASE_PREPARATION"
         and approval["component"]=="local"
         and approval["production_authorized"] is False
         and approval["installation_authorized"] is False,
         "R15DQB_OWNER_APPROVAL_SCOPE")
    need(active["development_only"] is True and active["source_approved"] is False
         and active["owner_approval_for_release"] is False
         and active["components"]["local"]["source_approved_for_release_preparation"] is True,
         "GLOBAL_RELEASE_GATES_PRESERVED")

    stc=read_json(a.source_to_candidate)
    web_clean=read_json(a.c84_web_receipt)
    web_build,_=find_json(a.evidence_root/"c84-web","factory-build-receipt.json")
    web_result,_=find_json(a.evidence_root/"c84-web","factory-result.json")
    need(stc["source_integrity"]=="PASS" and not stc["errors"] and not stc["release_blockers"]
         and stc["sha256"]==src["zip_sha256"]
         and stc["exact_qa_candidate_metadata_verified"] is True
         and stc["qa_candidate_package_sha256"]==package_sha
         and stc["qa_candidate_web_sha256"]==build["web_sha256"]
         and stc["candidate_comparison"]["target_version"]==TARGET_VERSION
         and stc["candidate_comparison"]["functional_drift_count"]==0
         and stc["release_authorized"] is False,
         "R15DQB_SOURCE_TO_CANDIDATE_GATE")
    need(web_clean["status"]=="PASS_EXACT_R15C_GUEST_RENDERER_WEB_QA_BROWSER_SETUP_SCOPE"
         and len(web_clean["checks"])==39 and all(web_clean["checks"].values())
         and web_clean["source_sha256"]==src["zip_sha256"]
         and web_clean["production_authorized"] is False
         and web_clean["installation_authorized"] is False
         and web_clean["windows_clean_installer_tested"] is False,
         "C84_WEB_CLEAN_39_CHECKS")
    need(web_build["status"]=="REGISTERED_SOURCE_LOCAL_WEB_QA_ONLY"
         and web_build["source_sha256"]==src["zip_sha256"]
         and web_build["version"]=="3.0.0-g6.2-workspace.232r15dqa-qa"
         and web_result["status"]=="BLOCKED"
         and web_result["web_qa_status"]=="PASS_STATIC_QA_NOT_INSTALL"
         and web_result["production_authorized"] is False,
         "C84_WEB_QA_BUILDER_SCOPE")
    web_clean_files=archive(a.c84_web_package)
    need(sha(a.c84_web_package)==web_build["web_sha256"]
         and hashlib.sha256(web_clean_files[RENDERER]).hexdigest()==RENDERER_SHA,
         "C84_WEB_QA_EXACT_RENDERER_BYTES")

    candidate_files=archive(a.candidate)
    need("release-set.json" in candidate_files,"R15DQB_RELEASE_SET_MISSING")
    m=json.loads(candidate_files["release-set.json"])
    web=candidate_files[m["artifacts"]["local-web"]["path"]]
    web_sha=hashlib.sha256(web).hexdigest()
    web_files=archive_bytes_renderer(web)
    need(web_sha==build["web_sha256"]==m["artifacts"]["local-web"]["sha256"]
         and hashlib.sha256(web_files[RENDERER]).hexdigest()==RENDERER_SHA,
         "R15DQB_EXACT_WEB_RENDERER")
    need(m["format"]=="sokna-maintenance-release-set-v2.1"
         and m["release_type"]=="local_only" and m["status"]=="QA_ONLY_NOT_INSTALL"
         and m["for_install"] is False and m["production_pass"] is False and m["signature"] is None,
         "QA_CANDIDATE_QUARANTINE")
    need(m["qa_notes"]["source_sha256"]==src["zip_sha256"]
         and m["targets"]["local"]["version"]==TARGET_VERSION
         and m["targets"]["local"]["migration_head"]=="0101_local_followups_marketing_subscribers"
         and m["qualification"]["failure_matrix_id"]==MATRIX_ID
         and m["qualification"]["failure_matrix_cases_required"]==308
         and m["requirements"]=={"maintenance_supervisor_min":"0.3.31","update_engine_min":"0.3.31"},
         "R15DQB_TARGET_CONTRACT")
    need(len(m["supported_baselines"])==1,"R15DQB_BASELINE_COUNT")
    baseline=m["supported_baselines"][0]["local"]
    need(baseline["version"]=="3.0.0-g6.2-workspace.231hh-n08-retired-history-compat-20261211"
         and baseline["migration_head"]=="0094_item_sale_discount"
         and m["database"]["local"]["migration_dag"]==[
           "0095_accommodation_itemized_transfers","0096_notification_endpoint_generation",
           "0097_notification_legacy_registration_generation","0098_disaster_print_archive",
           "0099_staff_daily_benefit_rules","0100_staff_consumption_corrections",
           "0101_local_followups_marketing_subscribers"],
         "R15DQB_EXACT_HH_N08_94_TO_101_CONTRACT")
    need(source_files[RENDERER]==web_files[RENDERER],"R15DQB_SOURCE_TO_WEB_RENDERER_PARITY")

    old=sr["checkpoints"][PARENT_CHECKPOINT]["sources"]["local"]["qa_candidate_metadata"]["local-maintenance-update"]
    need(old["package_sha256"]==PRIOR_CANDIDATE_SHA and old["web_sha256"]==PRIOR_WEB_SHA,
         "PRIOR_R15C_CANDIDATE_REGISTRATION")
    historical=read_json(a.historical_reuse)
    need(historical["status"]=="PASS" and historical["failure_matrix_id"]==MATRIX_ID
         and historical["failure_matrix_cases_required"]==308,
         "HISTORICAL_MATRIX_REUSE")
    c88,_=find_json(a.evidence_root/"c88","r15c-recovery-console-receipt.json")
    need(c88["status"]=="PASS_CANDIDATE_READONLY_COMPATIBILITY"
         and c88["supervisor_version"]=="0.3.31" and c88["console_version"]=="0.1.7"
         and all(c88["checks"].values()) and c88["web_started"] is False
         and c88["supervisor_stopped"] is True and c88["distribution_authorized"] is False,
         "C88_RECOVERY_COMPATIBILITY")
    need(sha(a.engine)==c88["binary_sha256"]["SoknaMaintenanceUpdateEngine.exe"]
         and sha(a.supervisor)==c88["binary_sha256"]["SoknaMaintenanceSupervisor.exe"],
         "C88_EXACT_PUBLISHED_PAIR_HASHES")
    db,_=find_json(a.evidence_root/"c91-db","maintenance-db-rehearsal-receipt.json")
    need(db["status"]=="PASS" and all(db["checks"].values())
         and db["candidate_sha256"]==PRIOR_CANDIDATE_SHA and db["web_sha256"]==PRIOR_WEB_SHA
         and db["baseline_sha256"]==BASELINE_SHA and db["maintenance_ref"]==MAINTENANCE_REF
         and db["before"]==94 and db["after"]==101,
         "C91_DB_HELPER_PRIOR_BYTES")
    pair,_=find_json(a.evidence_root/"c91-pair","r15c-disaster-pairing-receipt.json")
    need(pair["status"]=="PASS" and pair["check_count"]==45
         and pair["candidate_sha256"]==PRIOR_CANDIDATE_SHA and pair["web_sha256"]==PRIOR_WEB_SHA
         and pair["distribution_authorized"] is False
         and pair["windows_recovery_adapter_tested"] is False
         and pair["actual_panel_activation_tested"] is False,
         "C91_DISASTER_PAIRING_PRIOR_BYTES")
    need(provenance["changed_files"]==[RENDERER] and provenance["migrations_unchanged"]==101,
         "PRIOR_DB_AND_PAIRING_EVIDENCE_REUSE_SCOPE")

    out={
      "status":"PASS_PRECANARY_QUALIFICATION_EVIDENCE",
      "candidate_sha256":package_sha,
      "web_sha256":web_sha,
      "baseline_sha256":BASELINE_SHA,
      "maintenance_ref":MAINTENANCE_REF,
      "source_checkpoint":CHECKPOINT,
      "source_sha256":src["zip_sha256"],
      "source_to_candidate_sha256":sha(a.source_to_candidate),
      "c84_web_clean_receipt_sha256":sha(a.c84_web_receipt),
      "qualification":{
        "failure_matrix_id":MATRIX_ID,
        "failure_matrix_cases_required":308,
        "real_windows":True,
        "real_mariadb":True,
        "recovery_console_web_down":True,
        "business_backup_consistency_real_mariadb":True,
        "canary":False,
        "real_public_host":False,
        "remote_vault_real_host":False,
        "clean_machine_remote_restore":False
      },
      "reused_evidence_scope":{
        "prior_candidate_sha256":PRIOR_CANDIDATE_SHA,
        "prior_web_sha256":PRIOR_WEB_SHA,
        "unchanged_database_migrations":101,
        "unchanged_database_and_pairing_code":True,
        "only_current_source_change":RENDERER,
        "c84_web_clean_checks":39
      },
      "evidence":{
        "historical_engine_reuse_sha256":sha(a.historical_reuse),
        "engine_sha256":sha(a.engine),
        "supervisor_sha256":sha(a.supervisor),
        "c88_receipt_sha256":sha(find_json(a.evidence_root/"c88","r15c-recovery-console-receipt.json")[1]),
        "c91_db_receipt_sha256":sha(find_json(a.evidence_root/"c91-db","maintenance-db-rehearsal-receipt.json")[1]),
        "c91_pair_receipt_sha256":sha(find_json(a.evidence_root/"c91-pair","r15c-disaster-pairing-receipt.json")[1])
      },
      "approval_scope":"Local R15C release preparation only",
      "production_authorized":False,
      "installation_authorized":False,
      "field_canary_required":True
    }
    a.out.parent.mkdir(parents=True,exist_ok=True)
    a.out.write_text(json.dumps(out,indent=2)+"\n",encoding="utf-8")
    print("PASS R15DQB pre-canary evidence; exact Supervisor Stage/Activate remains required")

if __name__=="__main__":
    main()
