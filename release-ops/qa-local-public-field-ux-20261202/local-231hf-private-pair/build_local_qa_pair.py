#!/usr/bin/env python3
"""Produce a private, non-installable Local QA pair using the existing v2.1 layout.
All inputs are exact pins. Never publish or authorize install. No new release engine.
"""
import argparse, copy, hashlib, io, json, pathlib, zipfile, re
P=pathlib.Path
H=lambda b:hashlib.sha256(b).hexdigest()
J=lambda v:(json.dumps(v,ensure_ascii=False,sort_keys=True,separators=(',',':'))+'\n').encode()
PARENT='97afd01e545c12ca072f2ffe6aae6ab9924c40cf3716070694e67f3f8e2fdc2c'
LOCAL_PINS='2788851b3d8b6035b8e86084dfe4ff0fff9a92efd35a6f14cbe30ae5c62750d0'
PUBLIC_PINS='d42161d0e2267c95680720e94aa5d0bfc349d000ab479b1668fcef254b81cc98'
PREVIEW='87351c9cd5322fd69558ddee3290e2b096eac5b0d564dbd2104d3074d5fb0c2f'
VERSION='3.0.0-g6.2-workspace.231hf-cumulative-qa-20261204'
RID='sokna-qa-only-'+VERSION
META={'VERSION.txt','resources/release-identity-v1.json','resources/build-provenance.json','resources/SHARED_STAFF_UI_MANIFEST.json'}
FUNCTIONAL={'src/Domain/PublicEdge/PublicEdgePublisherService.php','public/assets/system-diagnostics.js','public/assets/subscribers-workspace.js'}
def readzip(buf):
    with zipfile.ZipFile(io.BytesIO(buf)) as z:
        names=z.namelist();assert len(names)==len(set(names)) and z.testzip() is None
        assert all(not n.startswith('/') and '\\' not in n and '..' not in P(n).parts for n in names)
        return {n:z.read(n) for n in names if not n.endswith('/')}
def zipbytes(files):
    out=io.BytesIO()
    with zipfile.ZipFile(out,'w',zipfile.ZIP_DEFLATED) as z:
        for n,b in sorted(files.items()):
            i=zipfile.ZipInfo(n,(2026,12,4,0,0,0));i.compress_type=zipfile.ZIP_DEFLATED;i.create_system=3;i.external_attr=0o100644<<16;z.writestr(i,b)
    raw=out.getvalue();assert readzip(raw)==files;return raw
def tree(files,withsize=False):
    return H(''.join(n+'\0'+(str(len(b))+'\0' if withsize else '')+H(b)+'\n' for n,b in sorted(files.items())).encode())
def loadroot(root,pinfile,digest,count):
    assert H(pinfile.read_bytes())==digest
    pins=json.loads(pinfile.read_bytes())['files'];assert len(pins)==count
    assert not (root/'config.php').exists() and not (root/'install.lock').exists()
    files={p.relative_to(root).as_posix():p.read_bytes() for p in root.rglob('*') if p.is_file() and not p.is_symlink()}
    assert {n:H(b) for n,b in files.items()}==pins,'source byte drift'
    return files

def build(a):
    local=loadroot(a.local,a.local_pins,LOCAL_PINS,629);pub=loadroot(a.public,a.public_pins,PUBLIC_PINS,267)
    assert H(a.parent.read_bytes())==PARENT
    outer=readzip(a.parent.read_bytes());old=readzip(outer['artifacts/local/web.zip']);m=json.loads(outer['release-set.json'])
    assert tree(old)==m['targets']['local']['managed_tree_sha256']
    assert set(local)==set(old) and {n for n in old if old[n]!=local[n]}==FUNCTIONAL
    mig=lambda d:{n:b for n,b in d.items() if n.startswith('database/migrations/') and n.endswith('.sql')}
    assert len(mig(local))==94 and mig(local)==mig(old) and len(mig(pub))==13
    assert H(a.preview.read_bytes())==PREVIEW
    shared=json.loads(a.preview.read_bytes());assert len(shared['files'])==25 and len(shared['host_exceptions'])==12
    for row in shared['files']:
        assert H(local[row['local_path']])==H(pub[row['public_path']])==row['sha256']
    for row in shared['host_exceptions']:
        assert H(local[row['local_path']])==row['local_sha256'] and H(pub[row['public_path']])==row['public_sha256']
    assert H(''.join(r['local_path']+'\0'+r['sha256']+'\n' for r in sorted(shared['files'],key=lambda x:x['local_path'])).encode())==shared['artifact_sha256']
    shared['local_version']=VERSION
    sharedbytes=(json.dumps(shared,ensure_ascii=False,sort_keys=True,indent=2)+'\n').encode()
    before=dict(local);local['resources/SHARED_STAFF_UI_MANIFEST.json']=sharedbytes;local['VERSION.txt']=(VERSION+'\n').encode()
    meta=json.loads(local['resources/release-identity-v1.json']);ex=set(meta['source']['digest_excludes']);assert ex=={'resources/release-identity-v1.json','resources/build-provenance.json'}
    assert meta['baseline']['source_versions']==[b['local']['version'] for b in m['supported_baselines']]
    meta.update(version=VERSION,release_set_id=RID)
    meta['source'].update(canonical_tree_sha256=tree({n:b for n,b in local.items() if n not in ex},True),source_ref='Exact cumulative QA source SHA256:'+LOCAL_PINS)
    local['resources/release-identity-v1.json']=J(meta)
    prov=json.loads(local['resources/build-provenance.json']);prov.update(version=VERSION,release_set_id=RID,classification='QUARANTINED_EXACT_CANDIDATE',qualification_scope='New cumulative 231hf source-only package pair; exact native acceptance NOT RUN',parent_package_sha256=PARENT,consolidated_source_sha256=LOCAL_PINS,operator_warning='NOT INSTALL; fresh native and field acceptance NOT RUN',production_host_install_verified=False,target_host_install_verified=False,installed_host_accepted=False,full_business_acceptance=False,public_unchanged=True)
    local['resources/build-provenance.json']=J(prov)
    assert {n for n in local if local[n]!=before[n]}==META
    assert sorted(local)==sorted(json.loads(local['resources/local-managed-files-v1.json'])['files'])
    assert mig(local)==mig(old)
    web=zipbytes(local)
    m.update(release_set_id=RID,sequence=202612040001,created_at='2026-12-04T00:00:00Z',for_install=False,production_pass=False,status='QA_ONLY_NOT_INSTALL',signature=None)
    m['targets']['local'].update(version=VERSION,release_id=RID,managed_tree_sha256=tree(local))
    m['artifacts']['local-web'].update(sha256=H(web),size_bytes=len(web))
    # No inherited historical qualification is promoted to the fresh exact target.
    for k in ('business_backup_consistency_real_mariadb','canary','real_mariadb','real_windows','recovery_console_web_down','real_public_host','clean_machine_remote_restore','remote_vault_real_host'):
        m['qualification'][k]=False
    m['qa_notes'].update(operator_install_allowed=False,cafe_production_approved=False,field_install_verified=False,current_web_sha256=H(web),parent_package_sha256=PARENT,source_sha256=LOCAL_PINS,qualification_scope='Source-byte checks only; 231hf native/field acceptance NOT RUN',installation='PRIVATE QA ONLY; NOT INSTALL',scope='QA_ONLY_NOT_INSTALL')
    assert len(m['supported_baselines'])==2
    assert m['pre_update_backup_policy']==json.loads(outer['release-set.json'])['pre_update_backup_policy']
    update=zipbytes({'artifacts/local/web.zip':web,'release-set.json':J(m)})
    a.out.mkdir(exist_ok=False)
    cn='LOCAL-231HF-CLEAN-WEB-QA-NOT-INSTALL.zip';un='LOCAL-231HF-HB-GF-UPDATE-QA-NOT-INSTALL.zip'
    (a.out/cn).write_bytes(web);(a.out/un).write_bytes(update)
    assert readzip(update)['artifacts/local/web.zip']==(a.out/cn).read_bytes()
    receipt={'status':'QA_PAIR_SOURCE_AND_BYTE_PARITY_PASS_NOT_INSTALL','production_authorized':False,'operator_install_allowed':False,'native_acceptance':'NOT_RUN','factory_workflow_executed':False,'version':VERSION,'source_parent_sha256':PARENT,'local_source_pins_sha256':LOCAL_PINS,'public_source_pins_sha256':PUBLIC_PINS,'managed_files':len(local),'migrations':len(mig(local)),'target_tree_sha256':tree(local),'canonical_source_tree_sha256':meta['source']['canonical_tree_sha256'],'shared_manifest_sha256':H(sharedbytes),'shared_manifest_ledger_sha256':shared['artifact_sha256'],'functional_changes':sorted(FUNCTIONAL),'metadata_changes':sorted(META),'all_remaining_parent_files_unchanged':True,'exact_clean_equals_update_inner_web':True,'supported_baselines':m['supported_baselines'],'packages':{cn:H(web),un:H(update)},'target':m['targets']['local'],'qualification':'PRIVATE_STATIC_QA_ONLY'}
    (a.out/'receipt.json').write_bytes(J(receipt));print(json.dumps(receipt,indent=2))

