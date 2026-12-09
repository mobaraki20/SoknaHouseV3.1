#!/usr/bin/env python3
"""Private QA source pair. Reuse existing R3 packaging conventions, no installation."""
import argparse,hashlib,io,json,pathlib,zipfile
P=pathlib.Path
H=lambda b:hashlib.sha256(b).hexdigest()
J=lambda d:(json.dumps(d,ensure_ascii=False,sort_keys=True,separators=(',',':'))+'\n').encode()
TREE=lambda d:H(''.join(n+'\0'+H(b)+'\n' for n,b in sorted(d.items())).encode())
CANON=lambda d,ex:H(''.join(n+'\0'+str(len(b))+'\0'+H(b)+'\n' for n,b in sorted(d.items()) if n not in ex).encode())
POLICY='sokna-public-runtime-excluded-v1'
VERSION='3.0.0-g3.6-workspace.35jv-cumulative-qa-20261204'
PINS='d42161d0e2267c95680720e94aa5d0bfc349d000ab479b1668fcef254b81cc98'
PRE='b6be37e7adcd917da65e51fea6a13a5cd872733fcddd8df32fc59f7f310431a6'
BRIDGE='686a12b5ca97f0d6e6aa8de6973e3f541695b0b237efbed0216e6e8cbb4e1c5b'
SHARED='c6d694ab3510ff7a843b64471ed08698cc793116db566543dbaab298a11028ef'
LOCAL='386b5d05e94c7515e04bea47c80a65463ed475507179bbd7d3b3697367384b86'

def readzip(raw):
 with zipfile.ZipFile(io.BytesIO(raw)) as z:
  assert z.testzip() is None and len(z.namelist())==len(set(z.namelist()))
  return {n:z.read(n) for n in z.namelist() if not n.endswith('/')}
def pack(d,stamp=(2026,12,4,0,0,0)):
 b=io.BytesIO()
 with zipfile.ZipFile(b,'w') as z:
  for n,v in sorted(d.items()):
   i=zipfile.ZipInfo(n,stamp);i.create_system=3;i.external_attr=0o100644<<16;i.compress_type=zipfile.ZIP_DEFLATED;z.writestr(i,v,compresslevel=9)
 assert readzip(b.getvalue())==d
 return b.getvalue()
