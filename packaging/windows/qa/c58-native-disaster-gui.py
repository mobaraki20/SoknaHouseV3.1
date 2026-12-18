"""C58 native schema3 GUI integration on disposable exact C37 infrastructure.
The same physical lab is re-prepared as a pristine target; retained queue case
has a real SQLite file to archive. This is not a full cross-machine reinstall."""
import os,pathlib,json,zipfile,hashlib,subprocess,secrets,shutil,sqlite3
P=pathlib.Path
assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('RUNNER_ENVIRONMENT')=='github-hosted'
root=P(os.environ['SOKNA_C50_FIXTURE_ROOT']).resolve();tmp=P(os.environ['RUNNER_TEMP']).resolve()
assert root.is_relative_to(tmp/'c36-clean') and root==P(os.environ['SOKNA_QA_INFRA_ROOT']).resolve()
password=os.environ['SOKNA_C50_FIXTURE_PASSWORD'];assert password.startswith('QaC36') and len(password)==37
sha=lambda p:hashlib.sha256(p.read_bytes()).hexdigest()
hn5=os.environ.get('SOKNA_C65_HN5')=='YES'
source_web_sha='acba62b4b326fb59e95a03df87ea442efd0e154072a857d8489241897b0a0d74'
target_web_sha='612c8de0a9f928b1e759019035090773bf33fa21c6c1668086889e32db644475' if hn5 else source_web_sha
candidate=list((P.cwd()/'hn4').rglob('LOCAL-231HN5-CLEAN-WEB-QA-NOT-INSTALL.zip' if hn5 else 'LOCAL-231HN4-CLEAN-WEB-QA-NOT-INSTALL.zip'));assert len(candidate)==1 and sha(candidate[0])==target_web_sha
web=root/'Web';php=root/'Infrastructure/PHP/php.exe';ini=root/'Infrastructure/PHP/php.ini';out=tmp/'c58-native-receipt';out.mkdir()
with zipfile.ZipFile(candidate[0]) as z:
 assert z.testzip() is None
 for n in z.namelist():assert (web/n).resolve().is_relative_to(web.resolve())
 z.extractall(web)
def php_run(code,args=(),input=None):
 p=subprocess.run([str(php),'-c',str(ini),'-r',code,*map(str,args)],input=input,text=True,capture_output=True,timeout=420)
 if p.returncode:raise RuntimeError('PHP_FIXTURE_FAILED_'+str(p.returncode))
 return p.stdout
def setup(name):
 config={'data_dir':str(root/'Data'),'db':{'host':'127.0.0.1','port':'3306','name':name,'user':'root','pass':password},'create_database':True,'admin_user':'ci-c58-admin','admin_password':secrets.token_urlsafe(24),'cafe_name':'C58 disposable','table_count':3}
 code=r'''require $argv[1].'/bootstrap.php';$x=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);$s=new \Sokna\Local\Setup\BrowserSetupService($argv[2],$argv[1]);echo json_encode($s->installNew($x),JSON_THROW_ON_ERROR);'''
 j=json.loads(php_run(code,(web,root),json.dumps(config)));assert j['success'] and j['health']['migrations_applied']==98
 return j['installation_id']
def query(sql,db):
 exe=list((root/'Infrastructure/MariaDB').rglob('mariadb.exe'));assert len(exe)==1
 p=subprocess.run([str(exe[0]),'--no-defaults','--protocol=tcp','--host=127.0.0.1','--port=3306','--user=root','--batch','--skip-column-names','--database='+db,'--execute='+sql],env=dict(os.environ,MYSQL_PWD=password),capture_output=True,text=True,timeout=90)
 if p.returncode:raise RuntimeError('FIXTURE_SQL_FAILED')
 return p.stdout.strip()
def gui(phase,manifest=''):
 d=out/phase;d.mkdir()
 env=dict(os.environ,SOKNA_C58_NATIVE='YES',SOKNA_C58_PHASE=phase,SOKNA_C58_QA_MANIFEST=manifest,SOKNA_C58_QA_BACKUP_PASSWORD=passphrase)
 exe=tmp/'c58-ui/SoknaSetupUi.exe';p=subprocess.run([str(exe),'--c58-disaster-gui-native',str(d)],env=env,timeout=1100)
 if p.returncode:raise RuntimeError('C58_NATIVE_GUI_EXIT_'+str(p.returncode))
 j=json.loads((d/'gui-receipt.json').read_text(encoding='utf-8-sig'));assert j['status']=='PASS' and all(j['checks'].values()) and not j['operational_ready']
 return d
