#!/usr/bin/env python3
"""Exact R15C quarantine admission + disposable controlled-panel/recovery test.
Reuse pinned C76/C77 fixture and Maintenance source; never authorize distribution.
The only published package is the immutable QA archive; the CI envelope stays in RUNNER_TEMP.
"""
import os, pathlib, hashlib, json, zipfile, io, sys, importlib.util, inspect
P=pathlib.Path
H=lambda b:hashlib.sha256(b).hexdigest()
QA='62000c84eec28430916e3a7591eadf49dd0a3d20665e3051546300ca0568b635'
WEB='96507a28bf7c44c70321a56c602952b8e2912d320c8ca7fb858bb21512a515af'
BASE='c82eb662b05ec096b6151fdc4e116927aa20eb7a417df514ea57b080acd18e4b'
NAME='LOCAL-232R15CQA-UPDATE-QA-NOT-INSTALL.zip'
M=json.loads(r'''{"artifacts":{"local-web":{"component":"local-web","kind":"web-tree-zip-v1","path":"artifacts/local/web.zip","sha256":"96507a28bf7c44c70321a56c602952b8e2912d320c8ca7fb858bb21512a515af","size_bytes":9605429}},"compatibility":{"allowed_intermediate_pairs":[],"client_build_window":{},"max_stagger_seconds":0,"protocol_window":{}},"created_at":"2026-12-25T18:43:00Z","database":{"local":{"forward_boundary_phase":"db_forward_boundary","migration_dag":["0095_accommodation_itemized_transfers","0096_notification_endpoint_generation","0097_notification_legacy_registration_generation","0098_disaster_print_archive","0099_staff_daily_benefit_rules","0100_staff_consumption_corrections","0101_local_followups_marketing_subscribers"],"rollback_after_boundary":"forbidden"},"public":{"forward_boundary_phase":"db_forward_boundary","migration_dag":[],"rollback_after_boundary":"forbidden"}},"dependency_graph":[],"expires_at":"2027-01-24T00:00:00Z","for_install":false,"format":"sokna-maintenance-release-set-v2.1","install_plan":[{"component":"local-web","mutation":false,"phase":"preflight"},{"component":"local-web","mutation":false,"phase":"stage"},{"component":"local-web","mutation":true,"phase":"activate"}],"mutation_policy":{"guest":"queue","local":"drain_then_block","staff_public":"queue"},"pre_update_backup_policy":{"on_failure":"reject_pre_mutation","recent_local_verified_max_age_seconds":86400,"require_remote_verified_before_db_boundary":false,"required":true,"system_recovery_snapshot_required":true},"production_pass":false,"qa_notes":{"cafe_production_approved":false,"current_web_sha256":"96507a28bf7c44c70321a56c602952b8e2912d320c8ca7fb858bb21512a515af","field_install_verified":false,"installation":"NOT INSTALL","maintenance_contract_sha256":"a3ed2f342c4ee93582abc9cfe295c33d9aec95bdc5fc85710e710d6cdad800b2","operator_install_allowed":false,"qualification_scope":"Exact target Windows/panel/fault acceptance NOT RUN","scope":"QA_ONLY_NOT_INSTALL","source_sha256":"e297f0c7bb5aab55e8026a6a34fbe2e3d5561f75b3c95b04bc6f9a951adef916"},"qualification":{"business_backup_consistency_real_mariadb":false,"canary":false,"clean_machine_remote_restore":false,"failure_matrix_cases_required":308,"failure_matrix_id":"R184_HISTORICAL_R162_MATRIX_PLUS_R185_12_WINDOWS_FAULTS_R186_EXACT_R153_TO_R184_ACTIVATION","real_mariadb":false,"real_public_host":false,"real_windows":false,"recovery_console_web_down":false,"remote_vault_real_host":false},"recovery":{"business_backup_restore":"clean_target_only","disaster_restore":"authority_epoch_reenrollment_required","machine_identity":"fresh_reprovision_required","post_db":"retain_target_updater_forward_recovery_only","pre_db":"rollback_or_discard_allowed","public_reenrollment":"credential_rotation_and_authority_epoch_required"},"release_set_id":"sokna-qa-only-3.0.0-g6.2-workspace.232r15cqa-qa","release_type":"local_only","requirements":{"maintenance_supervisor_min":"0.3.31","update_engine_min":"0.3.31"},"schema_version":"2.1","sequence":202612250001,"signature":null,"status":"QA_ONLY_NOT_INSTALL","supported_baselines":[{"local":{"authority_epoch_policy":"preserved","managed_files":629,"managed_tree_sha256":"538140946bf88eef3cca9450941866890550013b05b18858545c77d98edc9af6","migration_head":"0094_item_sale_discount","release_id":"sokna-local-231hh-n08-retired-history-compat-controlled-20261211","schema_fingerprint":"migration-ledger-sha256-v1:189ba1c5e62d07b4ed949f92b9e611bd17b505a664551afcad694928afb03a1b","version":"3.0.0-g6.2-workspace.231hh-n08-retired-history-compat-20261211"}}],"targets":{"local":{"authority_epoch_policy":"preserved","managed_files":640,"managed_tree_sha256":"181b3b1c3f95c2f5333ed94c90af2189b070cfc4a5ec21474820e39c017ac03a","migration_head":"0101_local_followups_marketing_subscribers","release_id":"sokna-qa-only-3.0.0-g6.2-workspace.232r15cqa-qa","schema_fingerprint":"migration-ledger-sha256-v1:91a6b0a70ab5a6789ca35bf9a393b14aa67c0a038ac3c89e39bdbb6f813e8bee","version":"3.0.0-g6.2-workspace.232r15cqa-qa"}}}''')
def need(ok,why):
    if not ok: raise RuntimeError(why)