def excluded(n):return n.lower() in ('config.php','install.lock','php.ini','.user.ini') or n.startswith('storage/') or n in ('README.md','manifest.json') or n.startswith(('Q3_P1_','tools/'))
def stable(n):return n in ('emergency.php','resources/update-trust-v1.json') or n.startswith('src/Emergency/')
def recovery(n):return n=='recovery.php' or n.startswith('src/Recovery/')
def managed(d):return {n:b for n,b in d.items() if not excluded(n) and not stable(n)}
def rows(d):return [{'path':n,'sha256':H(b),'size':len(b)} for n,b in sorted(d.items())]
def main():
 p=argparse.ArgumentParser();p.add_argument('source',type=P);p.add_argument('pins',type=P);p.add_argument('clean_artifact',type=P);p.add_argument('bridge',type=P);p.add_argument('local_clean',type=P);p.add_argument('out',type=P);p.add_argument('--shared-manifest',action='store_true',help='Use only the exact pinned shared metadata, not Local package bytes');a=p.parse_args()
 assert H(a.pins.read_bytes())==PINS
 source={f.relative_to(a.source).as_posix():f.read_bytes() for f in a.source.rglob('*') if f.is_file()}
 assert len(source)==267 and {n:H(b) for n,b in source.items()}==json.loads(a.pins.read_bytes())['files']
 parentraw=a.clean_artifact.read_bytes();oldraw=parentraw if H(parentraw)==PRE else readzip(parentraw)['PUBLIC-35JU-PREINTEGRATION-CLEAN-QA-NOT-INSTALL.zip'];assert H(oldraw)==PRE
 old=readzip(oldraw);oldid=json.loads(old['tools/clean-install-identity-v1.json']);assert TREE(managed(old))==oldid['managed_tree_sha256']=='609fd2df3a1ba3578b5fd89a6a78c2d30a363def648980e7d5c7789272ef1f0b'
 assert set(old)-set(source)=={'tools/clean-install-identity-v1.json'}
 assert all(source[n]==b for n,b in old.items() if stable(n) or recovery(n))
 braw=a.bridge.read_bytes();assert H(braw)==BRIDGE;bridge=readzip(braw);bm=json.loads(bridge['manifest.json']);base={n[8:]:b for n,b in bridge.items() if n.startswith('payload/')}
 assert len(base)==254 and TREE(base)==bm['target_managed_tree_sha256']=='e330ad10fbcfc5642b44d12c43c6db5ec4080132ccbba854d8886020d567fadc'
 assert all(H(base[r['path']])==r['sha256'] and len(base[r['path']])==r['size'] for r in bm['files'])
 assert all(base[n]==source[n] for n in base if recovery(n))
 assert set(base)<=set(source)
 sql={n:b for n,b in source.items() if n.startswith('database/migrations/') and n.endswith('.sql')}
 assert len(sql)==13 and sql=={n:b for n,b in base.items() if n.startswith('database/migrations/') and n.endswith('.sql')}
 profile=json.loads(source['resources/public-db-backup-profile-v1.json']);assert profile['sql_sha256']=={P(n).stem:H(b) for n,b in sql.items()} and len(profile['tables'])==28
 localraw=a.local_clean.read_bytes()
 if a.shared_manifest:shared=localraw
 else:
  assert H(localraw)==LOCAL;shared=readzip(localraw)['resources/SHARED_STAFF_UI_MANIFEST.json']
 assert H(shared)==SHARED
 d=source.copy();rid='sokna-qa-only-'+VERSION;d['VERSION.txt']=(VERSION+'\n').encode();d['resources/SHARED_STAFF_UI_MANIFEST.json']=shared
 o=json.loads(d['src/Update/emergency-owner-v1.json']);o.update(release_version=VERSION,sha256=H(d['src/Update/EmergencyOwnerCandidate.php']));d['src/Update/emergency-owner-v1.json']=J(o)
 i=json.loads(d['resources/release-identity-v1.json']);v=json.loads(d['resources/build-provenance.json']);v.update(version=VERSION,release_set_id=rid,classification='QUARANTINED_EXACT_CANDIDATE',scope='Cumulative source QA only; integrated native acceptance NOT RUN',consolidated_source_sha256=PINS,operator_warning='NOT INSTALL; no field or native acceptance',production_host_install_verified=False,target_host_install_verified=False,installed_host_accepted=False,full_business_acceptance=False,public_unchanged=False);d['resources/build-provenance.json']=J(v)
 ex=set(i['source']['digest_excludes']);m=managed(d);i.update(version=VERSION,release_set_id=rid);i['baseline']['source_versions']=[bm['version']];i['source'].update(managed_file_count=len(m),canonical_file_count=len(set(m)-ex),canonical_tree_sha256=CANON(m,ex),source_ref='Exact cumulative QA source SHA256:'+PINS);i['contracts']['public_managed_tree_policy']=POLICY;d['resources/release-identity-v1.json']=J(i)
 changed={n for n in d if d[n]!=source[n]};assert changed=={'VERSION.txt','resources/SHARED_STAFF_UI_MANIFEST.json','resources/build-provenance.json','resources/release-identity-v1.json','src/Update/emergency-owner-v1.json'}
 m=managed(d);protected={n:b for n,b in d.items() if stable(n)};assert len(m)==261 and len(protected)==6 and len(d)==267;assert not any(excluded(n) for n in d)
 assert all(d[n]==source[n] for n in d if stable(n) or recovery(n) or n in sql)
 identity=dict(format='sokna-public-clean-install-identity-v1',component='public-edge',managed_tree_policy=POLICY,version=VERSION,managed_tree_sha256=TREE(m),files=rows(m),protected_files=rows(protected))
 clean=pack(d|{'tools/clean-install-identity-v1.json':J(identity)})
 manifest=dict(format='sokna-component-package-v1',schema_version=1,component='public-edge',version=VERSION,contracts=dict(local_public_contract=1,public_managed_tree_policy=POLICY),compatibility=dict(supported_baselines=[dict(version=bm['version'],managed_tree_sha256=TREE(base))]),target_managed_tree_sha256=TREE(m),files=rows(m),qualification='QA_ONLY_NOT_INSTALL')
 update=pack({'manifest.json':J(manifest),**{'payload/'+n:b for n,b in m.items()}})
 assert managed(readzip(clean))=={n[8:]:b for n,b in readzip(update).items() if n.startswith('payload/')}
 cn='PUBLIC-35JV-CLEAN-QA-NOT-INSTALL.zip';un='PUBLIC-35JV-UPDATE-QA-NOT-INSTALL.zip';a.out.mkdir(exist_ok=False);(a.out/cn).write_bytes(clean);(a.out/un).write_bytes(update)
 receipt=dict(status='QA_PAIR_SOURCE_AND_BYTE_PARITY_PASS_NOT_INSTALL',production_authorized=False,native_acceptance='NOT_RUN',factory_workflow_executed=False,source_pins_sha256=PINS,preintegration_clean_sha256=PRE,foundation_archive_sha256=BRIDGE,shared_manifest_sha256=SHARED,version=VERSION,managed_files=len(m),protected_files=len(protected),recovery_owner_paths=sorted(n for n in d if recovery(n)),migrations=len(sql),metadata_changes=sorted(changed),unchanged_source_files=len(d)-len(changed),target_tree_sha256=TREE(m),canonical_tree_sha256=i['source']['canonical_tree_sha256'],supported_baselines=manifest['compatibility']['supported_baselines'],baseline_qualification='Historical QA origin only; new target and first transition NOT RUN',exact_clean_update_managed_parity=True,packages={cn:H(clean),un:H(update)})
 (a.out/'receipt.json').write_bytes(J(receipt));print(json.dumps(receipt,indent=2))