# Reuse this exact native fixture for a two-runner schema3 transfer. The
# transfer contains ONLY encrypted synthetic test data and redacted fingerprints.
cross=os.environ.get('SOKNA_C59_CROSS_MACHINE','')
if cross:
 assert cross in ('source','target') and os.environ['GITHUB_RUN_ID'].isdigit()
 source_run=os.environ.get('SOKNA_C59_CROSS_SOURCE_RUN_ID',os.environ['GITHUB_RUN_ID'])
 assert source_run.isdigit() and (cross=='target' or source_run==os.environ['GITHUB_RUN_ID'])
 passphrase='C59-synthetic-cross-machine-only-'+source_run
 source='sokna_ci_c58_source';target='sokna_ci_c58_target'
 machine=subprocess.check_output(['powershell','-NoProfile','-NonInteractive','-Command',"(Get-ItemProperty 'HKLM:\\SOFTWARE\\Microsoft\\Cryptography').MachineGuid"],text=True).strip()
 assert len(machine)>15
 machine_pin=hashlib.sha256(machine.encode()).hexdigest()
 media=root/'Data/guest-media/qa-c59-proof.txt'
 # Use the actual C58 financial fixture contract and product settlement service,
 # adding a historical agent and destination through the existing DB schema.
 common=r'''$root=$argv[1];$cfg=require $root.'/config.php';require $root.'/Web/bootstrap.php';$core=sokna_local_bootstrap($cfg);$pdo=$core->database();if(!in_array($cfg['db']['name'],['sokna_ci_c58_source','sokna_ci_c58_target'],true))exit(4);'''
 seed=common+r'''
$actor=$pdo->query("SELECT id,role FROM users WHERE username='ci-c58-admin'")->fetch(PDO::FETCH_ASSOC);
$clock=$core->businessClock()->assignment();
$table=(int)$pdo->query('SELECT id FROM cafe_tables ORDER BY id LIMIT 1')->fetchColumn();
$pdo->prepare("INSERT INTO table_sessions(public_token,table_id,status,live_table_guard,business_date,business_shift_key,business_shift_label,business_cutoff_snapshot) VALUES(?,?,'active',?,?,?,?,?)")->execute(['qa-c59-session',$table,$table,$clock['business_date'],$clock['shift_key'],$clock['shift_label'],$clock['cutoff']]);
$sid=(int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO categories(category_key,name) VALUES('qa-c59-cat','QA C59 category')");
$cat=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO items(item_code,category_id,name,price) VALUES('QA-C59-ITEM',?,'QA C59 item',100000)")->execute([$cat]);$item=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO orders(public_code,client_token,table_id,session_id,order_source,status,total_amount,business_order_number,business_date,business_shift_key,business_shift_label,business_cutoff_snapshot) VALUES('qa-c59-order','qa-c59-token',?,?,'staff','accounted',200000,70001,?,?,?,?)")->execute([$table,$sid,$clock['business_date'],$clock['shift_key'],$clock['shift_label'],$clock['cutoff']]);$oid=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO order_items(order_id,item_id,item_name,unit_price,quantity,ordered_quantity,preparation_station,line_total) VALUES(?,?,'QA C59 item',100000,2,2,'hot_bar',200000)")->execute([$oid,$item]);$line=(int)$pdo->lastInsertId();
$core->tax()->setEnabled(false,$actor);
$a=$core->settlements()->account($sid);
$args=['session_id'=>$sid,'expected_session_id'=>$sid,'expected_remaining_total'=>$a['remaining_total'],'expected_signature'=>$a['signature'],'mode'=>'itemized','destination'=>'direct','selection'=>[['order_item_id'=>$line,'quantity'=>1]],'request_id'=>'qa-c59-settle','print_receipt'=>false];
$r=$core->settlements()->review($args,$actor);$args['tenders']=[['type'=>'cash','amount'=>$r['total']]];$r=$core->settlements()->settle($args,$actor);
if((int)($r['settlement_id']??0)<1)throw new RuntimeException('C59_REAL_FINANCE_FIXTURE');
$t=$core->windowsServicesPairing()->create($actor,'C59 synthetic historical agent');
$pair=$core->windowsServicesPairing()->exchange($t['pairing_code'],'127.0.0.1');
$token=$pair['bundle']['print_agent_token'];$core->windowsServicesPairing()->confirm($t['pairing_code'],'127.0.0.1');
$print=$core->printing();$agent=$print->authenticate($token);
$print->heartbeat($agent,['agent_version'=>'6.2.13','sqlite_health'=>'ok','printers'=>[['name'=>'C59-NO-SPOOL','automation_capable'=>true,'driver'=>'C59 synthetic','port'=>'DISPOSABLE_NO_SPOOL']]]);
$print->configureDestination('prep_shared',['agent_id'=>(int)$agent['id'],'windows_queue_name'=>'C59-NO-SPOOL','active'=>true],$actor);
$print->enqueueTest('prep_shared','c59-old-01',$actor);
$print->enqueueTest('prep_shared','c59-old-02',$actor);
$claim=$print->claim($agent,['request_id'=>'c59-old-claim','agent_version'=>'6.2.13','protocol_version'=>4,'limit'=>1,'ready_destination_keys'=>['prep_shared']]);
if(count($claim['jobs'])!==1)throw new RuntimeException('C59_OLD_ATTEMPT');
$pdo->exec("INSERT INTO settings(setting_key,setting_value) VALUES('qa.c59.cross.marker','preserve-5917')");
echo json_encode(['agent_id'=>(int)$agent['id'],'old_token_hash'=>hash('sha256',$token),'old_attempt_id'=>(int)$claim['jobs'][0]['attempt']['id']],JSON_THROW_ON_ERROR);
'''
 fingerprint=common+r'''
$tables=['users','table_sessions','orders','order_items','settlement_records','settlement_record_lines','settlement_tender_allocations','subscriber_ledger','categories','items','print_destinations'];
$out=[];foreach($tables as $t){$rows=$pdo->query('SELECT * FROM '.chr(96).$t.chr(96))->fetchAll(PDO::FETCH_NUM);$lines=[];foreach($rows as $row)$lines[]=json_encode($row,JSON_THROW_ON_ERROR);sort($lines,SORT_STRING);$out[$t]=['count'=>count($lines),'sha256'=>hash('sha256',implode("\n",$lines))];}
echo json_encode($out,JSON_THROW_ON_ERROR);
'''
 transfer=tmp/'c59-transfer'
 if cross=='source':
  source_id=setup(source)
  seeded=json.loads(php_run(seed,(root,)))
  media.parent.mkdir(parents=True,exist_ok=True);media.write_bytes(b'C59 synthetic private media witness 20261217')
  before=json.loads(php_run(fingerprint,(root,)))
  assert before['orders']['count']>0 and before['settlement_records']['count']>0 and before['settlement_tender_allocations']['count']>0
  d=gui('export');manifest=P((d/'manifest-path.txt').read_text(encoding='utf-8-sig').strip());(d/'manifest-path.txt').unlink()
  stream=manifest.with_name(manifest.name.removesuffix('.recovery.json')+'.skbf')
  transfer.mkdir(exist_ok=False);shutil.copy2(manifest,transfer/manifest.name);shutil.copy2(stream,transfer/stream.name)
  proof={'status':'SOURCE_SYNTHETIC_EXPORT_ONLY','source_machine_sha256':machine_pin,'source_id':source_id,'source_web_sha256':sha(candidate[0]),'manifest':manifest.name,'manifest_sha256':sha(manifest),'stream_sha256':sha(stream),'fingerprints':before,'media_sha256':sha(media),'agent':seeded,'source_unchanged':json.loads(php_run(fingerprint,(root,)))==before}
  assert proof['source_unchanged'];(transfer/'source-receipt.json').write_text(json.dumps(proof,indent=2));(out/'cross-source-receipt.json').write_text(json.dumps(proof,indent=2))
  raise SystemExit(0)
 transfer=P.cwd()/'cross-transfer';proof=json.loads((transfer/'source-receipt.json').read_text(encoding='utf-8-sig'))
 checks={'source_receipt_status':proof['status']=='SOURCE_SYNTHETIC_EXPORT_ONLY','distinct_machine_guid_sha256':proof['source_machine_sha256']!=machine_pin,'exact_source_web_sha256':proof['source_web_sha256']==source_web_sha,'exact_target_web_sha256':sha(candidate[0])==target_web_sha,'source_preserved':proof['source_unchanged'] is True}
 if hn5:
  expected_receipt='3b3ad931babb162d09ee2dd0c3bddba253cee94a3aa26c5efe4fca871617965a'
  if os.environ.get('SOKNA_C70_PAIRING_PROOF')=='YES' and source_run==os.environ['GITHUB_RUN_ID']:
   expected_receipt=os.environ['SOKNA_C70_SOURCE_RECEIPT_SHA256']
   assert len(expected_receipt)==64 and all(c in '0123456789abcdef' for c in expected_receipt)
  checks['exact_source_receipt_sha256']=sha(transfer/'source-receipt.json')==expected_receipt
 (out/'cross-admission-receipt.json').write_text(json.dumps({'checks':checks,'source_machine_sha256':proof['source_machine_sha256'],'target_machine_sha256':machine_pin,'target_web_sha256':sha(candidate[0]),'source_web_sha256':proof['source_web_sha256'],'production_authorized':False},indent=2))
 for k,v in checks.items():
  if not v:raise RuntimeError('C65_ADMISSION_'+k.upper())
 manifest=transfer/proof['manifest'];stream=manifest.with_name(manifest.name.removesuffix('.recovery.json')+'.skbf')
 assert sha(manifest)==proof['manifest_sha256'] and sha(stream)==proof['stream_sha256']
 if source_run=='50055281555':
  assert sha(manifest)=='09d452930ac426edafdbea6f002036cbb4e99c79c938410e5b5261580183b0f1' and sha(stream)=='2f2c5d0563e689faf3689549081cb845e7dd6b3c21fdc575440423fe3ddfc988'
 if hn5:
  import urllib.request,http.cookiejar
  infra=json.loads((root/'Infrastructure/infrastructure-state.json').read_text(encoding='utf-8-sig'))
  base='http://127.0.0.1:'+str(infra['endpoints']['local_web']['port'])
  session=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
  def api(action,body=None):
   req=urllib.request.Request(base+'/setup/api.php?action='+action,data=None if body is None else json.dumps(body).encode(),headers={'Content-Type':'application/json'})
   with session.open(req,timeout=420) as response:return json.load(response)
  st=api('status');assert st['success'] and st['preflight']['ok'] and st['setup']['state']=='new'
  config=dict(csrf=st['csrf'],data_dir=str(root/'Data'),db=dict(host='127.0.0.1',port='3306',name=target,user='root',password=password,**{'pass':password}),create_database=True,admin_user='ci-c65-admin',admin_password=secrets.token_urlsafe(24),cafe_name='C65 disposable',table_count=3)
  res=api('install_new',config);assert res['success'] and res['state']=='installed' and res['health']['migrations_applied']==98
  target_id=json.loads((root/'install.lock').read_text(encoding='utf-8-sig'))['installation_id']
  st=api('status');assert st['setup']['installed'] and st['setup']['binding_current']
  with session.open(base+'/login.php',timeout=30) as resp:
   assert resp.status==200 and resp.headers.get('X-Sokna-Build')=='3.0.0-g6.2-workspace.231hn5-bound-recovery-20261218'
  (out/'hn5-clean-receipt.json').write_text(json.dumps({'status':'PASS_EXACT_HN5_CLEAN_WEB_HTTP_SETUP','web_sha256':target_web_sha,'native_windows':True,'actual_http_setup':True,'migration_count':98,'binding_current':True,'login_readback':True,'production_authorized':False},indent=2))
 else:target_id=setup(target)
 assert target_id!=proof['source_id']
 data=P(os.environ['ProgramData'])/'SOKNA';q=data/'print-worker';assert not q.exists()
 # A bit-flipped authenticated ciphertext with a corrected outer hash MUST fail
 # cryptographic inspection, not just the preflight checksum.
 bad=tmp/'c59-corrupt';bad.mkdir();shutil.copy2(stream,bad/stream.name)
 bs=bad/stream.name
 with bs.open('r+b') as f:
  f.seek(-1,2);v=f.read(1);f.seek(-1,2);f.write(bytes([v[0]^1]))
 bm=json.loads(manifest.read_text(encoding='utf-8-sig'));bm['business_backup']['sha256']=sha(bs);(bad/manifest.name).write_text(json.dumps(bm))
 # Native backup preflight also requires the declared size to agree (unchanged).
 gui('corrupt-cross',str(bad/manifest.name))
 assert query("SELECT COUNT(*) FROM settings WHERE setting_key='qa.c59.cross.marker'",target)=='0'
 gui('restore-cross',str(manifest))
 after=json.loads(php_run(fingerprint,(root,)))
 assert after==proof['fingerprints'],'BUSINESS_FINGERPRINT_MISMATCH'
 assert sha(media)==proof['media_sha256']
 assert query("SELECT setting_value FROM settings WHERE setting_key='installation.id'",target)==target_id
 assert query("SELECT setting_value FROM settings WHERE setting_key='qa.c59.cross.marker'",target)=='preserve-5917'
 agent=int(proof['agent']['agent_id']);assert agent>0
 assert query(f"SELECT COUNT(*) FROM print_agents WHERE id={agent} AND active=1 AND retired_at IS NULL AND last_error='disaster_reenrollment_required' AND token_hash<>'{proof['agent']['old_token_hash']}'",target)=='1'
 assert query(f"SELECT COUNT(*) FROM print_destinations WHERE destination_key='prep_shared' AND agent_id={agent} AND windows_queue_name='C59-NO-SPOOL'",target)=='1'
 assert query("SELECT COUNT(*) FROM print_jobs WHERE recovery_archived_at IS NOT NULL AND destination_key='prep_shared'",target)=='2'
 # Migration 0098 archives the parent jobs and claim requests, not attempt rows.
 old_attempt=int(proof['agent']['old_attempt_id']);assert old_attempt>0
 assert query(f"SELECT COUNT(*) FROM print_attempts a JOIN print_jobs j ON j.id=a.job_id WHERE a.id={old_attempt} AND a.agent_id={agent} AND j.recovery_archived_at IS NOT NULL AND a.state='reserved'",target)=='1'
 assert query("SELECT COUNT(*) FROM print_claim_requests WHERE recovery_archived_at IS NOT NULL AND response_snapshot_json IS NULL",target)=='1'
 if hn5:
  jr=json.loads((data/'Installer/disaster-v1/current.json').read_text(encoding='utf-8-sig'));assert jr['CommitProtocol']=='sokna-bound-disaster-commit-v1' and len(jr['RestoreOperation'])==16 and jr['SourceSha']==sha(stream)
  (out/'hn5-bound-commit-receipt.json').write_text(json.dumps({'status':'PASS_HN5_NATIVE_GUI_BOUND_COMMIT','target_web_sha256':target_web_sha,'source_web_sha256':source_web_sha,'source_sha256':sha(stream),'transaction_id':jr['Transaction'],'restore_operation':jr['RestoreOperation'],'operational_ready':False,'production_authorized':False},indent=2))
 assert not q.exists()
 j=json.loads((data/'Installer/disaster-v1/current.json').read_text(encoding='utf-8-sig'));assert j['Phase']=='local_restore_committed_pairing_pending'
 (out/'cross-machine-receipt.json').write_text(json.dumps({'status':'PASS_DISTINCT_WINDOWS_SCHEMA3_GUI_FINANCE_MEDIA','source_machine_sha256':proof['source_machine_sha256'],'target_machine_sha256':machine_pin,'distinct_machine':True,'exact_web_sha256':sha(candidate[0]),'encrypted_transfer_sha256':sha(stream),'corrupt_stream_refused':True,'source_unchanged':True,'business_fingerprints_preserved':after,'media_preserved':True,'settings_preserved':True,'target_identity_preserved':True,'agent_identity_destination_preserved':True,'old_token_invalidated':True,'old_jobs_attempts_archived':True,'old_local_queue_absent':True,'native_pairing_tested':False,'operational_ready':False,'production_authorized':False},indent=2))
 if os.environ.get('SOKNA_C70_PAIRING_PROOF')=='YES':
  assert hn5 and cross=='target'
  journal=data/'Installer/disaster-v1/current.json';before_journal=sha(journal)
  gui('pairing-pending-proof',str(manifest))
  assert sha(journal)==before_journal and not q.exists()
  assert query("SELECT COUNT(*) FROM print_jobs WHERE recovery_archived_at IS NOT NULL AND destination_key='prep_shared'",target)=='2'
  assert after==json.loads(php_run(fingerprint,(root,)))
  (out/'c70-pairing-admission-receipt.json').write_text(json.dumps({'status':'PASS_NATIVE_RECOVERY_PAIRING_ADMISSION_ONLY','journal_sha256':before_journal,'journal_preserved':True,'business_fingerprints_preserved':True,'active_queue_absent':True,'old_jobs_archived':True,'scm_activation_tested':False,'native_pairing_tested':False,'operational_ready':False,'production_authorized':False},indent=2))
 if os.environ.get('SOKNA_C69_ACTIVATION')=='YES':
  assert hn5 and cross=='target' and j['Phase']=='local_restore_committed_pairing_pending'
  # Native PHP/MariaDB boundary only. No writer activation and no spool assertion.
  rotation=common+r'''
$agentId=(int)$argv[2];$pairing=$core->windowsServicesPairing();$printing=$core->printing();
$actor=$pdo->query("SELECT id,role FROM users WHERE role='admin' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if(!$actor)throw new RuntimeException('C69_NO_RESTORED_ADMIN');
$before=$pdo->query("SELECT token_hash FROM print_agents WHERE id=".$agentId)->fetchColumn();
$count=(int)$pdo->query("SELECT COUNT(*) FROM print_agents")->fetchColumn();
$ticket=$pairing->createRotation($actor,$agentId,'C69 recovery reconnect');
$code=$ticket['pairing_code'];
$first=$pairing->exchange($code,'127.0.0.1');
$again=$pairing->exchange($code,'127.0.0.1');
$token=$first['bundle']['print_agent_token'];
if($again['pairing_id']!==$first['pairing_id']||$again['bundle']['print_agent_token']!==$token)throw new RuntimeException('C69_EXCHANGE_RETRY');
if($pdo->query("SELECT token_hash FROM print_agents WHERE id=".$agentId)->fetchColumn()!==$before)throw new RuntimeException('C69_PRECONFIRM_MUTATION');
try{$printing->authenticate($token);throw new RuntimeException('C69_PRECONFIRM_AUTH_ALLOWED');}catch(\Sokna\Local\Domain\Printing\PrintException $e){}
$confirm=$pairing->confirm($code,'127.0.0.1');
$retry=$pairing->confirm($code,'127.0.0.1');
if(!$confirm['confirmed']||$confirm['idempotent']||!$retry['confirmed']||!$retry['idempotent']||$retry['pairing_id']!==$confirm['pairing_id'])throw new RuntimeException('C69_CONFIRM_RETRY');
$agent=$printing->authenticate($token);
if((int)$agent['id']!==$agentId||(int)$pdo->query("SELECT COUNT(*) FROM print_agents")->fetchColumn()!==$count)throw new RuntimeException('C69_AGENT_IDENTITY');
if($pdo->query("SELECT token_hash FROM print_agents WHERE id=".$agentId)->fetchColumn()!==hash('sha256',$token))throw new RuntimeException('C69_TOKEN_BINDING');
$args=['request_id'=>'c59-old-claim','agent_version'=>'6.2.13','protocol_version'=>4,'limit'=>1,'ready_destination_keys'=>['prep_shared']];
try{$printing->claim($agent,$args);throw new RuntimeException('C69_ARCHIVED_CLAIM_REPLAYED');}catch(\Sokna\Local\Domain\Printing\PrintException $e){if($e->errorCode!=='disaster_print_archived')throw $e;}
$args['request_id']='c69-empty-after-restore';$empty=$printing->claim($agent,$args);
if(count($empty['jobs'])!==0)throw new RuntimeException('C69_OLD_JOBS_VISIBLE');
$printing->heartbeat($agent,['agent_version'=>'6.2.13','sqlite_health'=>'ok','printers'=>[['name'=>'C59-NO-SPOOL','automation_capable'=>true,'driver'=>'C69 synthetic','port'=>'DISPOSABLE_NO_SPOOL']]]);
$job=$printing->enqueueTest('prep_shared','c69-new-test',$actor);
$args['request_id']='c69-new-claim';$new=$printing->claim($agent,$args);
if(count($new['jobs'])!==1||!isset($new['jobs'][0]['attempt']['id']))throw new RuntimeException('C69_NEW_CLAIM');
$attempt=(int)$new['jobs'][0]['attempt']['id'];$st=$pdo->prepare("SELECT COUNT(*) FROM print_attempts a JOIN print_jobs j ON j.id=a.job_id WHERE a.id=? AND j.id=? AND j.recovery_archived_at IS NULL AND a.agent_id=?");$st->execute([$attempt,(int)$job['job_id'],$agentId]);if((int)$st->fetchColumn()!==1)throw new RuntimeException('C69_NEW_JOB_IDENTITY');
$again=$printing->claim($agent,$args);
if(!$again['idempotent']||(int)$again['jobs'][0]['attempt']['id']!==$attempt)throw new RuntimeException('C69_NEW_CLAIM_RETRY');
echo json_encode(['status'=>'PASS_NATIVE_RESTORED_DB_PAIRING_AND_CLAIM_BOUNDARY','same_agent'=>true,'preconfirm_token_rejected'=>true,'exchange_retry'=>true,'confirm_retry'=>true,'old_claim_rejected'=>true,'old_jobs_invisible'=>true,'new_test_claim_idempotent'=>true,'actual_spool'=>false,'scm_activation'=>false,'operational_ready'=>false,'production_authorized'=>false],JSON_THROW_ON_ERROR);
'''
  result=json.loads(php_run(rotation,(root,str(agent))))
  assert result['status']=='PASS_NATIVE_RESTORED_DB_PAIRING_AND_CLAIM_BOUNDARY'
  assert json.loads((data/'Installer/disaster-v1/current.json').read_text(encoding='utf-8-sig'))==j
  assert subprocess.check_output(['powershell','-NoProfile','-NonInteractive','-Command',"(Get-Service SoknaApache).Status.ToString()"],text=True).strip()=='Stopped'
  result.update(native_windows=True,real_mariadb=True,target_web_sha256=target_web_sha,restore_transaction=j['Transaction'],writer_fence_preserved=True)
  (out/'c69-pairing-claim-receipt.json').write_text(json.dumps(result,indent=2))
 raise SystemExit(0)

