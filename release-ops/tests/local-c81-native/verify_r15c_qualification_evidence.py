#!/usr/bin/env python3
import argparse, hashlib, json, zipfile
from pathlib import Path

CANDIDATE_SHA="62000c84eec28430916e3a7591eadf49dd0a3d20665e3051546300ca0568b635"
WEB_SHA="96507a28bf7c44c70321a56c602952b8e2912d320c8ca7fb858bb21512a515af"
BASELINE_SHA="c82eb662b05ec096b6151fdc4e116927aa20eb7a417df514ea57b080acd18e4b"
MAINTENANCE_REF="a72325a1828b019cecdb71d7e72e98c6df0797a0"
CHECKPOINT="SCM-OPS-LOCAL-C82-R15C-SOFTWARE-ONLY-20261225"
MATRIX_ID="R184_HISTORICAL_R162_MATRIX_PLUS_R185_12_WINDOWS_FAULTS_R186_EXACT_R153_TO_R184_ACTIVATION"
def need(v,code):
    if not v: raise SystemExit(code)
def read_json(p):
    return json.loads(Path(p).read_text(encoding="utf-8-sig"))
def find_json(root,name):
    xs=list(Path(root).rglob(name))
    need(len(xs)==1,"EVIDENCE_FILE_COUNT:"+name)
    return read_json(xs[0]),xs[0]
def sha(p):
    return hashlib.sha256(Path(p).read_bytes()).hexdigest()