def controlled_handoff(source_raw,clean_raw,update_raw):
 # CC52 controlled candidate metadata procedure; retain exact 35jv QA bytes.
 # No operational permission and no new baseline qualification.
 import stat
 def strict(raw):
  with zipfile.ZipFile(io.BytesIO(raw)) as z:
   assert all(n and not n.startswith('/') and '\\' not in n and '..' not in n.split('/') and not n.endswith('/') for n in z.namelist())
   assert all(not stat.S_ISLNK(i.external_attr>>16) for i in z.infolist())
  return readzip(raw)
 source_sha='61aaf66b1cdcd28ef2d336c9f9a872fac93803d02e0fe5a9ed07b97c5bfced6d'
 target_version='3.0.0-g3.6-workspace.35jw-controlled-operator-20261205'
 tier='CONTROLLED_OPERATOR_FIELD_ACCEPTANCE_PENDING'
 checkpoint='231hg-35jv-recovered-joint-qa-20261205'
 assert (H(source_raw),H(clean_raw),H(update_raw))==(source_sha,'8c924c9a05126068c695cfff9dd4ea33e999cefc998a8b263b204073f8a4b4d9','ec09f988aedf44de03b190d539e7d7322ffda7c7fbcd2c1da654f4442d5597ab')
 source=strict(source_raw);old=strict(clean_raw);u=strict(update_raw);m=json.loads(u.pop('manifest.json'));d=dict(old)
 oldid=json.loads(d.pop('tools/clean-install-identity-v1.json'))
 assert len(source)==len(d)==267 and set(source)==set(d)
 old_managed=managed(d);protected={n:b for n,b in d.items() if stable(n)}
 assert len(old_managed)==261 and len(protected)==6 and set(d)==set(old_managed)|set(protected)
 assert {n[8:]:v for n,v in u.items()}==old_managed and all(n.startswith('payload/') for n in u)
 assert m['format']=='sokna-component-package-v1' and m['component']=='public-edge' and m['qualification']=='QA_ONLY_NOT_INSTALL'
 assert m['version']==oldid['version']==d['VERSION.txt'].decode().strip()==VERSION
 assert m['target_managed_tree_sha256']==oldid['managed_tree_sha256']==TREE(old_managed)
 assert m['files']==oldid['files']==rows(old_managed) and oldid['protected_files']==rows(protected)
 assert m['compatibility']['supported_baselines']==[{'managed_tree_sha256':'e330ad10fbcfc5642b44d12c43c6db5ec4080132ccbba854d8886020d567fadc','version':'3.0.0-g3.6-workspace.35jt-ui-only-qa'}]
 meta={'VERSION.txt','src/Update/emergency-owner-v1.json','resources/release-identity-v1.json','resources/build-provenance.json'}
 assert {n for n in d if d[n]!=source[n]}==meta|{'resources/SHARED_STAFF_UI_MANIFEST.json'}
 assert H(d['resources/SHARED_STAFF_UI_MANIFEST.json'])==SHARED
 sql={n:b for n,b in d.items() if n.startswith('database/migrations/') and n.endswith('.sql')};assert len(sql)==13
 assert all(source[n]==b for n,b in sql.items())
 rid='sokna-public-35jw-controlled-operator-20261205'
 d['VERSION.txt']=(target_version+'\n').encode()
 k='src/Update/emergency-owner-v1.json';o=json.loads(d[k]);assert o['release_version']==VERSION and o['sha256']==H(d['src/Update/EmergencyOwnerCandidate.php']);o['release_version']=target_version;d[k]=J(o)
 k='resources/release-identity-v1.json';i=json.loads(d[k]);ex=set(i['source']['digest_excludes']);assert CANON(old_managed,ex)==i['source']['canonical_tree_sha256']
 i.update(version=target_version,release_set_id=rid,qualification={'tier':tier,'claim_rule':'Pending exact final QA gates and separate operator delivery approval. No installation or production authorization.'})
 i['source']['canonical_tree_sha256']=CANON(managed(d),ex);d[k]=J(i)
 k='resources/build-provenance.json';p=json.loads(d[k]);p.update(version=target_version,release_set_id=rid,classification=tier,scope='Controlled Public candidate pending exact final archive gates; update exact proven origins only, clean empty path and DB only',operator_warning='NOT INSTALL until separate final delivery approval and exact host preflight; no automatic deployment.',full_business_acceptance=False,installed_host_accepted=False,production_host_install_verified=False,target_host_install_verified=False,qualification_only=False,qa_only_schema_compatibility=False);d[k]=J(p)
 assert {n for n in d if d[n]!=old[n]}==meta
 assert all(d[n]==b for n,b in protected.items()) and all(d[n]==b for n,b in sql.items())
 target=managed(d);tree=TREE(target);assert CANON(target,ex)==i['source']['canonical_tree_sha256']
 identity=dict(oldid,version=target_version,managed_tree_sha256=tree,files=rows(target),protected_files=rows(protected))
 m.update(version=target_version,target_managed_tree_sha256=tree,files=rows(target),qualification=tier)
 m['provenance']={'build':'CC52 metadata-only controlled candidate from exact 35jv factory pair','release_qualification':tier,'qualification_qa_run':'EXACT_FINAL_DELIVERY_RECEIPT_REQUIRED','installation_authorized':False,'production_host_qualified':False,'offline_qualified':False,'host_operator_note':'NOT INSTALL; separate delivery approval, exact host preflight and independent backup required.'}
 cl=pack(d|{'tools/clean-install-identity-v1.json':J(identity)},(2026,12,5,0,0,0))
 up=pack({'manifest.json':J(m)}|{'payload/'+n:b for n,b in target.items()},(2026,12,5,0,0,0))
 assert managed(strict(cl))=={n[8:]:b for n,b in strict(up).items() if n.startswith('payload/')}
 assert H(cl)=='5ef2a8395aae5a1529008a1bfd8edb502dcc8e7b6138d794b140a83d75a5fc3b'
 assert H(up)=='6680fd854b5e2686611d5f209b03b775fa4ca1d94238ab42d8fd686fff0683c9'
 receipt={'status':'PENDING_EXACT_FINAL_GATE_NOT_INSTALL','checkpoint':checkpoint,'source_sha256':source_sha,'target':target_version,'tree':tree,'canonical':i['source']['canonical_tree_sha256'],'protected':{n:H(b) for n,b in sorted(protected.items())},'update_sha256':H(up),'clean_sha256':H(cl),'files':len(d),'migrations':len(sql),'changed_files':sorted(meta),'generated_clean_identity_sha256':H(J(identity)),'source_to_candidate_metadata':{n:H(d[n]) for n in sorted(meta|{'resources/SHARED_STAFF_UI_MANIFEST.json'})},'baselines':m['compatibility']['supported_baselines'],'scope':'CONTROLLED_CANDIDATE_PREPARATION_ONLY','delivery_authorized':False,'production_authorized':False,'field_acceptance':False,'native_exact_target':'NOT_RUN','source_approved_for_release':False}
 return cl,up,receipt