passphrase='fixture-'+secrets.token_urlsafe(24)
source='sokna_ci_c58_source';target='sokna_ci_c58_target'
source_id=setup(source)
query("INSERT INTO settings(setting_key,setting_value) VALUES('qa.c58.restore.marker','preserve-5817'); INSERT INTO print_jobs(public_token,idempotency_key,job_type,destination_key,status,payload_json,content_sha256,entity_type) VALUES(REPEAT('8',32),'qa-c58-old-print','test','prep_shared','pending','{}',SHA2('{}',256),'test');",source)
d=gui('export');manifest=(d/'manifest-path.txt').read_text(encoding='utf-8-sig').strip();assert P(manifest).is_file()
(d/'manifest-path.txt').unlink()
# Keep all source data/identity in the disposable fixture, do not erase it.
archive=tmp/'c58-source-app-retained';archive.mkdir()
for name in ('config.php','install.lock'):
 shutil.move(root/name,archive/name)
shutil.move(web/'.sokna-installation.json',archive/'.sokna-installation.json')
for p in (root/'Data').iterdir():
 if p.name.casefold()=='mariadb':continue
 shutil.move(p,archive/p.name)
target_id=setup(target);assert target_id!=source_id
data=P(os.environ['ProgramData'])/'SOKNA';q=data/'print-worker'
mode=os.environ['SOKNA_C58_FIXTURE'];assert mode in ('fresh','retained-queue')
assert not q.exists()
queue_pin=None
if mode=='retained-queue':
 q.mkdir(parents=True)
 # sqlite3.Connection.__exit__ commits/rolls back, but does NOT close.
 # Match the real quiesced print-worker boundary before attempting Directory.Move.
 from contextlib import closing
 with closing(sqlite3.connect(q/'queue.db')) as c:
  with c:
   c.execute('CREATE TABLE local_jobs(attempt_id INTEGER PRIMARY KEY,state TEXT,local_receipt_id TEXT)')
   c.execute("INSERT INTO local_jobs VALUES(5817,'Unknown','disposable-old-receipt')")
  c.execute('PRAGMA wal_checkpoint(TRUNCATE)').fetchall()
  assert c.execute('PRAGMA quick_check').fetchone()==('ok',)
 queue_pin=sha(q/'queue.db')
 # Exercise the actual Windows rename boundary before the product action.
 # No byte changes and no old queue is dropped.
 probe=q.with_name('print-worker-c59-preflight')
 assert not probe.exists()
 q.rename(probe);probe.rename(q)
 assert sha(q/'queue.db')==queue_pin