def main():
    ap=argparse.ArgumentParser()
    ap.add_argument("--repo",type=Path,required=True)
    ap.add_argument("--candidate",type=Path,required=True)
    ap.add_argument("--evidence-root",type=Path,required=True)
    ap.add_argument("--historical-reuse",type=Path,required=True)
    ap.add_argument("--out",type=Path,required=True)
    ap.add_argument("--engine",type=Path,required=True)
    ap.add_argument("--supervisor",type=Path,required=True)
    a=ap.parse_args()
    package_sha=sha(a.candidate)
    need(package_sha==CANDIDATE_SHA,"R15C_CANDIDATE_SHA")
    with zipfile.ZipFile(a.candidate) as z:
        m=json.loads(z.read("release-set.json"))
        web=z.read(m["artifacts"]["local-web"]["path"])
    web_sha=hashlib.sha256(web).hexdigest()
    need(web_sha==WEB_SHA and m["artifacts"]["local-web"]["sha256"]==WEB_SHA,"R15C_WEB_SHA")
    need(m["release_type"]=="local_only" and m["for_install"] is False and m["production_pass"] is False and m["signature"] is None,"QA_CANDIDATE_QUARANTINE")
    need(m["qualification"]["failure_matrix_id"]==MATRIX_ID and m["qualification"]["failure_matrix_cases_required"]==308,"R15C_MATRIX_CONTRACT")
    baseline=m["supported_baselines"][0]["local"]
    need(baseline["version"]=="3.0.0-g6.2-workspace.231hh-n08-retired-history-compat-20261211" and baseline["migration_head"]=="0094_item_sale_discount","R15C_EXACT_HH_N08_BASELINE")
    need(m["targets"]["local"]["migration_head"]=="0101_local_followups_marketing_subscribers" and True,"R15C_TARGET_MIGRATION_COUNT")
    need(m["targets"]["local"]["version"]=="3.0.0-g6.2-workspace.232r15cqa-qa","R15C_TARGET_VERSION")
    sr=read_json(a.repo/"release-ops/source-register.json")
    row=sr["checkpoints"][CHECKPOINT]
    src=row["sources"]["local"]
    approval=row["owner_approval"]
    need(src["git_tree_sha"]=="52596ffea9625e0bd7ac7affd4ab91a1551a7385" and src["zip_sha256"]=="e297f0c7bb5aab55e8026a6a34fbe2e3d5561f75b3c95b04bc6f9a951adef916" and src["source_tree_sha256"]=="14dfc41d75eb709d1d405aa395af2ff3511d35741c83855d74ea6fde9e9bf19d","R15C_REGISTERED_SOURCE_PIN")
    need(src["file_count"]==638 and src["migration_count"]==101,"R15C_SOURCE_COUNTS")
    qa=src["qa_candidate_metadata"]["local-maintenance-update"]
    need(qa["package_sha256"]==CANDIDATE_SHA and qa["web_sha256"]==WEB_SHA,"R15C_REGISTERED_CANDIDATE_METADATA")
    need(approval["status"]=="APPROVED_FOR_RELEASE_PREPARATION" and approval["component"]=="local" and approval["production_authorized"] is False and approval["installation_authorized"] is False,"R15C_OWNER_APPROVAL_SCOPE")
    active=read_json(a.repo/"release-ops/active-source.json")
    need(active["development_only"] is True and active["source_approved"] is False and active["owner_approval_for_release"] is False,"GLOBAL_RELEASE_GATES_PRESERVED")
    need(active["components"]["local"]["owner_approval"]["status"]=="APPROVED_FOR_RELEASE_PREPARATION","LOCAL_COMPONENT_APPROVAL")
    historical=read_json(a.historical_reuse)
    need(historical["status"]=="PASS" and historical["failure_matrix_id"]==MATRIX_ID and historical["failure_matrix_cases_required"]==308,"HISTORICAL_MATRIX_REUSE")
    c88,_=find_json(a.evidence_root/"c88","r15c-recovery-console-receipt.json")
    need(c88["status"]=="PASS_CANDIDATE_READONLY_COMPATIBILITY" and c88["supervisor_version"]=="0.3.31" and c88["console_version"]=="0.1.7","C88_RECOVERY_COMPATIBILITY")
    need(all(c88["checks"].values()) and c88["web_started"] is False and c88["supervisor_stopped"] is True and c88["distribution_authorized"] is False,"C88_RECOVERY_CHECKS")
    need(sha(a.engine)==c88["binary_sha256"]["SoknaMaintenanceUpdateEngine.exe"] and sha(a.supervisor)==c88["binary_sha256"]["SoknaMaintenanceSupervisor.exe"],"C88_EXACT_PUBLISHED_PAIR_HASHES")
    db,_=find_json(a.evidence_root/"c91-db","maintenance-db-rehearsal-receipt.json")
    need(db["status"]=="PASS" and all(db["checks"].values()),"C91_DB_HELPER_CHECKS")
    need(db["candidate_sha256"]==CANDIDATE_SHA and db["web_sha256"]==WEB_SHA and db["baseline_sha256"]==BASELINE_SHA and db["maintenance_ref"]==MAINTENANCE_REF and db["before"]==94 and db["after"]==101,"C91_DB_HELPER_IDENTITY")
    pair,_=find_json(a.evidence_root/"c91-pair","r15c-disaster-pairing-receipt.json")
    need(pair["status"]=="PASS" and pair["check_count"]==45 and pair["candidate_sha256"]==CANDIDATE_SHA and pair["web_sha256"]==WEB_SHA and pair["distribution_authorized"] is False,"C91_DISASTER_PAIRING_IDENTITY")
    need(pair["windows_recovery_adapter_tested"] is False and pair["actual_panel_activation_tested"] is False,"C91_SCOPE_NOT_OVERCLAIMED")
    out={
      "status":"PASS_PRECANARY_QUALIFICATION_EVIDENCE",
      "candidate_sha256":package_sha,
      "web_sha256":web_sha,
      "baseline_sha256":BASELINE_SHA,
      "maintenance_ref":MAINTENANCE_REF,
      "source_checkpoint":CHECKPOINT,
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
      "evidence":{
        "historical_engine_reuse_sha256":sha(a.historical_reuse),
        "engine_sha256":sha(a.engine),
        "supervisor_sha256":sha(a.supervisor),
        "c88_receipt_sha256":sha(find_json(a.evidence_root/"c88","receipt.json")[1]),
        "c91_db_receipt_sha256":sha(find_json(a.evidence_root/"c91-db","receipt.json")[1]),
        "c91_pair_receipt_sha256":sha(find_json(a.evidence_root/"c91-pair","receipt.json")[1])
      },
      "approval_scope":"Local R15C release preparation only",
      "production_authorized":False,
      "installation_authorized":False,
      "field_canary_required":True
    }
    a.out.parent.mkdir(parents=True,exist_ok=True)
    a.out.write_text(json.dumps(out,indent=2)+"\n",encoding="utf-8")
    print("PASS R15C pre-canary qualification evidence; exact panel canary remains required")
if __name__=="__main__": main()