def need(ok,why):
    if not ok: raise ValueError(why)

def pinned_json(path,digest):
    need(path.is_file() and not path.is_symlink() and re.fullmatch(r'[a-f0-9]{64}',digest or ''),'JSON_PIN_REQUIRED')
    raw=path.read_bytes();need(H(raw)==digest,'JSON_SHA_MISMATCH')
    return json.loads(raw)

def local_ledger(files):
    from db_gate import migrations
    sql={P(n).stem:digest for n,digest in migrations(files).items()}
    need(bool(sql),'LOCAL_MIGRATIONS_REQUIRED')
    return sorted(sql),'migration-ledger-sha256-v1:'+H(''.join(n+'\0'+sql[n]+'\n' for n in sorted(sql)).encode())

def exact_local_identity(files):
    i=json.loads(files['resources/release-identity-v1.json'])
    ids,fp=local_ledger(files)
    return dict(release_id=i['release_set_id'],version=i['version'],managed_tree_sha256=tree(files),managed_files=len(files),
        schema_fingerprint=fp,migration_head=ids[-1],authority_epoch_policy='preserved')

def registered_web(source,checkpoint,version,active,register,registry,identity_file,identity_sha,shared=None,shared_sha=None):
    """Same existing Web format; no previous product, Clean or Update package."""
    import sys,tempfile
    sys.path.insert(0,str(P(__file__).resolve().parents[2]))
    from audit import audit,short_version_code
    from intake import inspect_active
    need(re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9._-]{3,119}',version) and re.fullmatch(r'23[12][a-z0-9]+',short_version_code(version))
         and re.search(r'(?:^|-)qa(?:-|$)',version,re.I),'LOCAL_QA_VERSION_REQUIRED')
    r=inspect_active(source,'local','local-clean',active,register,registry,version,checkpoint)
    need(r['source_status']=='PASS' and r['database_status']=='PASS' and r['source_verified'] is True and r['production_authorized'] is False,
         'LOCAL_SOURCE_INTAKE_FAILED:'+','.join(r['errors']))
    need(set(r['source_release_blockers'])<= {'LOCAL_MAINTENANCE_TARGET_INVENTORY_INCOMPLETE'},'LOCAL_SOURCE_RELEASE_BLOCKER')
    raw=source.read_bytes();need(H(raw)==r['source_sha256'],'LOCAL_SOURCE_CHANGED')
    f=readzip(raw)
    generated={'resources/release-identity-v1.json','resources/build-provenance.json'}
    inv=json.loads(f['resources/local-managed-files-v1.json'])
    need(inv['format']=='sokna-local-managed-files-v1' and inv['schema_version']==1
         and sorted(inv['files'])==sorted(set(f)|generated),'LOCAL_SOURCE_INVENTORY_SCOPE')
    need(not any(n in f for n in ('config.php','install.lock','public/config.php','release-set.json','manifest.json')) and
         not any(n.startswith(('storage/','var/','data/','.git/')) for n in f),'LOCAL_PRIVATE_STATE')
    need(not any(re.search(rb'\$2[aby]\$\d{2}\$[./A-Za-z0-9]{53}|\$argon2(?:id|i)\$',v) for v in f.values()),'LOCAL_EMBEDDED_CREDENTIAL_HASH')
    i=pinned_json(identity_file,identity_sha)
    need(i['format']=='sokna-release-component-identity-v1' and i['schema_version']==1 and i['component']=='local'
         and set(i['source']['digest_excludes'])==generated,'LOCAL_IDENTITY_CONTRACT')
    contracts=i['contracts']
    need(contracts.get('maintenance_control_protocol')=='1.0' and contracts.get('maintenance_web_adapter')=='sokna-maintenance-web-adapter-v1'
         and contracts.get('local_public_contract')==1 and contracts.get('authority_epoch')=='sokna-authority-epoch-v1','LOCAL_OWNER_CONTRACT')
    if 'resources/release-identity-v1.json' in f:
        need(json.loads(f['resources/release-identity-v1.json'])['contracts']==contracts,'LOCAL_SOURCE_CONTRACT_DRIFT')
    n='resources/SHARED_STAFF_UI_MANIFEST.json'
    need((shared is None)==(shared_sha is None),'LOCAL_SHARED_PIN_REQUIRED')
    sm=pinned_json(shared,shared_sha) if shared is not None else json.loads(f[n])
    need(sm['schema']==2 and sm['contract']=='shared-staff-ui-v2' and sm['runtime_dependency_on_local_assets'] is False and
         sm['artifact_sha256_algorithm']=='shared-local-path-sha256-ledger-v2','LOCAL_SHARED_FORMAT')
    common=sm['files'];exceptions=sm['host_exceptions']
    need(bool(common) and len({x['local_path'] for x in common+exceptions})==len(common+exceptions),'LOCAL_SHARED_ROWS')
    for row in common:
        v=f[row['local_path']];need(H(v)==row['sha256'] and len(v)==row['size'],'LOCAL_SHARED_FILE_DRIFT')
    for row in exceptions:
        v=f[row['local_path']];need(H(v)==row['local_sha256'] and len(v)==row['local_size_bytes'],'LOCAL_SHARED_EXCEPTION_DRIFT')
    need(H(''.join(x['local_path']+'\0'+x['sha256']+'\n' for x in sorted(common,key=lambda x:x['local_path'])).encode())==sm['artifact_sha256'],'LOCAL_SHARED_LEDGER_DRIFT')
    before=dict(f);rid='sokna-qa-only-'+version
    sm['local_version']=version;f[n]=(json.dumps(sm,ensure_ascii=False,sort_keys=True,indent=2)+'\n').encode()
    f['VERSION.txt']=(version+'\n').encode()
    canonical={n:v for n,v in f.items() if n not in generated}
    ident=dict(format='sokna-release-component-identity-v1',schema_version=1,component='local',version=version,release_set_id=rid,
        contracts=contracts,baseline={'mode':'exact_compatible_allowlist','source_versions':[]},
        qualification={'tier':'QUARANTINED_EXACT_CANDIDATE','claim_rule':'QA only; NOT INSTALL'},
        source=dict(canonical_file_count=len(canonical),managed_file_count=len(set(f)|generated),canonical_tree_sha256=tree(canonical,True),
                    digest_excludes=sorted(generated),digest_algorithm='sha256(path\\0size\\0file_sha256\\n), lexical path order',
                    source_ref='Exact cumulative QA source SHA256:'+H(raw)))
    f['resources/release-identity-v1.json']=J(ident)
    f['resources/build-provenance.json']=J(dict(format='sokna-build-provenance-v1',version=version,release_set_id=rid,
        classification='QUARANTINED_EXACT_CANDIDATE',consolidated_source_sha256=H(raw),identity_contract_sha256=identity_sha,
        scope='Registered cumulative Local Web QA only',operator_warning='NOT INSTALL; native and field acceptance NOT RUN',
        production_host_install_verified=False,target_host_install_verified=False,installed_host_accepted=False,full_business_acceptance=False,
        staff_accounts_included=False,production_authorized=False))
    allowed=generated|{n,'VERSION.txt'}
    need(set(f)==set(inv['files']) and all(f[n]==v for n,v in before.items() if n not in allowed),'LOCAL_FUNCTIONAL_SOURCE_DRIFT')
    ids,fp=local_ledger(f);need(len(ids)==r['migration_count'],'LOCAL_MIGRATION_COUNT')
    web=zipbytes(f);name='LOCAL-'+short_version_code(version).upper()+'-CLEAN-WEB-QA-NOT-INSTALL.zip'
    with tempfile.TemporaryDirectory() as td:
        p=P(td)/name;p.write_bytes(web);checked=audit(p,expected_kind='local-clean',expected_sha=H(web),registry=registry)
        need(checked['static']=='PASS' and checked['version']==version and checked['release_authorized'] is False,'LOCAL_WEB_AUDIT_FAILED:'+','.join(checked['errors']))
    proof=dict(status='REGISTERED_SOURCE_LOCAL_WEB_QA_ONLY',checkpoint=checkpoint,source_sha256=H(raw),version=version,
        web_file=name,web_sha256=H(web),target=exact_local_identity(f),migrations=len(ids),migration_manifest_sha256=r['migration_manifest_sha256'],
        identity_contract_sha256=identity_sha,shared_manifest_sha256=H(f[n]),functional_source_drift=0,previous_package_inputs=[],
        native_acceptance='NOT_RUN',production_authorized=False,operator_authorized=False)
    return f,web,proof

