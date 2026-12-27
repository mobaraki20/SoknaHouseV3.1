#!/usr/bin/env python3
"""Exact R15C QA quarantine refusal plus disposable operator-upload panel canary and clone migration.
The original QA archive stays quarantined; only the separately assembled owner-controlled envelope is admitted to this disposable native canary.
No production or distribution authorization.
"""
import os, pathlib, hashlib, json, zipfile, io, sys, importlib.util
P=pathlib.Path
H=lambda b:hashlib.sha256(b).hexdigest()
QA='62000c84eec28430916e3a7591eadf49dd0a3d20665e3051546300ca0568b635'
WEB='96507a28bf7c44c70321a56c602952b8e2912d320c8ca7fb858bb21512a515af'
BASE='7b65201171ed263481a0b6c751e442c21774acfabaed5ba0c5b6ec4baa992093'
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
    need(bool(origin) and fault == 'none','CASE_NOT_REGISTERED')
    target=P(os.environ['SOKNA_CURRENT_QA_ZIP']);base=P(os.environ['SOKNA_BASELINE_ZIP'])
    qa_sha=H(target.read_bytes())
    web_sha=None
    expected_base=os.environ.get('SOKNA_BASELINE_SHA256',BASE)
    need(target.name==os.environ['SOKNA_QA_PACKAGE_NAME'] and qa_sha==os.environ['SOKNA_QA_PACKAGE_SHA'] and H(base.read_bytes())==expected_base,'EXACT_TARGET_OR_ORIGIN_PIN')
    base_ledger=int(os.environ['SOKNA_BASE_LEDGER']);target_ledger=int(os.environ['SOKNA_TARGET_LEDGER'])
    need(os.environ['SOKNA_QA_PACKAGE_SHA']==qa_sha and base_ledger>0 and target_ledger>=base_ledger and os.environ['SOKNA_TARGET_VERSION']!='','ENVIRONMENT_PINS')
    sys.path.insert(0,str(scoped/'release-ops/qa-local-public-field-ux-20261202/native-qa-plan'))
    import controlled_panel_evidence as policy
    old,ow=policy.manifest(base.read_bytes());m,w=policy.manifest(target.read_bytes())
    web_sha=H(w)
    need(m['format']=='sokna-maintenance-release-set-v2.1' and m['schema_version']=='2.1' and m['release_type']=='local_only' and m['status']=='QA_ONLY_NOT_INSTALL' and m['for_install'] is False and m['production_pass'] is False and m['signature'] is None and m['targets']['local']['version']==os.environ['SOKNA_TARGET_VERSION'] and m['artifacts']['local-web']['sha256']==web_sha and m['qa_notes']['source_sha256']==os.environ['SOKNA_SOURCE_ARCHIVE_SHA'] and m['supported_baselines']==[{'local':old['targets']['local']}],'MANIFEST_IDENTITY')
    need(policy.tree(policy.zmap(w))==m['targets']['local']['managed_tree_sha256'],'WEB_TREE')
    sql=lambda d:{n:v for n,v in policy.zmap(d).items() if n.startswith('database/migrations/') and n.endswith('.sql')}
    o,t=sql(ow),sql(w)
    need(len(o)==base_ledger and len(t)==target_ledger and all(t.get(n)==v for n,v in o.items()),'APPEND_ONLY_SQL')
    added=sorted(P(n).stem for n in set(t)-set(o))
    need(added==m['database']['local']['migration_dag'],'EXACT_TARGET_MIGRATION_DAG')
    need(all(old[k]==m[k] for k in ('requirements','recovery','pre_update_backup_policy','install_plan','dependency_graph','mutation_policy','compatibility')),'HISTORICAL_ENGINE_CONTRACT_DRIFT')
    ev=ref/'r15c-origin-evidence'
    br=(ev/'matrix-receipt.json').read_bytes();pr=(ev/'maintenance-source-receipt.json').read_bytes()
    bj,pj=json.loads(br),json.loads(pr)
    if origin=='HH':
        need(bj['status']=='PASS' and bj['origin']=='HH' and bj['migrations']==base_ledger+6
             and bj['independent_restore'] is True and bj['actual_panel_activation_tested'] is True
             and bj['distribution_authorized'] is False,'HISTORICAL_ORIGIN_SCOPE')
    else:
        need(bj['status']=='PASS' and bj.get('target_tree_sha256')==old['targets']['local']['managed_tree_sha256']
             and bj.get('migrations')==base_ledger and bj.get('independent_restore') is True
             and bj.get('actual_panel_activation_tested') is True and bj.get('distribution_authorized') is False,
             'PREVIOUS_OWNER_TARGET_ORIGIN_SCOPE')
    need(pj['maintenance_version']=='0.3.31' and pj['published_exe_binary_tested'] is True and pj['exact_source_bytes'] is True and pj['distribution_authorized'] is False,'HISTORICAL_PAIR_SCOPE')
    qual_path=temp/'r15c-origin-evidence'/'qualification-evidence.json'
    hist_path=temp/'r15c-origin-evidence'/'historical-engine-reuse.json'
    qual=json.loads(qual_path.read_text(encoding='utf-8-sig'))
    hist=json.loads(hist_path.read_text(encoding='utf-8-sig'))
    need(qual.get('status')=='PASS_PRECANARY_QUALIFICATION_EVIDENCE' and hist.get('status')=='PASS','R15C_PRECANARY_EVIDENCE')
    need(qual['qualification']['failure_matrix_cases_required']==308 and qual['candidate_sha256']==qa_sha and qual['web_sha256']==web_sha,'R15DQB_MATRIX_REUSE_SCOPE')
    controlled_path=P(os.environ['SOKNA_OWNER_INSTALLABLE_PACKAGE'])
    need(controlled_path.is_file() and not controlled_path.is_symlink(),'OWNER_INSTALLABLE_PACKAGE_MISSING')
    controlled_sha=H(controlled_path.read_bytes())
    controlled_manifest,controlled_web=policy.manifest(controlled_path.read_bytes())
    need(controlled_manifest['status']=='CONTROLLED_LOCAL_OWNER_INSTALLABLE_FIELD_ACCEPTANCE_PENDING'
         and controlled_manifest['for_install'] is True and controlled_manifest['production_pass'] is True
         and controlled_manifest['signature'] is None and controlled_manifest['qualification']['canary'] is True
         and controlled_manifest['qa_notes']['operator_install_allowed'] is True
         and controlled_manifest['qa_notes']['distribution_authorized'] is True
         and controlled_manifest['qa_notes']['cafe_production_approved'] is False
         and controlled_manifest['qa_notes']['production_deployment_authorized'] is False
         and controlled_web==w and controlled_manifest['targets']['local']['version']==m['targets']['local']['version'],
         'OWNER_INSTALLABLE_PACKAGE_MANIFEST_INVALID')
    controlled_receipt={'status':'CONTROLLED_LOCAL_OWNER_INSTALLABLE_FIELD_ACCEPTANCE_PENDING',
        'candidate_sha256':controlled_sha,'qa_candidate_sha256':qa_sha,'web_sha256':web_sha,
        'target_version':m['targets']['local']['version'],'qualification':controlled_manifest['qualification'],
        'distribution_authorized':True,'owner_installable':True,'live_cafe_installation':False,
        'production_authorized':False,'field_install_verified':False}
    (temp/'r15c-controlled-package.json').write_text(json.dumps(controlled_receipt,indent=2)+'\n',encoding='utf-8')
    # Reuse the C76 fixture preparation from the pinned archived checkout.
    fixture=scoped/'release-ops/qa-local-public-field-ux-20261202/scm-ops-c02/next-c21/local-c76-232b-supervisor-native.py'
    s=fixture.read_text(encoding='utf-8')
    start=s.index("p=scoped/'release-ops/qa-local-public-field-ux-20261202/native-qa-plan/prepare_local_native_bridge.py'")
    end=s.index('# Reuse the same native host, but discard all component bridge/activation')
    s=s[start:end]
    s=one(s,"'migration_count':100",f"'migration_count':{target_ledger}")
    s=one(s,"matrix=[{'origin':'HH','fault':f} for f in ('none',)]","matrix=[{'origin':origin,'fault':os.environ['SOKNA_FAULT']}]")
    scope=dict(globals(),ref=ref,native=native,scoped=scoped,temp=temp,policy=policy,old=old,m=m,w=w,target=target,base=base,origin=origin,ts=qa_sha,ws=web_sha,origins={origin:old['targets']['local']},catalog={origin:{'sha256':H(base.read_bytes()),'ledger':base_ledger}})
    exec(compile(s,str(fixture),'exec'),scope)
    # Seed via the service's own PDO, not the independent observation PDO.
    boot=ref/'qa/checkpoint59/bootstrap.php'
    bs=boot.read_text(encoding='utf-8')
    bs+=r'''
try {
    $qaPeriod=(int)$pdo->query("SELECT financial_period_id FROM settlement_records WHERE id=".(int)$r['settlement_id'])->fetchColumn();
    if($qaPeriod<1)throw new RuntimeException('R15C_PERIOD_WITNESS_MISSING');
    $qaCustomer=$core->subscribers()->create(['name'=>'R15C synthetic customer','mobile'=>'09000000151','active'=>true],$actor);
    $qaDb=$core->database();
    $qaDb->beginTransaction();
    $qaEntry=$core->subscribers()->insertLedgerTx((int)$qaCustomer['id'],'invoice',235000,(int)$actor['id'],$qaPeriod,null,null,'R15C synthetic witness',null,null,'qa-r15c-subscriber-balance');
    $qaDb->commit();
    if((int)$qaEntry['balance_after']!==235000)throw new RuntimeException('R15C_CUSTOMER_BALANCE_SEED');
    echo "PASS R15C_CUSTOMER_FIXTURE_SEEDED\n";
} catch (\Throwable $e) {
    if(isset($qaDb) && $qaDb->inTransaction())$qaDb->rollBack();
    fwrite(STDERR,'R15C_CUSTOMER_FIXTURE_FAILED_'.preg_replace('/[^A-Z0-9_]/','_',strtoupper(get_class($e))).PHP_EOL);
    throw new RuntimeException('R15C_CUSTOMER_FIXTURE_FAILED');
}
'''
    boot.write_text(bs,encoding='utf-8')
    # Preserve the original native Supervisor harness commands; add one exact QA-only negative admission case.
    h=native/'qa/sokna-r186/R186Harness.cs'
    hs=h.read_text(encoding='utf-8')
    hs=hs.replace('"0.3.27","0.3.27"','"0.3.31","0.3.31"')
    qa_case = r'''case "qa-admission":
{
    var qaArchive=args[6];
    var actualSha=Convert.ToHexString(SHA256.HashData(File.ReadAllBytes(qaArchive))).ToLowerInvariant();
    if(actualSha!="__R15DQB_PACKAGE_SHA__")throw new InvalidDataException("R15DQB_EXACT_QA_SHA");
    Directory.CreateDirectory(paths.InboxRoot);
    if(File.Exists(paths.InstalledReleaseIdentityPath))throw new InvalidDataException("R15C_EXPECT_FRESH_NATIVE_FIXTURE");
    AtomicFile.WriteJson(paths.InstalledReleaseIdentityPath,new InstalledReleaseIdentity(baseline,null,"0.3.31","0.3.31",null,null));
    new SecretStore(paths).EnsureKeys();
    var identitySha=Convert.ToHexString(SHA256.HashData(File.ReadAllBytes(paths.InstalledReleaseIdentityPath)));
    var inbox=Path.Combine(paths.InboxRoot,actualSha+".zip");File.Copy(qaArchive,inbox);
    var qaPreflight=new SupervisorLocalPackagePreflightCoordinator(paths,operations,journal,state).Verify(actualSha+".zip","user:1","r15c-preflight-"+suffix);
    File.WriteAllText(Path.Combine(Environment.GetEnvironmentVariable("RUNNER_TEMP")!,"r15c-qaPreflight.json"),JsonSerializer.Serialize(qaPreflight.Operation,AtomicFile.JsonOptions));
    if(qaPreflight.Operation.State!="verified" || qaPreflight.Receipt is null || qaPreflight.Receipt.Verification.PackageSha256!=actualSha || qaPreflight.Receipt.Verification.ExactBaselineVerified!=true || !qaPreflight.Receipt.Verification.ArtifactIntegrityVerified || qaPreflight.Receipt.Verification.PanelActivationReady || qaPreflight.Receipt.Verification.StagePerformed || qaPreflight.Receipt.Verification.ActivationPerformed || qaPreflight.Receipt.Verification.DatabaseMutationPerformed)throw new InvalidDataException("R15C_REAL_SUPERVISOR_PREFLIGHT_NOT_VERIFIED");
    string rejection="";
    try{_ = new SupervisorLocalReleaseStageCoordinator(paths,operations,journal,state).Stage(qaPreflight.Operation.OperationId,"user:1","r15c-stage-"+suffix);}
    catch(InvalidDataException ex){if(ex.Message is "LEGACY_RELEASE_NOT_QUALIFIED_FOR_INSTALL" or "RELEASE_SET_NOT_INSTALLABLE_STAGE_FORBIDDEN")rejection=ex.Message;else throw;}
    if(rejection=="" || Directory.Exists(paths.StagingRoot) || File.Exists(paths.ReleaseSequenceStatePath) || Directory.Exists(target) || identitySha!=Convert.ToHexString(SHA256.HashData(File.ReadAllBytes(paths.InstalledReleaseIdentityPath))))throw new InvalidDataException("R15C_STAGE_OR_IDENTITY_MUTATION");
    File.WriteAllText(Path.Combine(Environment.GetEnvironmentVariable("RUNNER_TEMP")!,"quarantine-admission-receipt.json"),JsonSerializer.Serialize(new{status="PASS",package_sha256=actualSha,origin=baseline.Version,preflight_state=qaPreflight.Operation.State,exact_physical_baseline_verified=true,stage_rejected=true,stage_reason=rejection,stage_or_sequence_created=false,actual_panel_activation_tested=false,distribution_authorized=false},AtomicFile.JsonOptions));
    Console.WriteLine("PASS R15C QA candidate exact quarantine refusal");
    break;
}
'''
    needle='switch(command)\n{'
    need(hs.count(needle)==1,'R186_HARNESS_SWITCH_ANCHOR')
    qa_case=qa_case.replace('__R15DQB_PACKAGE_SHA__',qa_sha)
    hs=hs.replace(needle,needle+'\n'+qa_case)
    activation_anchor='var replay=execution.ReserveActivation(stageId,"user:1",activateKey);\n        if(!replay.Reconciled || replay.Operation.OperationId!=committed.Operation.OperationId)\n            throw new InvalidDataException("U01_IDEMPOTENCY_REPLAY_FAILED");'
    activation_receipt=r'''
        var packageSha=Convert.ToHexString(SHA256.HashData(File.ReadAllBytes(args[6]))).ToLowerInvariant();
        File.WriteAllText(Path.Combine(Environment.GetEnvironmentVariable("RUNNER_TEMP")!,"r15c-activation-core-receipt.json"),JsonSerializer.Serialize(new {status="PASS",candidate_sha256=packageSha,target_version=version,baseline_version=baseline.Version,stage_id=stageId,operation_id=committed.Operation.OperationId,database_mutation_performed=committed.Operation.DatabaseMutationPerformed,activation_performed=committed.Operation.ActivationPerformed,idempotent_replay=true,distribution_authorized=false,live_cafe_installation=false},AtomicFile.JsonOptions));
        File.WriteAllText(Path.Combine(Environment.GetEnvironmentVariable("RUNNER_TEMP")!,"r15c-activation-full-receipt.json"),JsonSerializer.Serialize(new { operation=committed.Operation, created=committed.Created, reconciled=replay.Reconciled },AtomicFile.JsonOptions));
'''
    need(hs.count(activation_anchor)==1,'R186_PANEL_ACTIVATION_RECEIPT_ANCHOR')
    hs=hs.replace(activation_anchor,activation_anchor+activation_receipt)
    h.write_text(hs,encoding='utf-8')
    # Independent clone test: exact target SQL and the product's unmodified
    # Migrations service, in a third disposable schema; original and restored
    # baseline databases remain at 94. This is not a package activation.
    helper=temp/'r15c-clone-migration.php'
    clone_php=r'''<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('RUNNER_OS')!=='Windows'||getenv('SOKNA_R186_CI_ONLY')!=='YES')throw new RuntimeException('R15C_CLONE_CI_ONLY');
[$_, $web,$root,$port,$receipt]=array_pad($argv,5,'');
$rootReal=realpath($root);$tempReal=realpath((string)getenv('RUNNER_TEMP'));
if(!$rootReal||!$tempReal||stripos($rootReal,$tempReal.DIRECTORY_SEPARATOR)!==0||!is_file($root.'/.r15c-clone-only')||realpath($web)!==realpath($root.'/Web')||!ctype_digit($port))throw new RuntimeException('R15C_CLONE_ROOT_GUARD');
try{
    require_once $web.'/bootstrap.php';
    $cfg=['db'=>['host'=>'127.0.0.1','port'=>$port,'name'=>'sokna_r15c_migration_trial','user'=>'root','pass'=>'','charset'=>'utf8mb4'],'app'=>['data_dir'=>$root.'/Data']];
    $pdo=\Sokna\Local\Core\Database::connect(new \Sokna\Local\Core\Config($cfg));
    if($pdo->query('SELECT DATABASE()')->fetchColumn()!=='sokna_r15c_migration_trial')throw new RuntimeException('R15C_CLONE_SCHEMA_GUARD');
    $baseLedger=(int)getenv('SOKNA_BASE_LEDGER');$targetLedger=(int)getenv('SOKNA_TARGET_LEDGER');
    $before=(int)$pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
    if($before!==$baseLedger)throw new RuntimeException('LOCAL_CLONE_ORIGIN_LEDGER');
    $migrator=new \Sokna\Local\Core\Migrations($pdo,$web.'/database/migrations');
    $applied=$migrator->migrate();
    $expected=json_decode((string)getenv('SOKNA_EXPECTED_MIGRATION_DAG'),true,512,JSON_THROW_ON_ERROR);
    if(!is_array($expected)||$applied!==$expected||(int)$pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn()!==$targetLedger||$migrator->migrate()!==[])throw new RuntimeException('LOCAL_CLONE_MIGRATION_LEDGER');
    $r=['status'=>'PASS','scope'=>'ISOLATED_DATABASE_CLONE_MIGRATION_ONLY','package_sha256'=>'__R15DQB_PACKAGE_SHA__','before'=>$baseLedger,'after'=>$targetLedger,'applied'=>$applied,'reapply_noop'=>true,'active_database_mutated'=>false,'activation_tested'=>false,'distribution_authorized'=>false];
    file_put_contents($receipt,json_encode($r,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
    echo "PASS isolated clone migration ledger transition and no-op reapply\n";
}catch(\Throwable $e){
    fwrite(STDERR,'R15C_CLONE_FAILED_'.preg_replace('/[^A-Z0-9_]/','_',strtoupper(get_class($e))).PHP_EOL);
    throw $e;
}
'''.replace('__R15DQB_PACKAGE_SHA__',qa_sha)
    helper.write_text(clone_php.replace('__R15DQB_PACKAGE_SHA__',qa_sha),encoding='utf-8')
    ps=temp/'native-matrix.ps1'
    q=ps.read_text(encoding='utf-8')
    # Bind the reused R301-labelled runner's exact package pin to this QA
    # candidate. This is a harness input pin, not a product admission change.
    pack_lines=[(i,line) for i,line in enumerate(q.splitlines(keepends=True)) if line.lstrip().startswith('$pack=')]
    need(len(pack_lines)==1,'R15DQB_NATIVE_MATRIX_PACK_BINDING_COUNT')
    pack_index,pack_line=pack_lines[0]
    if '$env:SOKNA_R301_CANDIDATE_ZIP' in pack_line:
        pack_line=pack_line.replace('$env:SOKNA_R301_CANDIDATE_ZIP','$env:SOKNA_MATRIX_TARGET_ZIP')
    need('$pack=$env:SOKNA_MATRIX_TARGET_ZIP' in pack_line.strip(),
         'R15DQB_NATIVE_MATRIX_PACK_BINDING_SOURCE')
    qlines=q.splitlines(keepends=True)
    qlines[pack_index]=pack_line
    q=''.join(qlines)
    pin_marker="'R301_EXACT_PACKAGE_SHA_INVALID'"
    pin_lines=[line for line in q.splitlines(keepends=True) if pin_marker in line]
    need(len(pin_lines)==1,'R15DQB_NATIVE_MATRIX_PACKAGE_PIN_ANCHOR')
    pin_line=pin_lines[0]
    pin_parts=pin_line.split("'")
    pin_hashes=[part for part in pin_parts if len(part)==64 and all(c in '0123456789abcdef' for c in part)]
    need(len(pin_hashes)==1,'R15DQB_NATIVE_MATRIX_PACKAGE_PIN_FORMAT')
    q=q.replace(pin_line,pin_line.replace(pin_hashes[0],qa_sha))
    need(qa_sha in next(line for line in q.splitlines() if pin_marker in line)
         and 'SOKNA_MATRIX_TARGET_ZIP' in q
         and len([line for line in q.splitlines() if line.strip()=='$pack=$env:SOKNA_MATRIX_TARGET_ZIP'])==1
         and m['targets']['local']['version'] in q
         and m['targets']['local']['managed_tree_sha256'] in q
         and m['targets']['local']['migration_head'] in q
         and H(base.read_bytes()) in q,
         'R15DQB_NATIVE_MATRIX_EXACT_INPUT_BINDING')

    # Keep the PHP bootstrap failure diagnosable without exporting raw logs,
    # credentials, or full host paths from the disposable Windows runner.
    boot_start=q.index(" Push-Location (Split-Path -Parent $php)")
    boot_end=q.index(" Write-Host ('R278_PHP_BOOTSTRAP_BINDING",boot_start)
    need(boot_start>=0 and boot_end>boot_start and q.count(" Push-Location (Split-Path -Parent $php)")==1,
         "PHP_BOOTSTRAP_DIAGNOSTIC_ANCHOR")
    q=q[:boot_start]+r'''
 Push-Location (Split-Path -Parent $php)
 try {
   $bootstrapOutput=@(& $php -c php.ini $bootstrap $old $root "$dbPort" 2>&1 | ForEach-Object { [string]$_ })
   $bootstrapExit=$LASTEXITCODE
 } finally { Pop-Location }
 Write-Host ('R278_PHP_BOOTSTRAP_EXIT '+$bootstrapExit)
 if($bootstrapExit -ne 0){
   $diag=New-Object 'System.Collections.Generic.List[string]'
   $diag.Add("bootstrap_exit=$bootstrapExit")
   $v=@(& $php -c php.ini -v 2>&1 | Select-Object -First 1)
   $diag.Add("php_version="+([string]($v|Select-Object -First 1)))
   $mods=@(& $php -c php.ini -m 2>$null | ForEach-Object { ([string]$_).Trim() } | Where-Object { $_ -match '^[A-Za-z0-9_]+$' })
   $diag.Add("php_modules="+($mods -join ','))
   $required=@('PDO','pdo_mysql','mbstring','zip','sodium','fileinfo','gd','curl','openssl')
   $missing=@($required | Where-Object { $_ -notin $mods })
   $diag.Add("missing_required_modules="+($missing -join ','))
   $lint=@(& $php -c php.ini -l $bootstrap 2>&1 | ForEach-Object { [string]$_ })
   $lintExit=$LASTEXITCODE
   $diag.Add("bootstrap_lint_exit=$lintExit")
   $lintText=($lint -join ' ')
   if($lintText.Length -gt 500){$lintText=$lintText.Substring(0,500)}
   $diag.Add("bootstrap_lint="+$lintText)
   $interesting=@($bootstrapOutput | Where-Object { $_ -match '(?i)(fatal error|uncaught|exception|sqlstate|warning|parse error|call to undefined|could not find|failed|not found|denied|extension)' } | Select-Object -Last 8)
   if($interesting.Count -eq 0){$interesting=@($bootstrapOutput | Where-Object { -not [string]::IsNullOrWhiteSpace($_) } | Select-Object -Last 5)}
   foreach($line in $interesting){
     $safe=[string]$line
     foreach($path in @($lab,$root,$old,$env:RUNNER_TEMP)){
       if($path){$safe=$safe.Replace([string]$path,'<TEMP>')}
     }
     $safe=[regex]::Replace($safe,'(?i)(password|passwd|pass|token|secret|credential)\s*([=:])\s*[^,\s;]+','$1$2<redacted>')
     if($safe.Length -gt 500){$safe=$safe.Substring(0,500)}
     $diag.Add("php_error="+$safe)
   }
   $diag | Set-Content (Join-Path $env:RUNNER_TEMP 'php-bootstrap-safe-diagnostic.txt') -Encoding utf8NoBOM
   Write-Host ('R278_PHP_BOOTSTRAP_SAFE_DIAGNOSTIC '+($diag -join ' | '))
 }
 Need ($bootstrapExit -eq 0) 'PHP_BOOTSTRAP_FAILED'
'''+q[boot_end:]
    a=q.index(" Expand-Archive (Join-Path $expanded 'artifacts/local/web.zip')")
    b=q.index(" $after=Invoke-WebRequest",a)
    q=q[:a]+r'''
 Run $harness (@('qa-admission')+$args)
 $canaryPackage=$env:SOKNA_OWNER_INSTALLABLE_PACKAGE
 Need (Test-Path -LiteralPath $canaryPackage) 'R15C_CONTROLLED_OPERATOR_CANARY_PACKAGE_MISSING'
 $canaryArgs=@($root,$baseline,$target,$engine,'none',$canaryPackage)
 function Get-WebTreeDigest([string]$Path) {
   $items=@(Get-ChildItem -LiteralPath $Path -Recurse -File | Sort-Object FullName)
   $rows=@(foreach($item in $items) {
     $relative=$item.FullName.Substring($Path.Length).TrimStart([char[]]@([char]92,[char]47))
     $digest=(Get-FileHash -LiteralPath $item.FullName -Algorithm SHA256).Hash.ToLowerInvariant()
     "$relative$([char]0)$digest"
   })
   $raw=[Text.Encoding]::UTF8.GetBytes([string]::Join([Environment]::NewLine,[string[]]$rows))
   return ([Convert]::ToHexString([Security.Cryptography.SHA256]::HashData($raw))).ToLowerInvariant()
 }
 $activeTreeBeforeStage=Get-WebTreeDigest (Join-Path $root 'Web')
 Run $harness (@('prepare')+$canaryArgs)
 $activeAfterStage=(Get-Content (Join-Path $root 'Web/VERSION.txt') -Raw).Trim()
 $activeTreeAfterStage=Get-WebTreeDigest (Join-Path $root 'Web')
 Need ($activeAfterStage -ceq $oldVersion -and $activeTreeAfterStage -ceq $activeTreeBeforeStage) 'R15C_STAGE_MUTATED_ACTIVE_WEB'
 Run $harness (@('panel-activate')+$canaryArgs)
 $targetInfo=Get-Content $target -Raw | ConvertFrom-Json
 $expectedMigrationDag=@(ConvertFrom-Json -InputObject $env:SOKNA_EXPECTED_MIGRATION_DAG)
 $wantVersion=[string]$targetInfo.version
 $wantLedger=[int]$env:SOKNA_TARGET_LEDGER
 $forward=$true
 # Independent clone migration remains separate from the actual panel activation.
 $clone='sokna_r15c_migration_trial'
 $restoreLedger=& $mysql --no-defaults --protocol=tcp --host=127.0.0.1 "--port=$dbPort" --user=root --skip-column-names --execute='SELECT COUNT(*) FROM sokna_r3_independent_restore.schema_migrations;'
 Need ($LASTEXITCODE -eq 0 -and [string]$restoreLedger -eq [string]$env:SOKNA_BASE_LEDGER) 'R15DQB_CLONE_SOURCE_LEDGER'
 $cloneDump=Join-Path $lab 'r15dqb-clone.sql'
 $dump=Join-Path $mdb 'bin/mariadb-dump.exe'
 Run $dump @('--no-defaults','--protocol=tcp','--host=127.0.0.1',"--port=$dbPort",'--user=root','--single-transaction','--quick','--hex-blob','--routines','--triggers','--events','sokna_r3_independent_restore','--result-file',$cloneDump)
 Need ((Test-Path -LiteralPath $cloneDump) -and (Get-Item -LiteralPath $cloneDump).Length -gt 0) 'R15DQB_CLONE_DUMP_MISSING'
 $sql=@"
 DROP DATABASE IF EXISTS $clone;
 CREATE DATABASE $clone CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
"@
 Run $mysql @('--no-defaults','--protocol=tcp','--host=127.0.0.1',"--port=$dbPort",'--user=root','-e',$sql)
 $psi=[Diagnostics.ProcessStartInfo]::new($mysql)
 $psi.UseShellExecute=$false
 $psi.RedirectStandardInput=$true
 $psi.RedirectStandardOutput=$true
 $psi.RedirectStandardError=$true
 foreach($arg in @('--no-defaults','--protocol=tcp','--host=127.0.0.1',"--port=$dbPort",'--user=root',"--database=$clone")){$psi.ArgumentList.Add([string]$arg)}
 $proc=[Diagnostics.Process]::Start($psi)
 $stdoutTask=$proc.StandardOutput.ReadToEndAsync()
 $stderrTask=$proc.StandardError.ReadToEndAsync()
 $dumpStream=[IO.File]::OpenRead($cloneDump)
 try {$dumpStream.CopyTo($proc.StandardInput.BaseStream)} finally {$dumpStream.Dispose();$proc.StandardInput.Close()}
 $proc.WaitForExit()
 $null=$stdoutTask.GetAwaiter().GetResult()
 $null=$stderrTask.GetAwaiter().GetResult()
 Need ($proc.ExitCode -eq 0) 'R15DQB_CLONE_IMPORT_FAILED'
 $cloneBefore=& $mysql --no-defaults --protocol=tcp --host=127.0.0.1 "--port=$dbPort" --user=root --skip-column-names --execute="SELECT COUNT(*) FROM $($clone).schema_migrations;"
 Need ($LASTEXITCODE -eq 0 -and [string]$cloneBefore -eq [string]$env:SOKNA_BASE_LEDGER) 'R15DQB_CLONE_BASELINE_LEDGER'
 $cloneRoot=Join-Path $lab 'r15dqb-clone-root'
 if(Test-Path -LiteralPath $cloneRoot){Remove-Item -LiteralPath $cloneRoot -Recurse -Force}
 New-Item -ItemType Directory -Force -Path $cloneRoot | Out-Null
 $webRoot=Join-Path $cloneRoot 'Web'
 $dataRoot=Join-Path $cloneRoot 'Data'
 $mediaRoot=Join-Path $dataRoot 'guest-media'
 New-Item -ItemType Directory -Force -Path $webRoot,$mediaRoot | Out-Null
 $webZip=Join-Path $expanded 'artifacts/local/web.zip'
 Expand-Archive -LiteralPath $webZip -DestinationPath $webRoot -Force
 $cloneMarker=Join-Path $cloneRoot '.r15c-clone-only'
 Set-Content -LiteralPath $cloneMarker -Value 'CI-ONLY' -Encoding utf8NoBOM
 $hostConfig=Join-Path $cloneRoot 'config.php'
 Set-Content -LiteralPath $hostConfig -Value "<?php return ['app'=>['data_dir'=>__DIR__ . '/Data']];" -Encoding utf8NoBOM
 $cloneMigrationRunner=Join-Path $env:RUNNER_TEMP 'r15dqb-clone-migration.php'
 $cloneReceipt=Join-Path $env:RUNNER_TEMP 'clone-migration-receipt.json'
 $cloneOutput=& $php -c (Join-Path $phpRoot 'php.ini') $cloneMigrationRunner $webRoot $cloneRoot "$dbPort" $cloneReceipt 2>&1
 $cloneExit=$LASTEXITCODE
 if($cloneExit-ne0){
   $cloneDiagnostic=($cloneOutput | ForEach-Object {[string]$_}) -join ' '
   if($cloneDiagnostic.Length-gt300){$cloneDiagnostic=$cloneDiagnostic.Substring(0,300)}
   Write-Host ('R15DQB_CLONE_MIGRATION_FAILURE '+$cloneDiagnostic)
   throw 'R15DQB_CLONE_MIGRATION_FAILED'
 }
 Need (Test-Path -LiteralPath $cloneReceipt -PathType Leaf) 'R15DQB_CLONE_MIGRATION_RECEIPT_MISSING'
 $cloneMigrationReceipt=Get-Content -LiteralPath $cloneReceipt -Raw | ConvertFrom-Json
 Need ($cloneMigrationReceipt.status -eq 'PASS' -and $cloneMigrationReceipt.package_sha256 -eq $env:SOKNA_QA_PACKAGE_SHA -and $cloneMigrationReceipt.before -eq [int]$env:SOKNA_BASE_LEDGER -and $cloneMigrationReceipt.after -eq [int]$env:SOKNA_TARGET_LEDGER -and $cloneMigrationReceipt.applied.Count -eq $expectedMigrationDag.Count -and $cloneMigrationReceipt.reapply_noop -eq $true -and $cloneMigrationReceipt.active_database_mutated -eq $false -and $cloneMigrationReceipt.activation_tested -eq $false -and $cloneMigrationReceipt.distribution_authorized -eq $false -and $cloneMigrationReceipt.photo_bundle_marker_present -eq $true -and [int]$cloneMigrationReceipt.photo_asset_count -ge 36) 'R15DQB_CLONE_MIGRATION_RECEIPT_INVALID'
 $cloneAfter=& $mysql --no-defaults --protocol=tcp --host=127.0.0.1 "--port=$dbPort" --user=root --skip-column-names --execute="SELECT COUNT(*) FROM $($clone).schema_migrations;"
 Need ($LASTEXITCODE -eq 0 -and [string]$cloneAfter -eq [string]$wantLedger) 'R15DQB_CLONE_TARGET_LEDGER'
''' + q[b:]
    q=one(q,'phase=$routine.phase;','phase="R15C_OPERATOR_PANEL_ACTIVATED";')
    q=one(q,"actual_panel_activation_tested=$false","actual_panel_activation_tested=$true")
    q=one(q,"package_admission_tested=$false;component_bridge_only=$true","package_admission_tested=$true;component_bridge_only=$false;isolated_clone_migration_tested=$true;exact_quarantine_refusal=$true;customer_balance_preserved=$true;operator_upload_stage_tested=$true;stage_did_not_mutate_active_web=$true;panel_activation_tested=$true;target_web_cutover_tested=$true;http_health_readback_tested=$true;database_forward_migration_tested=$true;idempotent_replay_tested=$true")
    q=one(q,"@('sokna_r186_exact','sokna_r3_independent_restore')","@('sokna_r186_exact','sokna_r3_independent_restore','sokna_r15c_migration_trial')")
    q=one(q,"SELECT * FROM subscriber_ledger ORDER BY id;","SELECT id,name,mobile,mobile_normalized,active,created_by_user_id,updated_by_user_id,created_at,updated_at FROM subscribers ORDER BY id; SELECT * FROM subscriber_ledger ORDER BY id;")
    q=one(q," Need ((AccountDigest 'sokna_r3_independent_restore')-ceq$accountBefore) 'RESTORED_ACCOUNT_ROWS_CHANGED'",r'''
 Need ((AccountDigest 'sokna_r3_independent_restore')-ceq$accountBefore) 'RESTORED_ACCOUNT_ROWS_CHANGED'
 Need ((AccountDigest 'sokna_r15c_migration_trial')-ceq$accountBefore) 'R15C_CLONE_BUSINESS_ROWS_CHANGED'
 foreach($schema in @('sokna_r186_exact','sokna_r3_independent_restore','sokna_r15c_migration_trial')){
  $balance=& $mysql --no-defaults --protocol=tcp --host=127.0.0.1 "--port=$dbPort" --user=root --skip-column-names "--execute=SELECT balance_after FROM $schema.subscriber_ledger WHERE idempotency_key='qa-r15c-subscriber-balance';"
  Need ($LASTEXITCODE-eq0 -and [string]$balance-eq'235000') 'R15C_CUSTOMER_BALANCE_CHANGED'
 }
 $archived=& $mysql --no-defaults --protocol=tcp --host=127.0.0.1 "--port=$dbPort" --user=root --skip-column-names "--execute=SELECT COUNT(*) FROM sokna_r15c_migration_trial.subscribers WHERE mobile_normalized='09000000151' AND active=1 AND archived_at IS NULL;"
 Need ($LASTEXITCODE-eq0 -and [string]$archived-eq'1') 'R15C_CUSTOMER_ARCHIVE_DEFAULT_CHANGED'
 $pending=& $mysql --no-defaults --protocol=tcp --host=127.0.0.1 "--port=$dbPort" --user=root --skip-column-names "--execute=SELECT COUNT(*) FROM sokna_r15c_migration_trial.print_jobs WHERE idempotency_key='qa-c58-normal-preserve' AND status='pending' AND recovery_archived_at IS NULL;"
 Need ($LASTEXITCODE-eq0 -and [string]$pending-eq'1') 'R15C_CLONE_PRINT_QUEUE_CHANGED'
''')
    q=one(q," Run dotnet @('publish','windows/maintenance/src/Sokna.Maintenance.UpdateEngine/Sokna.Maintenance.UpdateEngine.csproj','-c','Release','-r','win-x64','--self-contained','false','-o',(Join-Path $build 'engine'))"," # Pinned engine bytes, not a second build; no activation in this test.")
    q=one(q,"$engine=Join-Path $build 'engine/SoknaMaintenanceUpdateEngine.exe'","$engine=$env:SOKNA_FIXED_ENGINE")
    need("(@('prepare')+$canaryArgs)" in q and "(@('panel-activate')+$canaryArgs)" in q,'R15C_PANEL_CANARY_MISSING')
    need("Expand-Archive -LiteralPath $webZip -DestinationPath $webRoot -Force" in q and "$clone='sokna_r15c_migration_trial'" in q and "R15DQB_CLONE_MIGRATION_RECEIPT_INVALID" in q and "clone-migration-receipt.json" in q and 'mariadb-dump.exe' in q and 'RunCapture' not in q,'R15DQB_CLONE_RECEIPT_BINDING')
    q=one(q," $mysql=Join-Path $mdb 'bin/mariadb.exe'"," $mysql=Join-Path $mdb 'bin/mariadb.exe'\n Remove-Item Env:MYSQL_PWD,Env:MARIADB_PWD -ErrorAction SilentlyContinue")
    need(not any(line.startswith((' ', '\t')) and line.strip() in ('"@', "'@") for line in q.splitlines()),'POWERSHELL_HERESTRING_FOOTER_INDENT')
    need('-proot' not in q and '-uroot' not in q and q.count('--no-defaults')>=6,'R15DQB_DB_CLIENT_AUTH_MODE_DRIFT')
    clone_php=r'''<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('GITHUB_ACTIONS') !== 'true' || getenv('RUNNER_OS') !== 'Windows' || getenv('SOKNA_R186_CI_ONLY') !== 'YES') {
    throw new RuntimeException('R15DQB_CLONE_CI_ONLY');
}
[$_, $web, $root, $port, $receipt] = array_pad($argv, 5, '');
$rootReal = realpath($root);
$tempReal = realpath((string)getenv('RUNNER_TEMP'));
if (!$rootReal || !$tempReal || stripos($rootReal, $tempReal . DIRECTORY_SEPARATOR) !== 0 ||
    !is_file($root . '/.r15c-clone-only') || realpath($web) !== realpath($root . '/Web') ||
    !ctype_digit($port) || !is_file($root . '/config.php') || !is_dir($root . '/Data/guest-media')) {
    throw new RuntimeException('R15DQB_CLONE_ROOT_GUARD');
}
try {
    require_once $web . '/bootstrap.php';
    $cfg = [
        'db' => [
            'host' => '127.0.0.1',
            'port' => $port,
            'name' => 'sokna_r15c_migration_trial',
            'user' => 'root',
            'pass' => '',
            'charset' => 'utf8mb4',
        ],
        'app' => ['data_dir' => $root . '/Data'],
    ];
    $pdo = \Sokna\Local\Core\Database::connect(new \Sokna\Local\Core\Config($cfg));
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'sokna_r15c_migration_trial') {
        throw new RuntimeException('R15DQB_CLONE_SCHEMA_GUARD');
    }
    $baseLedger = (int)getenv('SOKNA_BASE_LEDGER');
    $targetLedger = (int)getenv('SOKNA_TARGET_LEDGER');
    $before = (int)$pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
    if ($before !== $baseLedger) {
        throw new RuntimeException('LOCAL_CLONE_ORIGIN_LEDGER');
    }
    $migrator = new \Sokna\Local\Core\Migrations($pdo, $web . '/database/migrations');
    $applied = $migrator->migrate();
    $expected = json_decode((string)getenv('SOKNA_EXPECTED_MIGRATION_DAG'), true, 512, JSON_THROW_ON_ERROR);
    $after = (int)$pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
    $replay = $migrator->migrate();
    $replayAfter = (int)$pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
    $photoMarker = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?');
    $photoMarker->execute(['cafe_photo_bundle.15aban.r137']);
    $photoMarkerValue = $photoMarker->fetchColumn();
    $photoMarkerPresent = is_string($photoMarkerValue) && $photoMarkerValue !== '';
    $photoAssetCount = (int)$pdo->query('SELECT COUNT(*) FROM guest_media_assets')->fetchColumn();
    if (!is_array($expected) || $applied !== $expected || $after !== $targetLedger || $replay !== [] || $replayAfter !== $targetLedger ||
        !$photoMarkerPresent || $photoAssetCount < 36) {
        throw new RuntimeException('LOCAL_CLONE_MIGRATION_LEDGER_OR_PHOTO_BUNDLE');
    }
    $result = [
        'status' => 'PASS',
        'scope' => 'ISOLATED_DATABASE_CLONE_MIGRATION_ONLY',
        'package_sha256' => '__R15DQB_PACKAGE_SHA__',
        'before' => $before,
        'after' => $after,
        'applied' => $applied,
        'reapply_noop' => true,
        'active_database_mutated' => false,
        'activation_tested' => false,
        'distribution_authorized' => false,
        'photo_bundle_marker_present' => true,
        'photo_asset_count' => $photoAssetCount,
    ];
    if (file_put_contents($receipt, json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)) === false) {
        throw new RuntimeException('LOCAL_CLONE_RECEIPT_WRITE_FAILED');
    }
    echo "PASS isolated product migration ledger transition, photo bundle and no-op replay\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'R15DQB_CLONE_FAILED:' . get_class($e) . ':' . substr($e->getMessage(), 0, 220) . PHP_EOL);
    exit(1);
}
'''.replace('__R15DQB_PACKAGE_SHA__',qa_sha)
    helper=temp/'r15dqb-clone-migration.php'
    helper.write_text(clone_php,encoding='utf-8')
    ps.write_text(q,encoding='utf-8')
    need(H(target.read_bytes())==qa_sha,'ORIGINAL_QA_MUTATED')
    print('PASS exact QA quarantine refusal plus R15C operator-upload Stage and panel activation canary fixture prepared; no field installation')
if __name__=='__main__':
    if len(sys.argv)==4 and sys.argv[1]=='--assemble':assemble(P(sys.argv[2]),P(sys.argv[3]))
    elif len(sys.argv)==1:prepare()
    else:raise SystemExit('usage: --assemble WEB OUT or no arguments in disposable Windows CI')