# Deliberate native lock only in the disposable retained-queue test.
# Hold a file handle without FILE_SHARE_DELETE so the actual archive move fails.
import ctypes
from ctypes import wintypes
k=ctypes.WinDLL('kernel32',use_last_error=True)
k.CreateFileW.argtypes=[wintypes.LPCWSTR,wintypes.DWORD,wintypes.DWORD,wintypes.LPVOID,wintypes.DWORD,wintypes.DWORD,wintypes.HANDLE]
k.CreateFileW.restype=wintypes.HANDLE
k.CloseHandle.argtypes=[wintypes.HANDLE]
k.CloseHandle.restype=wintypes.BOOL
h=k.CreateFileW(str(q/'queue.db'),0x80000000,3,None,3,0x80,None)
assert h not in (None,ctypes.c_void_p(-1).value)
try:
 gui('archive-blocked',manifest)
finally:
 assert k.CloseHandle(h)
jd=data/'Installer/disaster-v1/current.json'
blocked=json.loads(jd.read_text(encoding='utf-8-sig'))
assert blocked['Phase']=='archive_planned' and sha(q/'queue.db')==queue_pin
assert not P(blocked['ArchivePath']).exists()
assert query("SELECT COUNT(*) FROM settings WHERE setting_key='qa.c58.restore.marker'",target)=='0'
assert subprocess.check_output(['powershell','-NoProfile','-NonInteractive','-Command',"(Get-Service SoknaApache).Status.ToString()"],text=True).strip()=='Stopped'
gui('resume',manifest)
resumed=json.loads(jd.read_text(encoding='utf-8-sig'))
assert resumed['Transaction']==blocked['Transaction'] and resumed['ArchivePath']==blocked['ArchivePath']
(out/'resume-receipt.json').write_text(json.dumps({'status':'PASS_NATIVE_ARCHIVE_FAILURE_AND_EXPLICIT_RESUME','actual_windows_sharing_violation':True,'old_queue_unchanged_before_resume':True,'target_not_mutated_before_resume':True,'writers_fenced':True,'same_transaction':True,'new_gui_confirmation':True,'operational_ready':False},indent=2))
assert query("SELECT setting_value FROM settings WHERE setting_key='qa.c58.restore.marker'",target)=='preserve-5817'
assert query("SELECT COUNT(*) FROM print_jobs WHERE idempotency_key='qa-c58-old-print' AND recovery_archived_at IS NOT NULL AND status='pending'",target)=='1'
assert query("SELECT COUNT(*) FROM print_jobs WHERE idempotency_key='qa-c58-old-print' AND recovery_archived_at IS NULL",source)=='1'
assert query("SELECT setting_value FROM settings WHERE setting_key='installation.id'",target)==target_id
assert query('SELECT COUNT(*) FROM schema_migrations',target)=='98'
assert not q.exists()
jd=data/'Installer/disaster-v1/current.json';j=json.loads(jd.read_text(encoding='utf-8-sig'))
assert j['Phase']=='local_restore_committed_pairing_pending'
if queue_pin:assert sha(P(j['ArchivePath'])/'queue.db')==queue_pin
def state(name):
 r=subprocess.check_output(['powershell','-NoProfile','-NonInteractive','-Command',f"(Get-Service {name}).Status.ToString()"],text=True).strip();return r
assert state('SoknaApache')=='Stopped' and state('SoknaMariaDB')=='Running'
assert subprocess.check_output(['powershell','-NoProfile','-NonInteractive','-Command',"(Get-ItemProperty 'HKLM:\\SYSTEM\\CurrentControlSet\\Services\\SoknaApache').Start"],text=True).strip()=='4'
(out/'integrated-receipt.json').write_text(json.dumps({'status':'PASS_C58_PREPARED_TARGET_GUI_SCHEMA3','scenario':mode,'native_windows':True,'actual_hn4_web_sha256':sha(candidate[0]),'real_gui_export':True,'real_gui_restore':True,'real_mariadb':True,'source_unchanged':True,'target_identity_preserved':True,'source_print_pending_unchanged':True,'target_print_history_archived':True,'physical_sqlite_preserved':bool(queue_pin),'apache_fenced':True,'database_running':True,'pristine_target_only':True,'same_machine_fixture':True,'old_agent_native_pairing_tested':False,'full_offline_kit':False,'operational_ready':False,'production_authorized':False},indent=2))