def read_local_origin(path, raw, row, registry):
    """Admit an immutable historical release-set as an origin, never restamp it.

    HH N08 is a previously accepted outer release-set whose historical Web
    metadata still says N06. A new Clean Web must still pass all current checks.
    """
    from audit import audit
    kind=row.get('baseline_kind','source')
    need(kind in ('source','local-maintenance'),'LOCAL_ORIGIN_KIND')
    need(H(raw)==row['sha256'] and H(path.read_bytes())==row['sha256'],'LOCAL_ORIGIN_SHA')
    if kind=='source':
        checked=audit(path,expected_kind='local-clean',expected_sha=row['sha256'],registry=registry)
        need(checked['static']=='PASS' and checked['release_authorized'] is False,'LOCAL_ORIGIN_WEB_AUDIT_FAILED')
        return exact_local_identity(readzip(raw)),kind
    need(row['sha256']=='c82eb662b05ec096b6151fdc4e116927aa20eb7a417df514ea57b080acd18e4b',
         'LOCAL_HISTORICAL_RELEASE_SET_NOT_PINNED')
    checked=audit(path,expected_kind='local-update',expected_sha=row['sha256'],registry=registry)
    need(checked['static']=='PASS' and checked['release_authorized'] is False,'LOCAL_ORIGIN_RELEASE_SET_AUDIT_FAILED')
    outer=readzip(raw);m=json.loads(outer['release-set.json']);web=outer['artifacts/local/web.zip'];old=readzip(web)
    identity=m['targets']['local'];ids,fp=local_ledger(old)
    need(H(web)=='09de906dc119462c5b0d720fc9a571fe249cdc52d6ad32a6458ae374cf1eb7b2'
         and identity['version']==old['VERSION.txt'].decode().strip()
         and identity['release_id']==m['release_set_id']
         and identity['managed_tree_sha256']==tree(old)
         and identity['managed_files']==len(old)
         and identity['schema_fingerprint']==fp and identity['migration_head']==ids[-1]
         and identity['authority_epoch_policy']=='preserved','LOCAL_HISTORICAL_ORIGIN_IDENTITY')
    return identity,kind


