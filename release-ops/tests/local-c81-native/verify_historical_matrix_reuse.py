#!/usr/bin/env python3
import argparse, hashlib, json, subprocess
from pathlib import Path

OLD_REF="d4bf92845de03dbf781510deb34d313fe7b09724"
NEW_REF="a72325a1828b019cecdb71d7e72e98c6df0797a0"
MATRIX_ID="R184_HISTORICAL_R162_MATRIX_PLUS_R185_12_WINDOWS_FAULTS_R186_EXACT_R153_TO_R184_ACTIVATION"
EXPECTED_CHANGED={
"windows/maintenance/src/Sokna.Maintenance.Core/LocalSlotManager.cs",
"windows/maintenance/src/Sokna.Maintenance.Core/RoutineLocalDatabase.cs",
"windows/maintenance/src/Sokna.Maintenance.Core/Sokna.Maintenance.Core.csproj",
"windows/maintenance/src/Sokna.Maintenance.Core/SupervisorLocalPackagePreflightCoordinator.cs",
"windows/maintenance/src/Sokna.Maintenance.Supervisor/Sokna.Maintenance.Supervisor.csproj",
"windows/maintenance/src/Sokna.Maintenance.UpdateEngine/Sokna.Maintenance.UpdateEngine.csproj",
}
EXPECTED_ADDED={
"windows/maintenance/src/Sokna.Maintenance.Core/FrozenMigrationLineage.json",
"windows/maintenance/src/Sokna.Maintenance.Core/StableLocalRecoveryReadOnlyDiagnostics.cs",
}
CRITICAL_UNCHANGED={
"windows/maintenance/src/Sokna.Maintenance.UpdateEngine/Program.cs",
"windows/maintenance/src/Sokna.Maintenance.Core/ReleaseSetVerifierStager.cs",
"windows/maintenance/src/Sokna.Maintenance.Core/ReleaseInstallQualificationGate.cs",
"windows/maintenance/src/Sokna.Maintenance.Core/ReleaseSetCanonicalizer.cs",
"windows/maintenance/src/Sokna.Maintenance.Core/ReleaseSetModels.cs",
"windows/maintenance/src/Sokna.Maintenance.Core/SupervisorLocalCodeOnlyExecutionCoordinator.cs",
"windows/maintenance/src/Sokna.Maintenance.Core/SupervisorLocalCodeOnlyPreExecution.cs",
"windows/maintenance/src/Sokna.Maintenance.Core/ProductionLocalSlotMigration.cs",
"windows/maintenance/src/Sokna.Maintenance.Core/ProductionLocalSlotMigrationR8.Core.cs",
"windows/maintenance/src/Sokna.Maintenance.Core/ProductionLocalSlotMigrationR8.Migrate.cs",
"windows/maintenance/src/Sokna.Maintenance.Core/ProductionLocalSlotMigrationR8.Runtime.cs",
"windows/maintenance/src/Sokna.Maintenance.Core/ProductionLocalSlotMigrationR8.Staging.cs",
"windows/maintenance/src/Sokna.Maintenance.Core/LegacyLocalBaselineAttestation.cs",
}
def git(root,*args):
    return subprocess.check_output(["git","-C",str(root),*args],text=True).strip()
def need(v,code):
    if not v: raise SystemExit(code)