def one(s,a,b):
    need(s.count(a)==1,'R15C_FIXTURE_ANCHOR_DRIFT:'+a[:100])
    return s.replace(a,b)
def assemble(web_path,out):
    need(os.environ.get('GITHUB_ACTIONS')=='true','CI_ONLY')
    builder=P(__file__).resolve().parents[2]/'qa-local-public-field-ux-20261202/local-231hf-private-pair/build_local_qa_pair.py'
    spec=importlib.util.spec_from_file_location('existing_builder',builder)
    mod=importlib.util.module_from_spec(spec);spec.loader.exec_module(mod)
    w=web_path.read_bytes()
    need(H(w)==WEB and len(w)==9605429,'EXACT_PRIOR_WEB_DRIFT')
    raw_manifest=mod.J(M)
    need(H(raw_manifest)=='6acc32be611e0c7c69e3e3b304ab3d34640563c160bed28309ba7c1ee403ce05','EXACT_MANIFEST_DRIFT')
    raw=mod.zipbytes({'release-set.json':raw_manifest,'artifacts/local/web.zip':w})
    need(H(raw)==QA and len(raw)==9552654,'EXACT_WORKSPACE_UPDATE_BYTE_PARITY')
    out.mkdir(parents=True,exist_ok=False);(out/NAME).write_bytes(raw)
    print('PASS exact original Workspace Update SHA256 '+QA+'; NOT INSTALL')