def local_update_from_web(f,web,proof,source,register,registry,catalog,catalog_sha,policy_path,policy_sha,sequence,created,expires):
    """Construct the existing v2.1 release-set envelope; no historical target ZIP."""
    import tempfile
    from audit import audit,short_version_code
    from db_gate import analyze
    from datetime import datetime
    def date(v):
        need(re.fullmatch(r'\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z',v or ''),'RELEASE_TIMESTAMP')
        return datetime.fromisoformat(v.replace('Z','+00:00'))
    need(isinstance(sequence,int) and sequence>0 and date(created)<date(expires),'RELEASE_SEQUENCE_OR_EXPIRY')
    cat=pinned_json(catalog,catalog_sha);policy=pinned_json(policy_path,policy_sha)
    need(policy['format']=='sokna-maintenance-release-set-v2.1' and str(policy['schema_version'])=='2.1' and policy['release_type']=='local_only','MAINTENANCE_CONTRACT_FORMAT')
    need(policy['pre_update_backup_policy']['required'] is True and policy['pre_update_backup_policy']['system_recovery_snapshot_required'] is True
         and policy['pre_update_backup_policy']['on_failure']=='reject_pre_mutation','MAINTENANCE_BACKUP_POLICY')
    need(policy['database']['local']['rollback_after_boundary']=='forbidden' and policy['database']['local']['forward_boundary_phase']=='db_forward_boundary'
         and policy['recovery']['post_db']=='retain_target_updater_forward_recovery_only'
         and policy['recovery']['business_backup_restore']=='clean_target_only','MAINTENANCE_RECOVERY_POLICY')
    need(policy['install_plan']==[dict(component='local-web',mutation=False,phase='preflight'),dict(component='local-web',mutation=False,phase='stage'),dict(component='local-web',mutation=True,phase='activate')],'MAINTENANCE_INSTALL_PLAN')
    q=policy['qualification']
    need(isinstance(q['failure_matrix_cases_required'],int) and q['failure_matrix_cases_required']>0 and bool(q['failure_matrix_id']),'MAINTENANCE_FAILURE_MATRIX_CONTRACT_REQUIRED')
    req=policy['requirements'];need(set(req)=={'maintenance_supervisor_min','update_engine_min'} and all(re.fullmatch(r'\d+\.\d+\.\d+',v) for v in req.values()),'MAINTENANCE_MINIMUMS')
    synthetic=proof['checkpoint']=='SYNTHETIC_QA_ONLY_NO_REAL_SOURCE'
    need(cat.get('synthetic_only') is synthetic and cat.get('production_authorized') is False and 0<len(cat['entries'])<=32,'LOCAL_ORIGIN_SCOPE')
    def item(row):
        n=row['file'];pin=row['sha256']
        need(re.fullmatch(r'[A-Za-z0-9_.-]{1,200}',n) and n not in ('.','..'),'LOCAL_ORIGIN_NAME')
        p=catalog.parent/n;need(p.is_file() and not p.is_symlink() and re.fullmatch(r'[a-f0-9]{64}',pin),'LOCAL_ORIGIN_PIN')
        buf=p.read_bytes();need(H(buf)==pin,'LOCAL_ORIGIN_SHA');return p,buf
    bases=[];evidence=[];added=set()
    for row in cat['entries']:
        need(row['origin'] in ('full','delta','adoption') and row['source_archive_sha256']==row['sha256'],'LOCAL_ORIGIN_PROVENANCE')
        p,buf=item(row);identity,baseline_kind=read_local_origin(p,buf,row,registry)
        need(row['identity']==identity and identity['version']!=proof['version'],'LOCAL_ORIGIN_IDENTITY')
        pins=[];pair=None;artifact_ref=None;registered_lineage=False
        evidence_mode=row.get('evidence_mode','bridge-origin-v1')
        capability_scope='SYNTHETIC_NO_NATIVE_CLAIM' if synthetic else None
        if synthetic:
            need(not row.get('evidence'),'SYNTHETIC_ORIGIN_MUST_NOT_CLAIM_NATIVE')
        else:
            from db_gate import checked_entries
            ev=row['evidence']
            need(re.fullmatch(r'[1-9][0-9]{0,18}',str(ev.get('run_id',''))) and re.fullmatch(r'[1-9][0-9]{0,18}',str(ev.get('artifact_id',''))),'LOCAL_ORIGIN_EVIDENCE_PRODUCER_REQUIRED')
            _,raw=item(ev);members=checked_entries(raw,'local-origin-evidence')
            need({'matrix-receipt.json','maintenance-source-receipt.json'}<=set(members),'LOCAL_ORIGIN_SAME_ARTIFACT_RECEIPTS_REQUIRED')
            br=json.loads(members['matrix-receipt.json']);pr=json.loads(members['maintenance-source-receipt.json'])
            artifact_ref=dict(run_id=str(ev['run_id']),artifact_id=str(ev['artifact_id']),sha256=ev['sha256'],
                matrix_receipt_sha256=H(members['matrix-receipt.json']),
                maintenance_receipt_sha256=H(members['maintenance-source-receipt.json']),
                evidence_mode=evidence_mode)
            need(pr.get('fixed_pair_input_verified') is True and pr.get('published_exe_binary_tested') is True
                 and pr.get('exact_source_bytes') is True and pr.get('distribution_authorized') is False
                 and re.fullmatch(r'\d+\.\d+\.\d+',pr.get('maintenance_version',''))
                 and all(re.fullmatch(r'[a-f0-9]{64}',pr.get(k,'')) for k in ('fixed_engine_sha256','fixed_supervisor_sha256')),
                 'LOCAL_MAINTENANCE_PAIR_EVIDENCE_MISMATCH')
            ver=tuple(map(int,pr['maintenance_version'].split('.')))
            need(all(ver>=tuple(map(int,v.split('.'))) for v in req.values()),'LOCAL_PAIR_BELOW_MINIMUM')
            pair={k:pr[k] for k in ('maintenance_version','fixed_engine_sha256','fixed_supervisor_sha256')}
            pins=[artifact_ref['matrix_receipt_sha256'],artifact_ref['maintenance_receipt_sha256']]
            if evidence_mode=='bridge-origin-v1':
                need(br.get('status')=='PASS' and br.get('origin_tree_sha256')==identity['managed_tree_sha256']
                     and br.get('fault')=='none' and br.get('phase')=='COMMITTED' and br.get('disposable_only') is True
                     and br.get('independent_restore') is True and br.get('account_rows_unchanged') is True
                     and br.get('restored_account_rows_unchanged') is True and br.get('distribution_authorized') is False,
                     'LOCAL_ORIGIN_BRIDGE_EVIDENCE_MISMATCH')
                capability_scope='PINNED_NORMAL_BRIDGE_ORIGIN_ONLY'
                # The frozen HB/GF retirement is authorized only with evidence of
                # the already accepted exact 0.3.29 pair containing that resource.
                # A different pair requires its own lineage-capability evidence.
                registered_lineage=(
                    pr.get('maintenance_version')=='0.3.29'
                    and pr.get('source_ref')=='d4bf92845de03dbf781510deb34d313fe7b09724'
                    and pr.get('overlay_ref')=='896c322666c1313b9bc0a2f1a4745166c16aacfc'
                    and pair['fixed_engine_sha256']=='2ca47985c0f493299cea68bad89b2b4e5ba8bd30f31d0ca1b926145baa8bd660'
                    and pair['fixed_supervisor_sha256']=='5d19ef53ff8d75cb1af66f75b496ba40dd83dadcd59871b5e95da9eff6281bad'
                    and all(tuple(map(int,v.split('.'))) >= (0,3,29) for v in req.values()))
            elif evidence_mode=='previous-owner-installable-target-v1':
                required={'origin-release-set.json','owner-delivery-receipt.json','panel-canary-receipt.json',
                    'activation-core-receipt.json','activation-full-receipt.json','clone-migration-receipt.json',
                    'quarantine-admission-receipt.json','native-matrix-pin.json'}
                need(required<=set(members),'LOCAL_PREVIOUS_TARGET_EVIDENCE_INCOMPLETE')
                release=json.loads(members['origin-release-set.json'])
                owner=json.loads(members['owner-delivery-receipt.json'])
                panel=json.loads(members['panel-canary-receipt.json'])
                core=json.loads(members['activation-core-receipt.json'])
                activation=json.loads(members['activation-full-receipt.json'])
                clone=json.loads(members['clone-migration-receipt.json'])
                quarantine=json.loads(members['quarantine-admission-receipt.json'])
                native_pin=json.loads(members['native-matrix-pin.json'])
                owner_sha=row.get('owner_package_sha256')
                need(isinstance(owner_sha,str) and re.fullmatch(r'[a-f0-9]{64}',owner_sha)
                     and owner.get('format')=='sokna-local-owner-controlled-update-v1'
                     and owner.get('status')=='PASS_OWNER_CONTROLLED_LOCAL_UPDATE'
                     and owner.get('package_sha256')==owner_sha
                     and owner.get('native_acceptance')=='PASS'
                     and owner.get('owner_installable') is True
                     and owner.get('distribution_authorized') is True
                     and owner.get('production_authorized') is False
                     and owner.get('cafe_production_approved') is False
                     and owner.get('production_deployment_authorized') is False
                     and owner.get('live_cafe_installation') is False
                     and owner.get('field_install_verified') is False
                     and owner.get('native_run_id')==int(ev['run_id'])
                     and owner.get('panel_canary_receipt_sha256')==H(members['panel-canary-receipt.json'])
                     and owner.get('activation_full_receipt_sha256')==H(members['activation-full-receipt.json'])
                     and owner.get('clone_migration_receipt_sha256')==H(members['clone-migration-receipt.json'])
                     and owner.get('target_version')==identity['version']
                     and owner.get('web_sha256')==row['sha256'],
                     'LOCAL_PREVIOUS_OWNER_DELIVERY_RECEIPT_INVALID')
                need(release.get('format')=='sokna-maintenance-release-set-v2.1'
                     and str(release.get('schema_version'))=='2.1'
                     and release.get('release_type')=='local_only'
                     and release.get('status')=='CONTROLLED_LOCAL_OWNER_INSTALLABLE_FIELD_ACCEPTANCE_PENDING'
                     and release.get('for_install') is True and release.get('production_pass') is True
                     and release.get('signature') is None
                     and release.get('targets',{}).get('local')==identity
                     and release.get('artifacts',{}).get('local-web',{}).get('sha256')==row['sha256']
                     and release.get('qa_notes',{}).get('owner_installable') is True
                     and release.get('qa_notes',{}).get('operator_install_allowed') is True
                     and release.get('qa_notes',{}).get('distribution_authorized') is True
                     and release.get('qa_notes',{}).get('live_cafe_installation') is False
                     and release.get('qa_notes',{}).get('production_authorized') is False
                     and release.get('qa_notes',{}).get('production_deployment_authorized') is False
                     and release.get('qa_notes',{}).get('cafe_production_approved') is False
                     and release.get('qa_notes',{}).get('field_install_verified') is False,
                     'LOCAL_PREVIOUS_OWNER_RELEASE_SET_INVALID')
                qa_sha=owner.get('qa_candidate_sha256')
                need(isinstance(qa_sha,str) and re.fullmatch(r'[a-f0-9]{64}',qa_sha)
                     and panel.get('status')=='PASS'
                     and panel.get('candidate_sha256')==owner_sha
                     and panel.get('qa_candidate_sha256')==qa_sha
                     and panel.get('web_sha256')==row['sha256']
                     and panel.get('baseline_migrations')==clone.get('before')
                     and panel.get('target_migrations')==clone.get('after')
                     and panel.get('actual_panel_activation_tested') is True
                     and panel.get('target_web_cutover_tested') is True
                     and panel.get('http_health_readback_tested') is True
                     and panel.get('database_forward_migration_tested') is True
                     and panel.get('idempotent_replay_tested') is True
                     and panel.get('distribution_authorized') is False
                     and panel.get('live_cafe_installation') is False,
                     'LOCAL_PREVIOUS_TARGET_PANEL_CANARY_INVALID')
                code_only_no_db_mutation = (
                    clone.get('before') == clone.get('after')
                    and clone.get('applied') == []
                    and clone.get('active_database_mutated') is False
                    and clone.get('reapply_noop') is True
                )
                need(core.get('status')=='PASS' and core.get('candidate_sha256')==owner_sha
                     and core.get('activation_performed') is True
                     and (core.get('database_mutation_performed') is True
                          or (core.get('database_mutation_performed') is False and code_only_no_db_mutation))
                     and core.get('idempotent_replay') is True
                     and core.get('distribution_authorized') is False
                     and core.get('live_cafe_installation') is False,
                     'LOCAL_PREVIOUS_TARGET_ACTIVATION_CORE_INVALID')
                op=activation.get('operation',{})
                need(op.get('state')=='committed'
                     and op.get('operation_type')=='update.local-code-only-activate'
                     and op.get('result_code')=='CODE_ONLY_INSTALLED_READBACK_VERIFIED'
                     and op.get('operation_id')==core.get('operation_id')
                     and op.get('package_ref')==core.get('stage_id')
                     and op.get('activation_performed') is True
                     and (op.get('database_mutation_performed') is True
                          or (op.get('database_mutation_performed') is False and code_only_no_db_mutation))
                     and activation.get('reconciled') is True,
                     'LOCAL_PREVIOUS_TARGET_ACTIVATION_READBACK_INVALID')
                old_migrations,_=local_ledger(readzip(buf))
                need(clone.get('status')=='PASS' and clone.get('package_sha256')==qa_sha
                     and isinstance(clone.get('before'),int) and isinstance(clone.get('after'),int)
                     and clone.get('after')==len(old_migrations)
                     and clone.get('before')<=clone.get('after')
                     and len(clone.get('applied',[]))==clone.get('after')-clone.get('before')
                     and clone.get('reapply_noop') is True
                     and clone.get('active_database_mutated') is False
                     and clone.get('activation_tested') is False
                     and clone.get('distribution_authorized') is False,
                     'LOCAL_PREVIOUS_TARGET_CLONE_MIGRATION_INVALID')
                need(quarantine.get('status')=='PASS' and quarantine.get('package_sha256')==qa_sha
                     and quarantine.get('stage_rejected') is True
                     and quarantine.get('stage_or_sequence_created') is False
                     and quarantine.get('actual_panel_activation_tested') is False
                     and quarantine.get('distribution_authorized') is False,
                     'LOCAL_PREVIOUS_TARGET_QUARANTINE_RECEIPT_INVALID')
                need(native_pin.get('status')=='PASS'
                     and native_pin.get('candidate_sha256')==qa_sha
                     and native_pin.get('matrix_expected_sha256')==qa_sha
                     and native_pin.get('matrix_target_bound_to_current_qa') is True
                     and native_pin.get('matrix_pack_variable_bound_to_target') is True,
                     'LOCAL_PREVIOUS_TARGET_NATIVE_PIN_INVALID')
                need(br.get('status')=='PASS' and br.get('target_tree_sha256')==identity['managed_tree_sha256']
                     and br.get('candidate_sha256')==qa_sha
                     and br.get('migrations')==clone.get('after')
                     and bool(br.get('phase'))
                     and br.get('actual_panel_activation_tested') is True
                     and br.get('independent_restore') is True
                     and br.get('account_rows_unchanged') is True
                     and br.get('restored_account_rows_unchanged') is True
                     and br.get('financial_rows_unchanged') is True
                     and br.get('media_witness_unchanged') is True
                     and br.get('normal_print_queue_unchanged') is True
                     and br.get('customer_balance_preserved') is True
                     and br.get('operator_upload_stage_tested') is True
                     and br.get('stage_did_not_mutate_active_web') is True
                     and br.get('target_web_cutover_tested') is True
                     and br.get('http_health_readback_tested') is True
                     and br.get('database_forward_migration_tested') is True
                     and br.get('idempotent_replay_tested') is True
                     and br.get('disposable_only') is True
                     and br.get('distribution_authorized') is False,
                     'LOCAL_PREVIOUS_TARGET_MATRIX_RECEIPT_INVALID')
                capability_scope='PREVIOUS_OWNER_INSTALLABLE_TARGET_NATIVE_ACCEPTANCE'
                artifact_ref.update(owner_package_sha256=owner_sha,owner_qa_candidate_sha256=qa_sha)
                pins.extend([H(members[n]) for n in sorted(required)])
            else:
                need(False,'LOCAL_ORIGIN_EVIDENCE_MODE_UNSUPPORTED')
        db=analyze(source,'local',proof['checkpoint'],register,p,baseline_kind,row['sha256'],
                   registered_local_lineage=registered_lineage)
        need(db['static']=='PASS','LOCAL_ORIGIN_SQL_LINEAGE_FAILED:'+','.join(db['errors']))
        bases.append({'local':identity})
        evidence.append(dict(identity=identity,source_archive_sha256=row['sha256'],evidence_sha256=pins,evidence_artifact=artifact_ref,exact_pair=pair,
            capability_scope=capability_scope,
            target_fault_qualification='NOT_RUN',new_migrations=db['new_migrations'],
            frozen_historical_lineage=db.get('frozen_historical_lineage')))
        added.update(P(n).stem for n in db['new_migrations'])
    need(len({x['local']['managed_tree_sha256'] for x in bases})==len(bases),'LOCAL_ORIGIN_DUPLICATE')
    # Carry only stable contract fields; never inherit a historical target, qualification or version.
    m={k:copy.deepcopy(policy[k]) for k in ('format','schema_version','release_type','compatibility','dependency_graph','requirements','install_plan','mutation_policy','pre_update_backup_policy','recovery')}
    need(m['dependency_graph']==[] and m['mutation_policy']=={'guest':'queue','local':'drain_then_block','staff_public':'queue'},'LOCAL_MUTATION_POLICY')
    m.update(release_set_id=proof['target']['release_id'],sequence=sequence,created_at=created,expires_at=expires,
         for_install=False,production_pass=False,status='QA_ONLY_NOT_INSTALL',signature=None,
         targets={'local':proof['target']},supported_baselines=bases,artifacts={'local-web':dict(path='artifacts/local/web.zip',sha256=H(web),size_bytes=len(web),component='local-web',kind='web-tree-zip-v1')},
         database={'local':dict(forward_boundary_phase='db_forward_boundary',rollback_after_boundary='forbidden',migration_dag=sorted(added)),
                   'public':dict(forward_boundary_phase='db_forward_boundary',rollback_after_boundary='forbidden',migration_dag=[])},
         qualification={k:False for k in ('business_backup_consistency_real_mariadb','canary','real_mariadb','real_windows','recovery_console_web_down','real_public_host','clean_machine_remote_restore','remote_vault_real_host')},
         qa_notes=dict(scope='QA_ONLY_NOT_INSTALL',operator_install_allowed=False,cafe_production_approved=False,field_install_verified=False,
                       current_web_sha256=H(web),source_sha256=proof['source_sha256'],maintenance_contract_sha256=policy_sha,
                       installation='NOT INSTALL',qualification_scope='Exact target Windows/panel/fault acceptance NOT RUN'))
    m['qualification'].update(failure_matrix_cases_required=q['failure_matrix_cases_required'],failure_matrix_id=q['failure_matrix_id'])
    update=zipbytes({'release-set.json':J(m),'artifacts/local/web.zip':web})
    name='LOCAL-'+short_version_code(proof['version']).upper()+'-UPDATE-QA-NOT-INSTALL.zip'
    with tempfile.TemporaryDirectory() as td:
        p=P(td)/name;p.write_bytes(update);q=audit(p,expected_kind='local-update',expected_sha=H(update),registry=registry,baseline_catalog=catalog)
        need(q['static']=='PASS' and q['release_authorized'] is False and readzip(update)['artifacts/local/web.zip']==web,'LOCAL_UPDATE_AUDIT_FAILED:'+','.join(q['errors']))
    result=dict(proof,status='REGISTERED_SOURCE_LOCAL_UPDATE_QA_ONLY',update_file=name,update_sha256=H(update),
        origin_catalog_sha256=catalog_sha,maintenance_contract_sha256=policy_sha,origins=evidence,requirements=req,
        previous_package_inputs=[r['source_archive_sha256'] for r in evidence],exact_maintenance_pair_qualification='NOT_RUN',
        native_acceptance='NOT_RUN',operator_authorized=False,production_authorized=False,capability_evidence_independently_authenticated=False)
    return name,update,result