def main():
    ap=argparse.ArgumentParser()
    ap.add_argument("--historical-root",type=Path,required=True)
    ap.add_argument("--current-root",type=Path,required=True)
    ap.add_argument("--evidence",type=Path,required=True)
    ap.add_argument("--out",type=Path,required=True)
    a=ap.parse_args()
    old=git(a.historical_root,"rev-parse","HEAD")
    new=git(a.current_root,"rev-parse","HEAD")
    need(old==OLD_REF,"HISTORICAL_SOURCE_REF_MISMATCH")
    need(new==NEW_REF,"CURRENT_MAINTENANCE_SOURCE_REF_MISMATCH")
    old_paths=set(git(a.historical_root,"ls-tree","-r","--name-only","HEAD","--","windows/maintenance/src").splitlines())
    new_paths=set(git(a.current_root,"ls-tree","-r","--name-only","HEAD","--","windows/maintenance/src").splitlines())
    common=old_paths & new_paths
    changed={p for p in common if git(a.historical_root,"rev-parse",f"HEAD:{p}")!=git(a.current_root,"rev-parse",f"HEAD:{p}")}
    added=new_paths-old_paths
    missing=old_paths-new_paths
    need(len(old_paths)==89 and len(new_paths)==91 and len(common)==89,"MAINTENANCE_SOURCE_FILE_COUNTS")
    need(not missing and changed==EXPECTED_CHANGED and added==EXPECTED_ADDED,"MAINTENANCE_SOURCE_DELTA_CHANGED")
    for p in CRITICAL_UNCHANGED:
        need(p in common and git(a.historical_root,"rev-parse",f"HEAD:{p}")==git(a.current_root,"rev-parse",f"HEAD:{p}"),"HISTORICAL_ENGINE_MATRIX_CODE_DRIFT:"+p)
    ev=json.loads(a.evidence.read_text(encoding="utf-8-sig"))
    hq=ev["historical_qualification"]
    need(ev.get("maintenance_source")==OLD_REF,"HISTORICAL_MATRIX_EVIDENCE_SOURCE")
    need(hq.get("failure_matrix_id")==MATRIX_ID and hq.get("failure_matrix_cases_required")==308,"HISTORICAL_MATRIX_EVIDENCE_308")
    home=json.loads(ev["historical_home_receipt"]["utf8"])
    cases=home.get("native_panel_cases",[])
    need(home.get("status")=="CONTROLLED_HOME_CANARY_READY" and len(cases)==8,"HISTORICAL_HOME_CANARY_EVIDENCE")
    need(all(c.get("status")=="PASS" and c.get("panel_activation_tested") is True and c.get("actual_field_host") is False and c.get("distribution_authorized") is False for c in cases),"HISTORICAL_HOME_CANARY_CASES")
    out={
      "status":"PASS",
      "scope":"REUSE_HISTORICAL_308_CASE_ENGINE_MATRIX_ONLY_FOR_BYTE_IDENTICAL_MAINTENANCE_ENGINE_AND_UNCHANGED_ACTIVATION_CODE",
      "failure_matrix_id":MATRIX_ID,
      "failure_matrix_cases_required":308,
      "historical_source_ref":old,
      "current_maintenance_source_ref":new,
      "historical_source_files":len(old_paths),
      "current_source_files":len(new_paths),
      "common_files":len(common),
      "byte_identical_common_files":len(common)-len(changed),
      "changed_files":sorted(changed),
      "added_files":sorted(added),
      "critical_engine_and_activation_files_verified_unchanged":sorted(CRITICAL_UNCHANGED),
      "historical_home_canary_cases":len(cases),
      "historical_home_canary_reused_as_current_candidate_canary":False,
      "changed_current_components_requiring_new_R15C_proof":[
        "LocalSlotManager.cs and SupervisorLocalPackagePreflightCoordinator.cs: exact R15C Windows panel canary in this run",
        "RoutineLocalDatabase.cs: exact 94-to-101 Maintenance DB rehearsal and exact R15C panel canary",
        "Recovery diagnostics additions: C88 0.1.7/0.3.31 read-only recovery receipt"
      ],
      "historical_evidence_file_sha256":hashlib.sha256(a.evidence.read_bytes()).hexdigest(),
      "field_installation_authorized":False,
      "distribution_authorized":False
    }
    a.out.parent.mkdir(parents=True,exist_ok=True)
    a.out.write_text(json.dumps(out,indent=2)+"\n",encoding="utf-8")
    print("PASS historical 308-case engine matrix reuse; exact current Local canary remains mandatory")
if __name__=="__main__": main()