def pinned_public_origins(catalog, digest, source, checkpoint, register, registry, original, version):
 """Existing baseline catalog, with pinned original archive and route receipts.
 Prior guarded-owner evidence is origin capability evidence, not acceptance of
 a new target. Legacy origins lacking that capability must qualify separately.
 """
 import re
 from audit import audit
 from db_gate import analyze
 def need(ok,msg):
  if not ok: raise ValueError(msg)
 raw=catalog.read_bytes()
 need(re.fullmatch(r'[a-f0-9]{64}',digest or '') and H(raw)==digest,'ORIGIN_CATALOG_SHA_MISMATCH')
 cat=json.loads(raw);entries=cat['entries']
 need(isinstance(entries,list) and 0<len(entries)<=32,'ORIGIN_CATALOG_EMPTY_OR_TOO_LARGE')
 synthetic=checkpoint=='SYNTHETIC_QA_ONLY_NO_REAL_SOURCE'
 need(cat.get('production_authorized') is False and cat.get('synthetic_only') is synthetic,'ORIGIN_CATALOG_SCOPE')
 def read_pinned(row):
  name=row['file'];pin=row['sha256']
  need(isinstance(name,str) and re.fullmatch(r'[A-Za-z0-9_.-]{1,200}',name) and name not in ('.','..'),'ORIGIN_FILE_NAME')
  p=catalog.parent/name
  need(p.is_file() and not p.is_symlink() and re.fullmatch(r'[a-f0-9]{64}',pin or ''),'ORIGIN_FILE_PIN')
  buf=p.read_bytes();need(H(buf)==pin,'ORIGIN_FILE_SHA_MISMATCH')
  return p,buf
 result=[]
 for row in entries:
  need(row.get('origin') in ('full','delta','adoption'),'ORIGIN_LINEAGE_REQUIRED')
  need(row['source_archive_sha256']==row['sha256'],'ORIGIN_ARCHIVE_PIN_MISMATCH')
  p,buf=read_pinned(row)
  checked=audit(p,expected_kind='public-clean',expected_sha=row['sha256'],registry=registry)
  need(checked['static']=='PASS' and checked['release_authorized'] is False,'ORIGIN_CLEAN_AUDIT_FAILED')
  old=readzip(buf);identity=json.loads(old['tools/clean-install-identity-v1.json'])
  actual={'version':checked['version'],'managed_tree_sha256':TREE(managed(old))}
  need(actual==row['identity'] and actual['version']!=version and identity['managed_tree_sha256']==actual['managed_tree_sha256'],'ORIGIN_IDENTITY_MISMATCH')
  need({n:v for n,v in original.items() if stable(n)}=={n:v for n,v in old.items() if stable(n)},'ORIGIN_PROTECTED_FILE_DRIFT')
  need({n:v for n,v in original.items() if recovery(n)}=={n:v for n,v in old.items() if recovery(n)},'ORIGIN_RECOVERY_FILE_DRIFT')
  db=analyze(source,'public',checkpoint,register,p,'source',row['sha256'])
  need(db['static']=='PASS','ORIGIN_SQL_LINEAGE_FAILED:'+','.join(db['errors']))
  ev=row.get('evidence',[]);pins=[];routes=set();witness=set();evidence_refs=[]
  if synthetic:
   need(not ev,'SYNTHETIC_ORIGIN_MUST_NOT_CLAIM_NATIVE_EVIDENCE')
  else:
   need(isinstance(ev,list) and len(ev)==2,'ORIGIN_TWO_ROUTE_EVIDENCE_REQUIRED')
   for e in ev:
    from db_gate import checked_entries
    need(re.fullmatch(r'[1-9][0-9]{0,18}',str(e.get('run_id',''))) and re.fullmatch(r'[1-9][0-9]{0,18}',str(e.get('artifact_id',''))),'ORIGIN_EVIDENCE_PRODUCER_REQUIRED')
    _,artifact_raw=read_pinned(e);members=checked_entries(artifact_raw,'public-origin-evidence')
    need(set(members)=={'transition-receipt.json'},'ORIGIN_EVIDENCE_ARCHIVE_LAYOUT')
    proof=json.loads(members['transition-receipt.json'])
    evidence_refs.append(dict(run_id=str(e['run_id']),artifact_id=str(e['artifact_id']),sha256=e['sha256'],receipt_sha256=H(members['transition-receipt.json'])))
    need(proof.get('scope')=='GUARDED_CURRENT_OWNER_FIXTURE_ONLY'
         and proof.get('native_acceptance')=='PASS_EXACT_GUARDED_ORIGIN_FIXTURE_ONLY'
         and proof.get('origin')==actual and proof.get('origin_zip_sha256')==row['sha256']
         and proof.get('production_authorized') is False and proof.get('automatic_guarded_owner_backup_restore') is True
         and proof.get('guarded_origin_backup_required') is True and proof.get('business_tables_preserved') is True
         and proof.get('exact_update_committed') is True and proof.get('restart_before_commit') is True
         and proof.get('route') in ('routine','emergency') and proof['route'] not in routes
         and re.fullmatch(r'[a-f0-9]{64}',proof.get('target_sha256',''))
         and re.fullmatch(r'[a-f0-9]{64}',proof.get('backup_sha256','')),'ORIGIN_CAPABILITY_EVIDENCE_MISMATCH')
    routes.add(proof['route']);witness.add(proof['target_sha256']);pins.append(e['sha256'])
   need(routes=={'routine','emergency'} and len(witness)==1,'ORIGIN_TWO_ROUTE_SAME_BYTES_REQUIRED')
  result.append({'identity':actual,'origin':row['origin'],'source_archive_sha256':row['sha256'],
       'capability_evidence_sha256':pins,'capability_evidence_artifacts':evidence_refs,'capability_evidence_scope':'SYNTHETIC_NO_NATIVE_CLAIM' if synthetic else 'PINNED_PRIOR_GUARDED_ORIGIN_ONLY',
       'baseline_migration_count':db['baseline_migration_count'],'new_migrations':db['new_migrations'],
       'target_transition_qualification':'NOT_RUN'})
 need(len({(r['identity']['version'],r['identity']['managed_tree_sha256']) for r in result})==len(result),'DUPLICATE_ORIGIN_IDENTITY')
 return result