def check_clean_component_minimums(versions, minimum_versions):
    for name, minimum in (minimum_versions or {}).items():
        current = versions.get(name, '')
        need(re.fullmatch(r'\d+\.\d+\.\d+', current) and re.fullmatch(r'\d+\.\d+\.\d+', minimum)
             and tuple(map(int,current.split('.'))) >= tuple(map(int,minimum.split('.'))),
             'CLEAN_COMPONENT_BELOW_REQUIRED_VERSION:'+name)


def compose_clean(web,proof,inventory,inventory_sha,out,minimum_versions=None):
    """Reuse the existing split Clean delivery inventory, not any old Web ZIP.
    Copy only original independent component files; no binary build or execution.
    """
    import shutil
    d=pinned_json(inventory,inventory_sha)
    synthetic=proof['checkpoint']=='SYNTHETIC_QA_ONLY_NO_REAL_SOURCE'
    need(d['format']=='sokna-clean-delivery-inventory-v1' and d['component_rebuild'] is False
         and d['operator_authorized'] is False and d['production_approved'] is False
         and d.get('synthetic_only',False) is synthetic,'CLEAN_COMPONENT_INVENTORY_SCOPE')
    def filehash(p):
        h=hashlib.sha256()
        with p.open('rb') as f:
            for buf in iter(lambda:f.read(1024*1024),b''):h.update(buf)
        return h.hexdigest()
    files={}
    for row in d['components']:
        rel=row['path'];parts=P(rel).parts
        need(re.fullmatch(r'[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)+',rel) and '..' not in parts
             and parts[0] in ('01-Prerequisites','03-Windows-Services','Evidence') and rel not in files,'CLEAN_COMPONENT_PATH')
        p=inventory.parent/rel
        need(p.is_file() and not p.is_symlink() and p.resolve().is_relative_to(inventory.parent.resolve())
             and filehash(p)==row['sha256'] and p.stat().st_size==row['size'],'CLEAN_COMPONENT_SHA_MISMATCH')
        files[rel]=p
    def doc(n):
        return json.loads(files[n].read_bytes())
    pre=doc('Evidence/prerequisites-artifact-index.json')
    lock=doc('01-Prerequisites/QA-release-lock.json')
    build=doc('Evidence/INSTALLER_BUILD.json')
    shell=doc('Evidence/payload-manifest.json')
    service=doc('Evidence/windows-services-component-manifest-v2.json')
    need(pre['format']=='sokna-prerequisites-artifact-v1' and pre['schema_version']==1
         and lock['format']=='sokna-windows-prerequisite-lock-v1' and lock['release_frozen'] is True,'CLEAN_PREREQUISITE_CONTRACT')
    need(build['format']=='sokna-windows-services-installer-v4-build' and shell['format']=='sokna-windows-services-shell-v3'
         and service['format']=='sokna-windows-component-manifest-v2'
         and build['package_version']==shell['package_version']==service['package_version'],'CLEAN_SERVICES_CONTRACT')
    pe='01-Prerequisites/'+pre['file'];se='03-Windows-Services/'+build['distributable']
    need(pe in files and se in files and filehash(files[pe])==pre['sha256']
         and filehash(files[se])==build['distributable_sha256'] and files[se].stat().st_size==build['distributable_size_bytes']
         and filehash(files['Evidence/payload-manifest.json'])==build['shell_manifest_sha256'],'CLEAN_INDEPENDENT_EXECUTABLE_IDENTITY')
    need({n for n in files if n.lower().endswith('.exe')}=={pe,se},'CLEAN_UNDECLARED_EXECUTABLE')
    required={'runtime','print-agent','maintenance','maintenance-update-engine','maintenance-recovery-console'}
    cm={x['component_id']:x for x in service['components']};sm={x['component_id']:x for x in shell['components']}
    payload={x['path']:x for x in shell['files']}
    need(set(cm)==set(sm)==required and len(cm)==len(service['components']) and len(sm)==len(shell['components']),'CLEAN_REQUIRED_COMPONENTS')
    for k in required:
        x=cm[k];y=sm[k];path=x['payload_primary']
        need(x['required'] is True and x['version']==y['version'] and path==y['primary_path']
             and payload[path]['sha256']==y['primary_sha256'] and re.fullmatch(r'[a-f0-9]{64}',y['primary_sha256']),'CLEAN_COMPONENT_VERSION_OR_SHA')
    for x in cm.values():
        for dep in x.get('dependencies',[]):
            need(cm[dep['component_id']]['version']==dep['version'],'CLEAN_COMPONENT_DEPENDENCY')
    if not synthetic:
        identity=doc('Evidence/prerequisites-stable-identity-receipt.json')
        need(identity['status']=='PASS_IDENTITY_ONLY' and identity['version']==pre['version']
             and identity['stable_exe_sha256']==pre['sha256'] and identity['dependency_lock_sha256']==filehash(files['01-Prerequisites/QA-release-lock.json']),
             'CLEAN_PREREQUISITE_IDENTITY_RECEIPT')
        for p in (files[pe],files[se]):
            with p.open('rb') as q:need(q.read(2)==b'MZ','CLEAN_EXECUTABLE_FORMAT')
    check_clean_component_minimums({'prerequisites':pre['version'], 'windows-services':build['package_version'],
        **{k:v['version'] for k,v in cm.items()}},minimum_versions)
    need(H(web)==proof['web_sha256'],'CLEAN_COMPOSITION_WEB_SHA')
    out.mkdir(exist_ok=False)
    for rel,p in files.items():
        dest=out/rel;dest.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(p,dest)
        need(filehash(dest)==filehash(p),'CLEAN_COMPONENT_COPY_DRIFT')
    w='02-Web/'+proof['web_file'];(out/'02-Web').mkdir();(out/w).write_bytes(web)
    result=dict(format='sokna-clean-delivery-inventory-v1',scope='SYNTHETIC_COMPOSITION_ONLY' if synthetic else 'REGISTERED_SOURCE_EXACT_COMPOSITION_QA_NOT_OPERATIONAL',
        component_rebuild=False,package_acceptance='NOT_RUN',operator_authorized=False,production_approved=False,
        synthetic_only=synthetic,web_sha256=proof['web_sha256'],component_input_inventory_sha256=inventory_sha,
        prerequisite_version=pre['version'],windows_services_version=build['package_version'],
        exact_component_identities={k:{'version':v['version'],'sha256':v['primary_sha256']} for k,v in sorted(sm.items())},
        vendor_dependencies=lock['artifacts'],components=d['components']+[dict(path=w,sha256=H(web),size=len(web))])
    (out/'DELIVERY-MANIFEST.json').write_bytes(J(result))
    return H(J(result))

