#!/usr/bin/env python3
"""Pre-release test of the existing Maintenance DB helper on two disposable databases.
No installation, Stage/Activate, trust configuration, or release authorization.
The original QA archive is always immutable. Only receipts leave the runner.
"""
import hashlib, io, json, os, pathlib, re, shutil, stat, subprocess, time, zipfile

P = pathlib.Path
H = lambda b: hashlib.sha256(b).hexdigest()
OPS = P(__file__).resolve().parents[2]
DB = 'sokna_update_rehearsal'
PASSWORD = 'fixture-db-only'

def need(ok, label):
    if not ok:
        raise RuntimeError(label)

def read_json(p):
    return json.loads(p.read_bytes())

def archive(raw):
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        names = z.namelist()
        need(len(names) == len(set(names)) and z.testzip() is None, 'ARCHIVE_INTEGRITY')
        need(all(n and not P(n).is_absolute() and '..' not in P(n).parts and '\\' not in n
                 and ':' not in n and not i.is_dir() and not stat.S_ISLNK(i.external_attr >> 16)
                 for n, i in zip(names, z.infolist())), 'ARCHIVE_UNSAFE_PATH')
        return {n: z.read(n) for n in names}

def read_package(path, digest, web_digest):
    raw = path.read_bytes()
    need(H(raw) == digest, 'OUTER_SHA256')
    z = archive(raw)
    m = json.loads(z['release-set.json'])
    w = z['artifacts/local/web.zip']
    need(m['format'] == 'sokna-maintenance-release-set-v2.1' and m['release_type'] == 'local_only', 'FORMAT')
    need(H(w) == web_digest == m['artifacts']['local-web']['sha256'], 'WEB_SHA256')
    files = archive(w)
    ident = m['targets']['local']
    tree = H(''.join(n+'\0'+H(b)+'\n' for n,b in sorted(files.items())).encode())
    need(tree == ident['managed_tree_sha256'] and len(files) == ident['managed_files'], 'MANAGED_TREE')
    need(not {'config.php','install.lock'}.intersection(files), 'MUTABLE_INSTALL_STATE')
    need(files['VERSION.txt'].decode().strip() == ident['version'], 'VERSION')
    sql = {P(n).stem:H(b) for n,b in sorted(files.items()) if n.startswith('database/migrations/') and n.endswith('.sql')}
    need(sql and all(re.fullmatch(r'\d{4}_[a-z0-9_]+', n) for n in sql), 'MIGRATION_CATALOG')
    fp = 'migration-ledger-sha256-v1:'+H(''.join(n+'\0'+h+'\n' for n,h in sorted(sql.items())).encode())
    need(fp == ident['schema_fingerprint'] and max(sql) == ident['migration_head'], 'SCHEMA_IDENTITY')
    return m, files, sql

def inputs(request, active, register, target, origin):
    need(request['scope'] == 'QA_ONLY_NOT_INSTALL' and request['production_authorized'] is False, 'REQUEST_SCOPE')
    p = request['rehearsal']; cp = request['checkpoint']
    pin = register['checkpoints'][cp]['sources']['local']
    a = active['components']['local']
    need(active['active_checkpoint'] == cp and active['development_only'] is True and active['production_installable'] is False
         and a['sha256'] == pin['zip_sha256'] and a['git_tree_sha'] == request['source_tree'], 'SOURCE_IDENTITY')
    profile = pin['qa_candidate_metadata']['local-maintenance-update']
    need(profile['package_sha256'] == p['candidate_sha256'] and profile['web_sha256'] == p['candidate_web_sha256'], 'REGISTERED_QA_IDENTITY')
    m, files, sql = read_package(target, p['candidate_sha256'], p['candidate_web_sha256'])
    old, source, prev = read_package(origin, p['baseline_sha256'], p['baseline_web_sha256'])
    need(m['for_install'] is False and m['production_pass'] is False and m['signature'] is None
         and m['status'] == 'QA_ONLY_NOT_INSTALL' and m['qa_notes']['source_sha256'] == pin['zip_sha256'], 'QUARANTINE_REQUIRED')
    need({'local':old['targets']['local']} in m['supported_baselines'], 'EXACT_SUPPORTED_BASELINE')
    added = sorted(set(sql)-set(prev)); need(added and all(sql.get(n)==h for n,h in prev.items()) and min(added)>max(prev), 'APPEND_ONLY_SCHEMA')
    need(added == m['database']['local']['migration_dag'], 'EXACT_MIGRATION_DAG')
    fault = p['interrupt_migration']; table = p['interrupt_table']
    need(fault in added and fault != added[0] and re.fullmatch(r'[a-z][a-z0-9_]{0,62}',table), 'FAULT_SCOPE')
    need(re.search(rb'(?im)^\s*ALTER TABLE\s+'+table.encode()+rb'\b',files['database/migrations/'+fault+'.sql']), 'FAULT_TARGET_STATEMENT')
    o,t = old['targets']['local'],m['targets']['local']
    plan = dict(SourceFingerprint=o['schema_fingerprint'],TargetFingerprint=t['schema_fingerprint'],SourceHead=o['migration_head'],TargetHead=t['migration_head'],SourceCount=len(prev),TargetCount=len(sql))
    return source,files,sorted(prev),sorted(sql),plan