def clean_from_source(source, checkpoint, version, out, active, register, registry, shared=None, shared_sha=None, origin_catalog=None, origin_catalog_sha=None):
 """Current, registered-source Public Clean QA. No historical package input.
 Source/metadata pins are external; the output is always a new QA candidate,
 never a source approval, installed origin qualification or delivery receipt.
 """
 import re,sys,tempfile
 sys.path.insert(0,str(P(__file__).resolve().parents[2]))
 from intake import inspect_active
 from audit import audit,short_version_code,public_runtime_policy_required
 def need(ok,message):
  if not ok: raise ValueError(message)
 need(isinstance(checkpoint,str) and bool(checkpoint),'EXPLICIT_CHECKPOINT_REQUIRED')
 need(re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9._-]{3,119}',version) is not None
      and short_version_code(version).startswith('35') and public_runtime_policy_required(version)
      and re.search(r'(?:^|-)qa(?:-|$)',version,re.I) is not None,'NEW_PUBLIC_QA_VERSION_REQUIRED')
 need((shared is None)==(shared_sha is None),'SHARED_MANIFEST_PIN_REQUIRED')
 need((origin_catalog is None)==(origin_catalog_sha is None),'ORIGIN_CATALOG_PIN_REQUIRED')
 update=origin_catalog is not None
 kind='public-update' if update else 'public-clean'
 report=inspect_active(source,'public',kind,active,register,registry,version,checkpoint)
 need(report['source_status']=='PASS' and report['database_status']=='PASS'
      and report['source_verified'] is True and report['production_authorized'] is False,
      'SOURCE_INTAKE_FAILED:'+','.join(report['errors']))
 need(set(report['source_release_blockers'])<= {'PUBLIC_RELEASE_OWNER_VERSION_STAMP_REQUIRED'},
      'SOURCE_RELEASE_BLOCKER')
 raw=source.read_bytes();need(H(raw)==report['source_sha256'],'SOURCE_CHANGED_AFTER_INTAKE')
 original=readzip(raw)
 origins=pinned_public_origins(origin_catalog,origin_catalog_sha,source,checkpoint,register,registry,original,version) if update else []
 need(not any(excluded(n) for n in original),'SOURCE_CONTAINS_EXCLUDED_STATE_OR_NONPRODUCT_FILES')
 meta='resources/SHARED_STAFF_UI_MANIFEST.json'
 owner='src/Update/emergency-owner-v1.json'
 code='src/Update/EmergencyOwnerCandidate.php'
 ident='resources/release-identity-v1.json'
 provenance='resources/build-provenance.json'
 need({meta,owner,code,ident,provenance,'VERSION.txt','resources/public-db-backup-profile-v1.json'}<=set(original),'SOURCE_RELEASE_METADATA_MISSING')
 sm=shared.read_bytes() if shared is not None else original[meta]
 if shared is not None:
  need(re.fullmatch(r'[0-9a-f]{64}',shared_sha) is not None and H(sm)==shared_sha,'SHARED_MANIFEST_SHA_MISMATCH')
 ledger=json.loads(sm)
 need(ledger['schema']==2 and ledger['contract']=='shared-staff-ui-v2'
      and ledger['artifact_sha256_algorithm']=='shared-local-path-sha256-ledger-v2','SHARED_MANIFEST_FORMAT')
 need(ledger['runtime_dependency_on_local_assets'] is False,'SHARED_RUNTIME_DEPENDENCY')
 common=ledger['files'];exceptions=ledger['host_exceptions']
 need(isinstance(common,list) and bool(common) and isinstance(exceptions,list),'SHARED_MANIFEST_ROWS')
 allrows=common+exceptions
 need(len({r['public_path'] for r in allrows})==len(allrows) and len({r['local_path'] for r in allrows})==len(allrows),'SHARED_MANIFEST_DUPLICATE')
 for r in common:
  need(r['public_path'] in original and H(original[r['public_path']])==r['sha256']
       and len(original[r['public_path']])==r['size'],'SHARED_PUBLIC_FILE_DRIFT')
 for r in exceptions:
  need(r['public_path'] in original and H(original[r['public_path']])==r['public_sha256']
       and len(original[r['public_path']])==r['public_size_bytes'],'SHARED_PUBLIC_EXCEPTION_DRIFT')
 need(H(''.join(r['local_path']+'\0'+r['sha256']+'\n' for r in sorted(common,key=lambda x:x['local_path'])).encode())==ledger['artifact_sha256'],'SHARED_LEDGER_DRIFT')
 sql={n:b for n,b in original.items() if n.startswith('database/migrations/') and n.endswith('.sql')}
 profile=json.loads(original['resources/public-db-backup-profile-v1.json'])
 need(len(sql)==report['migration_count'] and profile['sql_sha256']=={P(n).stem:H(b) for n,b in sql.items()}
      and isinstance(profile['tables'],list) and bool(profile['tables']),'SOURCE_BACKUP_PROFILE_DRIFT')
 d=dict(original);d['VERSION.txt']=(version+'\n').encode();d[meta]=sm
 o=json.loads(d[owner]);need(o['format']=='sokna-emergency-owner-v1','OWNER_FORMAT')
 o.update(release_version=version,sha256=H(d[code]));d[owner]=J(o)
 i=json.loads(d[ident]);v=json.loads(d[provenance])
 need(i['format']=='sokna-release-component-identity-v1' and i['component']=='public-edge'
      and v['format']=='sokna-build-provenance-v1','SOURCE_IDENTITY_FORMAT')
 ex=set(i['source']['digest_excludes'])
 need(ex=={ident,provenance,'manifest.json'},'SOURCE_DIGEST_EXCLUSIONS_CHANGED')
 rid='sokna-qa-only-'+version
 i.update(version=version,release_set_id=rid,qualification={'tier':'QUARANTINED_EXACT_CANDIDATE','claim_rule':'QA only; NOT INSTALL; no native or operator acceptance'})
 # Target product bytes must be identical across Clean and Update. Exact
 # origin allowlist is in the outer Update manifest, not target metadata.
 i['baseline']={'mode':'exact_compatible_allowlist','source_versions':[]}
 i['contracts']['public_managed_tree_policy']=POLICY
 v.update(version=version,release_set_id=rid,classification='QUARANTINED_EXACT_CANDIDATE',
          consolidated_source_sha256=H(raw),scope='Registered cumulative source Public QA only',
          operator_warning='NOT INSTALL; native and operator acceptance NOT RUN',
          production_host_install_verified=False,target_host_install_verified=False,
          installed_host_accepted=False,full_business_acceptance=False,
          current_cafe_backup_restored_in_lab=False,source_regressions_host_verified=False,
          production_authorized=False,installation_authorized=False)
 d[provenance]=J(v)
 m=managed(d);i['source'].update(managed_file_count=len(m),canonical_file_count=len(set(m)-ex),
          canonical_tree_sha256=CANON(m,ex),source_ref='Registered cumulative source SHA256:'+H(raw))
 d[ident]=J(i);m=managed(d)
 protected={n:b for n,b in d.items() if stable(n)}
 need(bool(protected) and set(d)==set(m)|set(protected),'PUBLIC_OWNERSHIP_PARTITION')
 allowed={'VERSION.txt',meta,owner,ident,provenance}
 need(set(d)==set(original) and all(d[n]==original[n] for n in d if n not in allowed),'FUNCTIONAL_SOURCE_DRIFT')
 need(all(d[n]==original[n] for n in protected) and all(d[n]==b for n,b in sql.items()),'PROTECTED_OR_SQL_DRIFT')
 identity=dict(format='sokna-public-clean-install-identity-v1',component='public-edge',
      managed_tree_policy=POLICY,version=version,managed_tree_sha256=TREE(m),files=rows(m),protected_files=rows(protected))
 generated='tools/clean-install-identity-v1.json'
 if update:
  manifest=dict(format='sokna-component-package-v1',schema_version=1,component='public-edge',version=version,
      contracts=dict(local_public_contract=1,public_managed_tree_policy=POLICY),
      compatibility=dict(supported_baselines=[r['identity'] for r in origins]),target_managed_tree_sha256=TREE(m),files=rows(m),qualification='QA_ONLY_NOT_INSTALL')
  clean=pack({'manifest.json':J(manifest),**{'payload/'+n:b for n,b in m.items()}})
 else:
  clean=pack(d|{generated:J(identity)})
 name='PUBLIC-'+short_version_code(version).upper()+'-'+('UPDATE' if update else 'CLEAN')+'-QA-NOT-INSTALL.zip'
 with tempfile.TemporaryDirectory() as td:
  p=P(td)/name;p.write_bytes(clean)
  checked=audit(p,expected_kind=kind,expected_sha=H(clean),registry=registry,baseline_catalog=origin_catalog if update else None)
  need(checked['static']=='PASS' and checked['release_authorized'] is False and checked['version']==version,
       'CLEAN_STATIC_AUDIT_FAILED:'+','.join(checked['errors']))
 proof=dict(status='REGISTERED_SOURCE_UPDATE_QA_ONLY' if update else 'REGISTERED_SOURCE_CLEAN_QA_ONLY',checkpoint=checkpoint,source_sha256=H(raw),
       target=version,clean_file=name,clean_sha256=H(clean),tree=TREE(m),migrations=len(sql),
       migration_manifest_sha256=report['migration_manifest_sha256'],shared_manifest_sha256=H(sm),
       source_to_candidate_metadata={n:H(d[n]) for n in sorted({meta,ident,provenance})},
       generated_clean_identity_sha256=H(J(identity)),protected_files={n:H(b) for n,b in sorted(protected.items())},
       functional_source_drift=0,previous_package_inputs=[],update_baselines_required=False,
       native_acceptance='NOT_RUN',source_approved_for_release=False,delivery_authorized=False,production_authorized=False)
 if update:
  proof['update_file']=proof.pop('clean_file');proof['update_sha256']=proof.pop('clean_sha256')
  proof.pop('generated_clean_identity_sha256')
  proof.update(origin_catalog_sha256=origin_catalog_sha,origins=origins,update_baselines_required=True,
     previous_package_inputs=[r['source_archive_sha256'] for r in origins],same_package_for_routes=['routine','emergency'],
     target_transition_qualification='NOT_RUN',capability_evidence_independently_authenticated=False)
 out.mkdir(exist_ok=False);(out/name).write_bytes(clean);(out/'factory-build-receipt.json').write_bytes(J(proof))
 return proof