def registered_main(argv,update=False):
    import sys
    p=argparse.ArgumentParser(description='Existing Local Web/Release Set QA from registered source; NOT INSTALL')
    for n in ('source','out','identity-contract'):p.add_argument('--'+n,type=P,required=True)
    for n in ('checkpoint','version','identity-contract-sha256'):p.add_argument('--'+n,required=True)
    root=P(__file__).resolve().parents[2]
    p.add_argument('--active',type=P,default=root/'active-source.json')
    p.add_argument('--register',type=P,default=root/'source-register.json')
    p.add_argument('--version-registry',type=P,default=root/'version-registry.json')
    p.add_argument('--shared-manifest',type=P);p.add_argument('--shared-manifest-sha256')
    if not update:
        p.add_argument('--component-inventory',type=P);p.add_argument('--component-inventory-sha256');p.add_argument('--composition-out',type=P)
    if update:
        for n in ('origin-catalog','maintenance-contract'):p.add_argument('--'+n,type=P,required=True)
        for n in ('origin-catalog-sha256','maintenance-contract-sha256','created-at','expires-at'):p.add_argument('--'+n,required=True)
        p.add_argument('--sequence',type=int,required=True)
    a=p.parse_args(argv)
    f,web,proof=registered_web(a.source,a.checkpoint,a.version,a.active,a.register,a.version_registry,a.identity_contract,a.identity_contract_sha256,a.shared_manifest,a.shared_manifest_sha256)
    if update:
        name,raw,proof=local_update_from_web(f,web,proof,a.source,a.register,a.version_registry,a.origin_catalog,a.origin_catalog_sha256,a.maintenance_contract,a.maintenance_contract_sha256,a.sequence,a.created_at,a.expires_at)
    else:
        name,raw=proof['web_file'],web
        pins=(a.component_inventory,a.component_inventory_sha256,a.composition_out)
        need(all(pins) or not any(pins),'CLEAN_COMPONENT_INPUTS_REQUIRED_TOGETHER')
        if all(pins):
            proof['composition_manifest_sha256']=compose_clean(web,proof,*pins)
            proof['composition_native_acceptance']='NOT_RUN'
    a.out.mkdir(exist_ok=False);(a.out/name).write_bytes(raw);(a.out/'factory-build-receipt.json').write_bytes(J(proof));print(json.dumps(proof,indent=2))

if __name__=='__main__':
    import sys
    if sys.argv[1:2] in (['--clean-from-source'],['--update-from-source']):
        registered_main(sys.argv[2:],update=sys.argv[1]=='--update-from-source');sys.exit(0)
    p=argparse.ArgumentParser();
    for k in ('parent','local','public','local-pins','public-pins','preview','out'):p.add_argument('--'+k,type=P,required=True)
    build(p.parse_args())