SEED = r'''<?php
declare(strict_types=1);
$root=$argv[1];$db='sokna_update_rehearsal';
if(getenv('GITHUB_ACTIONS')!=='true'||getenv('RUNNER_ENVIRONMENT')!=='github-hosted'||getenv('SOKNA_QA_DISPOSABLE')!=='YES')exit(2);
require $root.'/Web/bootstrap.php';
$setup=new \Sokna\Local\Setup\BrowserSetupService($root,$root.'/Web');
$setup->installNew(['data_dir'=>$root.'/Data','db'=>['host'=>'127.0.0.1','port'=>'3306','name'=>$db,'user'=>'root','pass'=>'fixture-db-only'],'admin_user'=>'rehearsal-owner','admin_password'=>'Disposable-rehearsal-owner-123','cafe_name'=>'Synthetic release rehearsal','table_count'=>2]);
$cfg=require $root.'/config.php';$core=sokna_local_bootstrap($cfg);$p=$core->database();
$actor=$p->query("SELECT id,role FROM users WHERE username='rehearsal-owner'")->fetch(PDO::FETCH_ASSOC);
$customer=$core->subscribers()->create(['name'=>'Synthetic retained balance','mobile'=>'09000000151','active'=>true],$actor);
$issued=$core->financialPeriods()->issueDocumentNumber(gmdate('Y-m-d H:i:s'),(int)$actor['id']);
$p->beginTransaction();try{$entry=$core->subscribers()->insertLedgerTx((int)$customer['id'],'invoice',235000,(int)$actor['id'],(int)$issued['period']['id'],null,null,'Synthetic rehearsal witness',null,null,'rehearsal-balance');$p->commit();}catch(Throwable $e){if($p->inTransaction())$p->rollBack();throw $e;}
if((int)$entry['balance_after']!==235000)exit(4);
$p->prepare('INSERT INTO print_jobs(public_token,idempotency_key,job_type,destination_key,status,payload_json,content_sha256,entity_type) VALUES(?,?,\'test\',\'prep_shared\',\'pending\',\'{}\',?,\'test\')')->execute([str_repeat('1',32),'rehearsal-pending',hash('sha256','{}')]);
echo 'SEED_OK';
'''