def clean_from_source_main(argv, update=False):
 import sys
 p=argparse.ArgumentParser(description='Build independent registered-source Public Clean QA; NOT INSTALL')
 p.add_argument('--source',type=P,required=True);p.add_argument('--checkpoint',required=True)
 p.add_argument('--version',required=True);p.add_argument('--out',type=P,required=True)
 root=P(__file__).resolve().parents[2]
 p.add_argument('--active',type=P,default=root/'active-source.json')
 p.add_argument('--register',type=P,default=root/'source-register.json')
 p.add_argument('--version-registry',type=P,default=root/'version-registry.json')
 p.add_argument('--shared-manifest',type=P);p.add_argument('--shared-manifest-sha256')
 if update:
  p.add_argument('--origin-catalog',type=P,required=True);p.add_argument('--origin-catalog-sha256',required=True)
 a=p.parse_args(argv)
 print(json.dumps(clean_from_source(a.source,a.checkpoint,a.version,a.out,a.active,a.register,a.version_registry,a.shared_manifest,a.shared_manifest_sha256,getattr(a,'origin_catalog',None),getattr(a,'origin_catalog_sha256',None)),indent=2))

if __name__=='__main__':
 import sys
 if sys.argv[1:2]==['--clean-from-source']:clean_from_source_main(sys.argv[2:])
 elif sys.argv[1:2]==['--update-from-source']:clean_from_source_main(sys.argv[2:],update=True)
 elif len(sys.argv)==6 and sys.argv[1]=='--controlled-handoff':
  source,clean,update,out=map(P,sys.argv[2:])
  cl,up,r=controlled_handoff(source.read_bytes(),clean.read_bytes(),update.read_bytes())
  out.mkdir(exist_ok=False)
  (out/'PUBLIC-35JW-CONTROLLED-CANDIDATE-CLEAN-NOT-INSTALL.zip').write_bytes(cl)
  (out/'PUBLIC-35JW-CONTROLLED-CANDIDATE-UPDATE-NOT-INSTALL.zip').write_bytes(up)
  (out/'factory-build-receipt.json').write_bytes(J(r))
  print(json.dumps(r,indent=2))
 else:main()