def prepare():
    need(os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('RUNNER_OS')=='Windows' and os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted' and os.environ.get('SOKNA_R186_CI_ONLY')=='YES','DISPOSABLE_ONLY')
    ref=P.cwd();native=ref/'native-src';scoped=ref/'scoped-fix';temp=P(os.environ['RUNNER_TEMP']).resolve()
    origin=os.environ['SOKNA_ORIGIN'];fault=os.environ['SOKNA_FAULT']
    need(origin=='HH' and fault in ('none','APACHE_STOPPED','DATABASE_FORWARD_INTENT'),'CASE_NOT_REGISTERED')
    target=P(os.environ['SOKNA_CURRENT_QA_ZIP']);base=P(os.environ['SOKNA_BASELINE_ZIP'])
    need(target.name==NAME and H(target.read_bytes())==QA and H(base.read_bytes())==BASE,'EXACT_TARGET_OR_ORIGIN_PIN')
    need(os.environ['SOKNA_QA_PACKAGE_SHA']==QA and os.environ['SOKNA_BASE_LEDGER']=='94','ENVIRONMENT_PINS')
    sys.path.insert(0,str(scoped/'release-ops/qa-local-public-field-ux-20261202/native-qa-plan'))
    import controlled_panel_evidence as policy
    old,ow=policy.manifest(base.read_bytes());m,w=policy.manifest(target.read_bytes())
    need(m==M and H(w)==WEB and m['supported_baselines']==[{'local':old['targets']['local']}],'MANIFEST_IDENTITY')
    need(policy.tree(policy.zmap(w))==m['targets']['local']['managed_tree_sha256'],'WEB_TREE')
    sql=lambda d:{n:v for n,v in policy.zmap(d).items() if n.startswith('database/migrations/') and n.endswith('.sql')}
    o,t=sql(ow),sql(w)
    need(len(o)==94 and len(t)==101 and all(t.get(n)==v for n,v in o.items()),'APPEND_ONLY_SQL')
    need(sorted(P(n).stem for n in set(t)-set(o))==m['database']['local']['migration_dag'],'EXACT_SEVEN_MIGRATIONS')
    need(all(old[k]==m[k] for k in ('requirements','recovery','pre_update_backup_policy','install_plan','dependency_graph','mutation_policy','compatibility')),'HISTORICAL_ENGINE_CONTRACT_DRIFT')
    ev=ref/'r15c-origin-evidence'
    br=(ev/'matrix-receipt.json').read_bytes();pr=(ev/'maintenance-source-receipt.json').read_bytes()
    need(H(br)=='7a757bad38f2b121a9c60a033fb7f3c8945d7186ff5ea51a7dea56c78571a424' and H(pr)=='0590779299d0e58fe9a0b81b9b6db19ec010a4a348b789e54a332f5de0ac5d5c','ORIGINAL_ORIGIN_RECEIPTS_DRIFT')
    bj,pj=json.loads(br),json.loads(pr)
    need(bj['status']=='PASS' and bj['origin']=='HH' and bj['migrations']==100 and bj['independent_restore'] is True and bj['actual_panel_activation_tested'] is True and bj['distribution_authorized'] is False,'HISTORICAL_ORIGIN_SCOPE')
    need(pj['maintenance_version']=='0.3.31' and pj['published_exe_binary_tested'] is True and pj['exact_source_bytes'] is True and pj['distribution_authorized'] is False,'HISTORICAL_PAIR_SCOPE')
    # Reuse the C76 fixture preparation from the pinned archived checkout.
    fixture=scoped/'release-ops/qa-local-public-field-ux-20261202/scm-ops-c02/next-c21/local-c76-232b-supervisor-native.py'
    s=fixture.read_text(encoding='utf-8')
    start=s.index("p=scoped/'release-ops/qa-local-public-field-ux-20261202/native-qa-plan/prepare_local_native_bridge.py'")
    end=s.index('# Reuse the same native host, but discard all component bridge/activation')
    s=s[start:end]
    s=one(s,"'migration_count':100","'migration_count':101")
    s=one(s,"matrix=[{'origin':'HH','fault':f} for f in ('none',)]","matrix=[{'origin':'HH','fault':os.environ['SOKNA_FAULT']}]")
    scope=dict(globals(),ref=ref,native=native,scoped=scoped,temp=temp,policy=policy,old=old,m=m,w=w,target=target,base=base,origin=origin,ts=QA,ws=WEB,origins={'HH':old['targets']['local']},catalog={'HH':{'sha256':BASE,'ledger':94}})
    exec(compile(s,str(fixture),'exec'),scope)
    # Seed a real customer ledger entry using the old product service, in addition
    # to the C76 fixture's partial settlement, pending print, media and accounts.
    boot=ref/'qa/checkpoint59/bootstrap.php'
    bs=boot.read_text(encoding='utf-8')
    bs+=r'''
$qaPeriod=(int)$pdo->query("SELECT financial_period_id FROM settlement_records WHERE id=".(int)$r['settlement_id'])->fetchColumn();
if($qaPeriod<1)throw new RuntimeException('R15C_PERIOD_WITNESS_MISSING');
$qaCustomer=$core->subscribers()->create(['name'=>'R15C synthetic customer','mobile'=>'09000000151','active'=>true],$actor);
$pdo->beginTransaction();
$qaEntry=$core->subscribers()->insertLedgerTx((int)$qaCustomer['id'],'invoice',235000,(int)$actor['id'],$qaPeriod,null,null,'R15C synthetic witness',null,null,'qa-r15c-subscriber-balance');
$pdo->commit();
if((int)$qaEntry['balance_after']!==235000)throw new RuntimeException('R15C_CUSTOMER_BALANCE_SEED');
'''
    boot.write_text(bs,encoding='utf-8')
    # Keep the canonical negative gate for the EXACT original quarantined ZIP.
    # Split the pre-existing QA bridge case so its only action is the negative
    # admission check in its own root. Actual stage/activation uses the canonical
    # coordinator on the already established disposable CI envelope policy.
    harness=native/'qa/sokna-r186/R186Harness.cs'
    h=harness.read_text(encoding='utf-8')
    h=one(h,'case "qa-bridge-stage":','case "qa-only-admission":')
    lo=h.index('            var source=args[7];')
    hi=h.index('            Console.WriteLine("QA_REAL_BRIDGE_STAGE_PASS_NO_INSTALL_AUTHORIZATION");',lo)+len('            Console.WriteLine("QA_REAL_BRIDGE_STAGE_PASS_NO_INSTALL_AUTHORIZATION");')
    h=h[:lo]+'            Console.WriteLine("PASS EXACT QUARANTINE REFUSAL ONLY");'+h[hi:]
    # C76 fixture has already pinned the generated harness identities to 0.3.31.
    need('"0.3.27","0.3.27"' not in h,'HARNESS_MAINTENANCE_VERSION')
    harness.write_text(h,encoding='utf-8')
    # Existing historical controlled envelope is strictly CI-only. No target
    # qualification is asserted by this evidence; no wrapper is uploaded.
    proof={'scope':'R15C exact QA quarantine plus historical engine only; disposable native test pending','origin_bridge_sha256':H(br),'maintenance_source_receipt_sha256':H(pr),'original_quarantine_sha256':QA,'exact_web_sha256':WEB,'distribution_authorized':False,'target_acceptance':'NOT_RUN','fault':fault}
    policy.QA=QA;policy.PARENT=BASE;policy.WEB=WEB;policy.CORE='a72325a1828b019cecdb71d7e72e98c6df0797a0'
    f=inspect.getsource(policy.controlled_bytes)
    f=one(f,'six component receipts','historical HH origin receipt; exact R15C native acceptance pending')
    exec(compile(f,'existing_disposable_policy','exec'),policy.__dict__)
    lab=policy.controlled_bytes(m,w,old,H(policy.J(proof)));digest=H(lab)
    lm,lw=policy.manifest(lab)
    need(lw==w and lm['targets']==m['targets'] and lm['artifacts']==m['artifacts'] and lm['supported_baselines']==m['supported_baselines'] and lm['signature'] is None,'CONTROLLED_FIXTURE_IDENTITY')
    need(lm['qa_notes']['controlled_candidate_ci_only'] is True and lm['qa_notes']['distribution_authorized'] is False and lm['qa_notes']['operator_install_allowed'] is False,'CONTROLLED_FIXTURE_SCOPE')
    dest=temp/'r15c-controlled-ci';dest.mkdir(exist_ok=False)
    (dest/'LOCAL-R15C-CONTROLLED-CI-ONLY.zip').write_bytes(lab)
    ps=temp/'native-matrix.ps1';q=ps.read_text(encoding='utf-8')
    q=one(q," $args=@($root,$baseline,$target,$engine,$fault,$pack)",r'''
 $qaArgs=@($root,$baseline,$target,$engine,$fault,$pack)
 Run $harness (@('qa-only-admission')+$qaArgs)
 $controlled=Join-Path $env:RUNNER_TEMP 'r15c-controlled-ci/LOCAL-R15C-CONTROLLED-CI-ONLY.zip'
 Need ((Get-FileHash $controlled -Algorithm SHA256).Hash.ToLowerInvariant()-ceq'DIGEST') 'R15C_CONTROLLED_FIXTURE_SHA'
 $args=@($root,$baseline,$target,$engine,$fault,$controlled)
'''.replace('DIGEST',digest))
    q=one(q," Run $harness (@('qa-bridge-stage')+$args+@((Join-Path $lab 'exact-target-web')))"," Run $harness (@('prepare')+$args)")
    q=one(q,"    Run $harness (@('activate')+$args)","    Run $harness (@('panel-activate')+$args)")
    q=one(q," Run dotnet @('publish','windows/maintenance/src/Sokna.Maintenance.UpdateEngine/Sokna.Maintenance.UpdateEngine.csproj','-c','Release','-r','win-x64','--self-contained','false','-o',(Join-Path $build 'engine'))"," # Exact published engine is already pinned; no replacement build.")
    q=one(q,"$engine=Join-Path $build 'engine/SoknaMaintenanceUpdateEngine.exe'","$engine=$env:SOKNA_FIXED_ENGINE")
    q=one(q,"SELECT * FROM subscriber_ledger ORDER BY id;","SELECT id,name,mobile,mobile_normalized,active,created_by_user_id,updated_by_user_id,created_at,updated_at FROM subscribers ORDER BY id; SELECT * FROM subscriber_ledger ORDER BY id;")
    q=one(q," Need ((AccountDigest 'sokna_r3_independent_restore')-ceq$accountBefore) 'RESTORED_ACCOUNT_ROWS_CHANGED'",r'''
 Need ((AccountDigest 'sokna_r3_independent_restore')-ceq$accountBefore) 'RESTORED_ACCOUNT_ROWS_CHANGED'
 foreach($schema in @('sokna_r186_exact','sokna_r3_independent_restore')){
  $balance=& $mysql --no-defaults --protocol=tcp --host=127.0.0.1 "--port=$dbPort" --user=root --skip-column-names "--execute=SELECT balance_after FROM $schema.subscriber_ledger WHERE idempotency_key='qa-r15c-subscriber-balance';"
  Need ($LASTEXITCODE-eq0 -and [string]$balance-eq'235000') 'R15C_CUSTOMER_BALANCE_CHANGED'
 }
 if($forward){
  $archived=& $mysql --no-defaults --protocol=tcp --host=127.0.0.1 "--port=$dbPort" --user=root --skip-column-names "--execute=SELECT COUNT(*) FROM sokna_r186_exact.subscribers WHERE mobile_normalized='09000000151' AND active=1 AND archived_at IS NULL;"
  Need ($LASTEXITCODE-eq0 -and [string]$archived-eq'1') 'R15C_CUSTOMER_ARCHIVE_DEFAULT_CHANGED'
 }
''')
    q=one(q,'package_admission_tested=$false;component_bridge_only=$true',"package_admission_tested=$true;component_bridge_only=($fault-ne'none');exact_quarantine_refusal=$true;controlled_fixture_sha256='"+digest+"';customer_balance_preserved=$true;exact_engine_path_pinned=$true")
    q=one(q,'actual_panel_activation_tested=$false;quarantine_stage_rejected=$true',"actual_panel_activation_tested=($fault-eq'none');quarantine_stage_rejected=$true")
    ps.write_text(q,encoding='utf-8')
    need(H(target.read_bytes())==QA,'ORIGINAL_QA_MUTATED')
    print('PASS exact original QA input and isolated native fixture prepared; no activation claim')
if __name__=='__main__':
    if len(sys.argv)==4 and sys.argv[1]=='--assemble':assemble(P(sys.argv[2]),P(sys.argv[3]))
    elif len(sys.argv)==1:prepare()
    else:raise SystemExit('usage: --assemble WEB OUT or no arguments in disposable Windows CI')