def main():
    need(os.getenv('GITHUB_ACTIONS')=='true' and os.getenv('RUNNER_ENVIRONMENT')=='github-hosted' and os.getenv('RUNNER_OS')=='Linux' and os.getenv('SOKNA_QA_DISPOSABLE')=='YES', 'HOSTED_DISPOSABLE_ONLY')
    temp=P(os.environ['RUNNER_TEMP']).resolve(); lab=temp/'local-update-rehearsal'; lab.mkdir()
    report=temp/'local-update-rehearsal-receipt'; report.mkdir()
    q=read_json(OPS/'factory-request.json'); p=q['rehearsal']
    result=dict(status='FAIL',scope='EXACT_MAINTENANCE_DB_HELPER_COMPONENT_REHEARSAL',checks={},candidate_sha256=p['candidate_sha256'],baseline_sha256=p['baseline_sha256'],web_sha256=p['candidate_web_sha256'],maintenance_ref=p['maintenance_ref'],stage_tested=False,activation_tested=False,windows_binary_tested=False,distribution_authorized=False)
    def save(): (report/'receipt.json').write_text(json.dumps(result,indent=2)+'\n')
    def check(v,k):
        result['checks'][k]=bool(v);save();need(v,k);print('PASS '+k,flush=True)
    def cmd(args, data=None, timeout=180, env=None):
        return subprocess.run(args,input=data,stdout=subprocess.PIPE,stderr=subprocess.PIPE,env=env,timeout=timeout)
    cli=shutil.which('mariadb'); dump=shutil.which('mariadb-dump'); need(cli and dump,'MARIADB_CLIENT_MISSING')
    env=dict(os.environ,MYSQL_PWD=PASSWORD)
    def mysql_args(port, db=True): return [cli,'--no-defaults','--protocol=tcp','--host=127.0.0.1',f'--port={port}','--user=root','--batch','--skip-column-names','--unbuffered']+([DB] if db else [])
    def sql(port,query,db=True):
        r=cmd(mysql_args(port,db)+['--execute='+query],env=env);need(r.returncode==0,'FIXTURE_QUERY_FAILED');return r.stdout.decode().strip()
    def versions(port): return sql(port,'SELECT version FROM schema_migrations ORDER BY version').splitlines()
    try:
        for k in ('candidate_file','baseline_file'): need(P(p[k]).name==p[k] and p[k].endswith('.zip'),'ARCHIVE_FILENAME')
        target=temp/'rehearsal-candidate'/p['candidate_file']; origin=temp/'rehearsal-baseline'/p['baseline_file']
        old,web,prev,expected,plan=inputs(q,read_json(OPS/'active-source.json'),read_json(OPS/'source-register.json'),target,origin)
        helper=temp/'rehearsal-maintenance/windows/maintenance/src/Sokna.Maintenance.Core/RoutineLocalDatabase.php'
        raw=helper.read_bytes(); blob=hashlib.sha1(b'blob '+str(len(raw)).encode()+b'\0'+raw).hexdigest()
        check(blob==p['helper_git_blob'],'exact_existing_helper_and_package_inputs')
        for side,files in [('source',old),('target',web)]:
            root=lab/side; (root/'Data').mkdir(parents=True)
            for n,b in files.items():
                f=root/'Web'/n; f.parent.mkdir(parents=True,exist_ok=True); f.write_bytes(b)
        source=lab/'source'; target_root=lab/'target'; seed=lab/'seed.php'; seed.write_text(SEED)
        check(sql(3306,'SELECT @@hostname',False)!=sql(3307,'SELECT @@hostname',False),'independent_database_servers')
        for port in (3306,3307):
            check(sql(port,"SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='"+DB+"'",False)=='0','fresh_schema_'+str(port))
        sql(3306,'CREATE DATABASE '+DB+' CHARACTER SET utf8mb4',False)
        r=cmd(['php',str(seed),str(source)]);check(r.returncode==0 and r.stdout.endswith(b'SEED_OK'),'real_baseline_setup_and_business_seed')
        check(versions(3306)==prev,'exact_baseline_ledger')
        cfg=source/'config.php'; cfgsha=H(cfg.read_bytes()); backup=lab/'synthetic-before.sql'
        # New local config points only at the independently restored fixture DB.
        conf=lab/'clone-config.php';conf.write_text("<?php $c=require $argv[1];$c['db']['host']='127.0.0.1';$c['db']['port']=3307;$c['app']['data_dir']=$argv[2];file_put_contents($argv[3],'<?php return '.var_export($c,true).';');")
        r=cmd(['php',str(conf),str(cfg),str(target_root/'Data'),str(target_root/'config.php')]);check(r.returncode==0,'independent_config')
        # The target photo bundle validates its own adjacent config and writable media root even in preflight.
        shutil.copytree(source/'Data/guest-media',target_root/'Data/guest-media')
        def helper_args(root,mode,pl=plan):
            return ['php',str(helper),str(root),str(source/'Web'),str(target_root/'Web'),mode,json.dumps(pl),str(backup),dump]
        def helper_ok(root,mode,pl=plan):
            r=cmd(helper_args(root,mode,pl));return r.returncode==0 and r.stdout==b'SOKNA_DATABASE_OK'
        # Snapshot original column values, independent of added schema columns.
        cols={}
        for table in ('subscribers','subscriber_ledger','print_jobs','financial_periods','users','print_agents','print_destinations'):
            cols[table]=[l.split('\t',1)[0] for l in sql(3306,'SHOW COLUMNS FROM `'+table+'`').splitlines()]
            need(all(re.fullmatch(r'[A-Za-z0-9_]+',c) for c in cols[table]),'FIXTURE_COLUMNS')
        def witness(port):
            d={t:H('\n'.join(sorted(sql(port,'SELECT '+','.join('`'+c+'`' for c in cs)+' FROM `'+t+'`').splitlines())).encode()) for t,cs in cols.items()}
            d['installation']=H(sql(port,"SELECT setting_value FROM settings WHERE setting_key='installation.id'").encode());return d
        before=witness(3306)
        check(sql(3306,"SELECT balance_after FROM subscriber_ledger WHERE idempotency_key='rehearsal-balance'")=='235000','nonempty_balance_witness')
        check(helper_ok(source,'inspect') and helper_ok(source,'preflight') and helper_ok(source,'backup-preflight'),'actual_helper_readonly_preflight')
        check(witness(3306)==before and versions(3306)==prev and not backup.exists(),'preflight_no_data_or_backup_mutation')
        check(helper_ok(source,'backup') and backup.stat().st_size>200,'actual_helper_backup')
        result['backup_sha256']=H(backup.read_bytes());save()
        with backup.open('rb') as f:
            r=subprocess.run(mysql_args(3307,False),stdin=f,stdout=subprocess.PIPE,stderr=subprocess.PIPE,env=env,timeout=180)
        check(r.returncode==0 and versions(3307)==prev and witness(3307)==before,'exact_dump_independent_restore')
        # Verify the exact helper refuses wrong plan before any forward migration.
        invalid={**plan,'TargetFingerprint':'migration-ledger-sha256-v1:'+'0'*64}
        r=cmd(helper_args(target_root,'preflight',invalid));check(r.returncode==66 and versions(3307)==prev and witness(3307)==before,'wrong_fingerprint_rejected_pre_mutation')
        check(helper_ok(target_root,'preflight'),'clone_preflight')
        table=p['interrupt_table']; fault=p['interrupt_migration']
        lock=subprocess.Popen(mysql_args(3307),stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE,env=env,text=True,bufsize=1)
        worker=None
        try:
            lock.stdin.write('LOCK TABLES `'+table+'` READ; SELECT \'LOCKED\';\n');lock.stdin.flush();need(lock.stdout.readline().strip()=='LOCKED','METADATA_LOCK_FAILED')
            worker=subprocess.Popen(helper_args(target_root,'apply'),stdout=subprocess.PIPE,stderr=subprocess.PIPE)
            deadline=time.monotonic()+35;found=False
            while time.monotonic()<deadline and worker.poll() is None:
                rows=sql(3307,"SELECT COUNT(*) FROM schema_migration_statements WHERE version='"+fault+"' AND state='running'")
                blocked=sql(3307,"SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB='"+DB+"' AND STATE LIKE '%metadata lock%' AND INFO LIKE 'ALTER TABLE "+table+"%'")
                if rows=='1' and blocked=='1': found=True;break
                time.sleep(.15)
            check(found and versions(3307)==[n for n in expected if n<fault],'real_forward_interruption_witness')
            worker.kill();worker.communicate(timeout=10)
        finally:
            if worker is not None and worker.poll() is None: worker.kill();worker.communicate(timeout=10)
            if lock.poll() is None:
                lock.stdin.write('UNLOCK TABLES; quit;\n');lock.stdin.flush();lock.communicate(timeout=10)
        check(sql(3307,"SELECT COUNT(*) FROM schema_migration_statements WHERE version='"+fault+"' AND state='running'")=='1','durable_incomplete_statement_journal')
        r=cmd(helper_args(target_root,'inspect'));check(r.returncode==67,'baseline_inspection_rejected_after_forward_progress')
        check(helper_ok(target_root,'apply'),'actual_helper_forward_resume')
        check(versions(3307)==expected and sql(3307,"SELECT COUNT(*) FROM schema_migration_statements WHERE state<>'applied'")=='0','target_ledger_complete_no_pending_journal')
        check(witness(3307)==before and sql(3307,"SELECT status FROM print_jobs WHERE idempotency_key='rehearsal-pending'")=='pending','business_and_pending_print_preserved')
        ledger=sql(3307,'SELECT version,ordinal_no,statement_sha256,state,started_at,applied_at FROM schema_migration_statements ORDER BY version,ordinal_no')
        check(helper_ok(target_root,'apply') and ledger==sql(3307,'SELECT version,ordinal_no,statement_sha256,state,started_at,applied_at FROM schema_migration_statements ORDER BY version,ordinal_no'),'reapply_is_noop')
        check(versions(3306)==prev and witness(3306)==before and H(cfg.read_bytes())==cfgsha,'source_identity_and_business_unchanged')
        check(H(backup.read_bytes())==result['backup_sha256'] and H(target.read_bytes())==p['candidate_sha256'],'original_dump_and_qa_bytes_unchanged')
        result.update(status='PASS',before=len(prev),after=len(expected),interrupt_migration=fault);save()
    except Exception as e:
        result['failure']=str(e) if re.fullmatch(r'[A-Za-z0-9_]+',str(e)) else type(e).__name__;save();raise RuntimeError(result['failure']) from None
    finally:
        # Never publish dumps/configs/credentials. The hosted runner is disposable.
        shutil.rmtree(lab,ignore_errors=True)

if __name__=='__main__': main()
