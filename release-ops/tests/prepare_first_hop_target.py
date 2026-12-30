#!/usr/bin/env python3
"""Targeted first-hop package-admission fixtures. NOT an owner producer.

Reuse the deterministic full-snapshot manifest/tree/pack conventions from the
accepted R8 prepare.py. Never reserve a product version or emit a Clean ZIP.
"""
import argparse
import base64
import hashlib
import importlib.util
import io
import json
import pathlib
import shutil
import stat
import zipfile

P = pathlib.Path
H = lambda b: hashlib.sha256(b).hexdigest()
J = lambda x: (json.dumps(x, sort_keys=True, separators=(',', ':'), ensure_ascii=False)+'\n').encode()
V = '3.0.0-g3.6-workspace.36o-first-hop-target-qa'
ORIGIN = '3.0.0-g3.6-workspace.35jx-n06-correction-qa-20261207'
ORIGIN_SHA = '080d62d0288afa345754bd891a0f356b437bf8839bd1c1949a2b7cebc5756cae'
CANON = '020ebe96301bb7a0367f082529fcdf220fe31723c2ba0c28f44f298484faa652'
PRESERVED_RUNTIME_FILES = ('resources/H297_MENU_PRODUCT_MODEL_V2.json','resources/MAINTENANCE_V4_S7E5D1B2A_OWNER_HOOKS.json','resources/MAINTENANCE_V4_S7E5D1B_SHARED_OWNER_PROTOCOL.json')
SUFFIX = b'\n<IfModule mime_module>\n  AddHandler application/x-httpd-php .php\n</IfModule>\n'
FPM_SUFFIX = b'\n# php -- BEGIN cPanel-generated handler, do not edit\n<IfModule mime_module>\n  AddHandler application/x-httpd-ea-php83 .php .php8 .phtml\n</IfModule>\n# php -- END cPanel-generated handler, do not edit\n'

# These primitives follow the existing R8 fixture producer exactly.
def tree(d):
    return H(b''.join(n.encode()+b'\0'+H(v).encode()+b'\n' for n,v in sorted(d.items())))


def tree_from_rows(rows):
    items={}
    for e in rows:
        rel=e.get('path'); sha=e.get('sha256')
        if not isinstance(rel,str) or not rel or not isinstance(sha,str) or len(sha)!=64 or rel in items:
            raise ValueError('installed baseline inventory malformed')
        items[rel]=sha
    return H(b''.join(n.encode()+b'\0'+sha.encode()+b'\n' for n,sha in sorted(items.items())))


def load_installed_baseline(repo,baseline_dir,candidate_code):
    if baseline_dir is None: raise ValueError('field-accepted installed baseline artifact is required for a release candidate')
    baseline_dir=P(baseline_dir).resolve()
    root=repo if (repo/'release-ops/public-accepted-fixes.json').is_file() else repo.parent.parent
    accepted=json.loads((root/'release-ops/public-accepted-fixes.json').read_text(encoding='utf-8'))
    code=str(candidate_code).lower()
    accepted_qa_code='38f' if code in ('38g','38h','38i') else code
    qa_key='reviewed_staff_ui_parity' if accepted_qa_code=='38f' else 'reviewed_guest_home_parity'
    qa=accepted.get(qa_key,{}).get('candidate_qa',{})
    if str(qa.get('candidate_code','')).lower()!=accepted_qa_code:
        raise ValueError('candidate code does not match the pinned accepted-fixes record')
    spec=qa.get('installed_baseline_artifact')
    if not isinstance(spec,dict) or spec.get('field_acceptance_status')!='accepted_live_38d':
        raise ValueError('field-accepted 38D baseline provenance is missing')
    if code not in ('38e','38f','38g','38h','38i') or spec.get('version')!='3.0.0-g3.6-workspace.38d':
        raise ValueError('the pinned installed baseline is not the expected field-accepted 38D identity')
    receipt_path=baseline_dir/'factory-build-receipt.json'
    if not receipt_path.is_file(): raise ValueError('field-accepted baseline factory receipt is missing')
    receipt=json.loads(receipt_path.read_text(encoding='utf-8'))
    for key in ('package','version','source_commit','package_sha256','target_tree_sha256','origin_sha256'):
        if receipt.get(key)!=spec.get(key): raise ValueError('field-accepted baseline receipt mismatch: '+key)
    if receipt.get('production_authorized') is not False or receipt.get('installation_authorized') is not False or receipt.get('release_ready') is not False:
        raise ValueError('baseline package receipt is not a QA-only source artifact')
    package_name=receipt.get('package')
    if not isinstance(package_name,str) or not package_name or P(package_name).name!=package_name:
        raise ValueError('baseline package filename is invalid')
    package_path=baseline_dir/package_name
    package_bytes=package_path.read_bytes()
    if H(package_bytes)!=spec['package_sha256']: raise ValueError('field-accepted 38D package SHA-256 mismatch')
    with zipfile.ZipFile(io.BytesIO(package_bytes)) as z:
        if z.testzip() is not None: raise ValueError('field-accepted 38D package ZIP integrity failed')
        manifest=json.loads(z.read('manifest.json'))
        if manifest.get('version')!=spec['version'] or manifest.get('target_managed_tree_sha256')!=spec['target_tree_sha256']:
            raise ValueError('field-accepted 38D package manifest identity mismatch')
        if manifest.get('compatibility',{}).get('host_handler_policy')!='sokna-public-host-handler-v1':
            raise ValueError('field-accepted 38D package has no recognized host-handler contract')
        if tree_from_rows(manifest.get('files',[]))!=spec['target_tree_sha256']:
            raise ValueError('field-accepted 38D package inventory does not match its target tree')
        ht=z.read('payload/.htaccess')
        ht_sha=H(ht)
        if ht_sha!=spec['product_htaccess_sha256']: raise ValueError('field-accepted 38D product .htaccess hash mismatch')
        ht_entry=next((x for x in manifest.get('files',[]) if x.get('path')=='.htaccess'),None)
        if not isinstance(ht_entry,dict) or ht_entry.get('sha256')!=ht_sha or ht_entry.get('size')!=len(ht):
            raise ValueError('field-accepted 38D .htaccess inventory row mismatch')
    baseline={'version':spec['version'],'managed_tree_sha256':spec['target_tree_sha256'],'product_htaccess_base64':base64.b64encode(ht).decode('ascii')}
    provenance={k:spec[k] for k in ('run_id','artifact_name','package','version','source_commit','package_sha256','target_tree_sha256','origin_sha256','product_htaccess_sha256','field_acceptance_status','field_acceptance_checkpoint','field_acceptance_date')}
    return baseline,provenance


def load_field_accepted_38e_baseline(repo,baseline_dir):
    if baseline_dir is None: raise ValueError('field-accepted installed 38E baseline artifact is required for 38G')
    baseline_dir=P(baseline_dir).resolve()
    root=repo if (repo/'release-ops/public-accepted-fixes.json').is_file() else repo.parent.parent
    catalog_path=root/'release-ops/baselines/public-38g-baseline-origin-catalog.json'
    if not catalog_path.is_file(): raise ValueError('38G baseline-origin catalog is missing')
    catalog=json.loads(catalog_path.read_text(encoding='utf-8'))
    row=next((x for x in catalog.get('entries',[]) if x.get('identity',{}).get('public',{}).get('version')=='3.0.0-g3.6-workspace.38e'),None)
    if not isinstance(row,dict) or row.get('origin')!='delta':
        raise ValueError('exact field-accepted 38E delta origin is missing from the 38G catalog')
    identity=row.get('identity',{}).get('public',{})
    evidence=row.get('evidence',{})
    required_evidence={
        'repository':'mobaraki20/SoknaHouseV3.1',
        'run_id':52249830281,
        'artifact_id':18030838184,
        'artifact_name':'SOKNA-PUBLIC-38E-F10-CANDIDATE-EXACT-INPUT',
        'field_acceptance_status':'accepted_live_38e',
        'field_acceptance_checkpoint':'sokna-public-support-1798447600050.json',
        'field_acceptance_date':'2026-12-28',
        'live_version':'3.0.0-g3.6-workspace.38e',
        'live_managed_tree_sha256':'43f5e3964131c4308ab711dbc11f1e04e1a413ada6401ad62647be135c243298',
        'live_expected_managed_tree_sha256':'43f5e3964131c4308ab711dbc11f1e04e1a413ada6401ad62647be135c243298',
        'live_htaccess_size_bytes':2862,
        'live_htaccess_sha256':'319c995e0d1a7c5e31ef9896c77a1ffe5a3f7de311b06aba9eb9272d4c27fbb1',
        'live_handler_profile':'cpanel-ea-php82-with-description'
    }
    if any(evidence.get(k)!=v for k,v in required_evidence.items()):
        raise ValueError('38E live field-acceptance evidence does not match the pinned checkpoint')
    receipt_path=baseline_dir/'factory-build-receipt.json'
    if not receipt_path.is_file(): raise ValueError('field-accepted 38E baseline factory receipt is missing')
    receipt=json.loads(receipt_path.read_text(encoding='utf-8'))
    expected={
        'package':row.get('source_archive'),
        'version':identity.get('version'),
        'source_commit':evidence.get('source_commit'),
        'package_sha256':row.get('source_archive_sha256'),
        'target_tree_sha256':identity.get('managed_tree_sha256'),
        'origin_sha256':ORIGIN_SHA
    }
    if evidence.get('package_sha256')!=expected['package_sha256'] or evidence.get('target_tree_sha256')!=expected['target_tree_sha256']:
        raise ValueError('38E baseline catalog package/tree pins disagree')
    if evidence.get('origin_sha256')!=ORIGIN_SHA:
        raise ValueError('38E baseline origin digest does not match the exact 35JX source')
    if evidence.get('product_htaccess_sha256')!='2a283af54e39b66743d9ee00583c7eb72ff779f3f64ce3a072770c55bc58882b':
        raise ValueError('38E baseline product .htaccess pin is missing')
    for key,value in expected.items():
        if receipt.get(key)!=value: raise ValueError('field-accepted 38E baseline receipt mismatch: '+key)
    if receipt.get('production_authorized') is not False or receipt.get('installation_authorized') is not False or receipt.get('release_ready') is not False:
        raise ValueError('38E baseline source receipt is not a QA-only factory artifact')
    package_name=receipt.get('package')
    if not isinstance(package_name,str) or not package_name or P(package_name).name!=package_name:
        raise ValueError('38E baseline package filename is invalid')
    package_bytes=(baseline_dir/package_name).read_bytes()
    if H(package_bytes)!=expected['package_sha256']: raise ValueError('field-accepted 38E package SHA-256 mismatch')
    with zipfile.ZipFile(io.BytesIO(package_bytes)) as z:
        if z.testzip() is not None: raise ValueError('field-accepted 38E package ZIP integrity failed')
        manifest=json.loads(z.read('manifest.json'))
        if manifest.get('version')!=expected['version'] or manifest.get('target_managed_tree_sha256')!=expected['target_tree_sha256']:
            raise ValueError('field-accepted 38E package manifest identity mismatch')
        if manifest.get('compatibility',{}).get('host_handler_policy')!='sokna-public-host-handler-v1':
            raise ValueError('field-accepted 38E package has no recognized host-handler contract')
        if tree_from_rows(manifest.get('files',[]))!=expected['target_tree_sha256']:
            raise ValueError('field-accepted 38E package inventory does not match its target tree')
        ht=z.read('payload/.htaccess')
        ht_sha=H(ht)
        if ht_sha!=evidence.get('product_htaccess_sha256'): raise ValueError('field-accepted 38E product .htaccess hash mismatch')
        ht_entry=next((x for x in manifest.get('files',[]) if x.get('path')=='.htaccess'),None)
        if not isinstance(ht_entry,dict) or ht_entry.get('sha256')!=ht_sha or ht_entry.get('size')!=len(ht):
            raise ValueError('field-accepted 38E .htaccess inventory row mismatch')
    baseline={'version':expected['version'],'managed_tree_sha256':expected['target_tree_sha256'],'product_htaccess_base64':base64.b64encode(ht).decode('ascii')}
    provenance={
        'run_id':evidence['run_id'],'artifact_id':evidence['artifact_id'],'artifact_name':evidence['artifact_name'],
        'package':expected['package'],'version':expected['version'],'source_commit':expected['source_commit'],
        'package_sha256':expected['package_sha256'],'target_tree_sha256':expected['target_tree_sha256'],
        'origin_sha256':expected['origin_sha256'],'product_htaccess_sha256':ht_sha,
        'field_acceptance_status':evidence['field_acceptance_status'],
        'field_acceptance_checkpoint':evidence['field_acceptance_checkpoint'],
        'field_acceptance_date':evidence['field_acceptance_date'],
        'live_managed_tree_sha256':evidence['live_managed_tree_sha256'],
        'live_htaccess_sha256':evidence['live_htaccess_sha256'],
        'live_handler_profile':evidence['live_handler_profile']
    }
    return baseline,provenance

def load_field_accepted_38g_baseline(repo,baseline_dir):
    if baseline_dir is None: raise ValueError('field-accepted installed 38G baseline artifact is required for 38H')
    baseline_dir=P(baseline_dir).resolve()
    root=repo if (repo/'release-ops/public-accepted-fixes.json').is_file() else repo.parent.parent
    catalog_path=root/'release-ops/baselines/public-38h-baseline-origin-catalog.json'
    if not catalog_path.is_file(): raise ValueError('38H baseline-origin catalog is missing')
    catalog=json.loads(catalog_path.read_text(encoding='utf-8'))
    row=next((x for x in catalog.get('entries',[]) if x.get('identity',{}).get('public',{}).get('version')=='3.0.0-g3.6-workspace.38g'),None)
    if not isinstance(row,dict) or row.get('origin')!='delta':
        raise ValueError('exact field-accepted 38G delta origin is missing from the 38H catalog')
    identity=row.get('identity',{}).get('public',{})
    evidence=row.get('evidence',{})
    required_evidence={
        'repository':'mobaraki20/SoknaHouseV3.1',
        'run_id':52464752599,
        'artifact_id':18120997715,
        'artifact_name':'SOKNA-PUBLIC-38G-F10-CANDIDATE-EXACT-INPUT',
        'field_acceptance_status':'live_activation_and_inventory_verified_full_field_acceptance_pending',
        'field_acceptance_checkpoint':'sokna-public-support-1798536944945.json',
        'field_acceptance_date':'2026-12-29',
        'live_version':'3.0.0-g3.6-workspace.38g',
        'live_managed_tree_sha256':'987166462aee2a6e05092a01860be50bfea47c123c779ce0e4389f85f55588ec',
        'live_expected_managed_tree_sha256':'987166462aee2a6e05092a01860be50bfea47c123c779ce0e4389f85f55588ec',
        'live_htaccess_size_bytes':2862,
        'live_htaccess_sha256':'319c995e0d1a7c5e31ef9896c77a1ffe5a3f7de311b06aba9eb9272d4c27fbb1',
        'live_handler_profile':'cpanel-ea-php82-with-description'
    }
    if any(evidence.get(k)!=v for k,v in required_evidence.items()):
        raise ValueError('38G live field-acceptance evidence does not match the pinned checkpoint')
    receipt_path=baseline_dir/'factory-build-receipt.json'
    if not receipt_path.is_file(): raise ValueError('field-accepted 38G baseline factory receipt is missing')
    receipt=json.loads(receipt_path.read_text(encoding='utf-8'))
    expected={
        'package':row.get('source_archive'),
        'version':identity.get('version'),
        'source_commit':evidence.get('source_commit'),
        'package_sha256':row.get('source_archive_sha256'),
        'target_tree_sha256':identity.get('managed_tree_sha256'),
        'origin_sha256':ORIGIN_SHA
    }
    if evidence.get('package_sha256')!=expected['package_sha256'] or evidence.get('target_tree_sha256')!=expected['target_tree_sha256']:
        raise ValueError('38G baseline catalog package/tree pins disagree')
    if evidence.get('origin_sha256')!=ORIGIN_SHA:
        raise ValueError('38G baseline origin digest does not match the exact 35JX source')
    if evidence.get('product_htaccess_sha256')!='2a283af54e39b66743d9ee00583c7eb72ff779f3f64ce3a072770c55bc58882b':
        raise ValueError('38G baseline product .htaccess pin is missing')
    for key,value in expected.items():
        if receipt.get(key)!=value: raise ValueError('field-accepted 38G baseline receipt mismatch: '+key)
    if receipt.get('production_authorized') is not False or receipt.get('installation_authorized') is not False or receipt.get('release_ready') is not False:
        raise ValueError('38G baseline source receipt is not a QA-only factory artifact')
    package_name=receipt.get('package')
    if not isinstance(package_name,str) or not package_name or P(package_name).name!=package_name:
        raise ValueError('38G baseline package filename is invalid')
    package_bytes=(baseline_dir/package_name).read_bytes()
    if H(package_bytes)!=expected['package_sha256']: raise ValueError('field-accepted 38G package SHA-256 mismatch')
    with zipfile.ZipFile(io.BytesIO(package_bytes)) as z:
        if z.testzip() is not None: raise ValueError('field-accepted 38G package ZIP integrity failed')
        manifest=json.loads(z.read('manifest.json'))
        if manifest.get('version')!=expected['version'] or manifest.get('target_managed_tree_sha256')!=expected['target_tree_sha256']:
            raise ValueError('field-accepted 38G package manifest identity mismatch')
        if manifest.get('compatibility',{}).get('host_handler_policy')!='sokna-public-host-handler-v1':
            raise ValueError('field-accepted 38G package has no recognized host-handler contract')
        if tree_from_rows(manifest.get('files',[]))!=expected['target_tree_sha256']:
            raise ValueError('field-accepted 38G package inventory does not match its target tree')
        ht=z.read('payload/.htaccess')
        ht_sha=H(ht)
        if ht_sha!=evidence.get('product_htaccess_sha256'): raise ValueError('field-accepted 38G product .htaccess hash mismatch')
        ht_entry=next((x for x in manifest.get('files',[]) if x.get('path')=='.htaccess'),None)
        if not isinstance(ht_entry,dict) or ht_entry.get('sha256')!=ht_sha or ht_entry.get('size')!=len(ht):
            raise ValueError('field-accepted 38G .htaccess inventory row mismatch')
    baseline={'version':expected['version'],'managed_tree_sha256':expected['target_tree_sha256'],'product_htaccess_base64':base64.b64encode(ht).decode('ascii')}
    provenance={
        'run_id':evidence['run_id'],'artifact_id':evidence['artifact_id'],'artifact_name':evidence['artifact_name'],
        'package':expected['package'],'version':expected['version'],'source_commit':expected['source_commit'],
        'package_sha256':expected['package_sha256'],'target_tree_sha256':expected['target_tree_sha256'],
        'origin_sha256':expected['origin_sha256'],'product_htaccess_sha256':ht_sha,
        'field_acceptance_status':evidence['field_acceptance_status'],
        'field_acceptance_checkpoint':evidence['field_acceptance_checkpoint'],
        'field_acceptance_date':evidence['field_acceptance_date'],
        'live_managed_tree_sha256':evidence['live_managed_tree_sha256'],
        'live_htaccess_sha256':evidence['live_htaccess_sha256'],
        'live_handler_profile':evidence['live_handler_profile']
    }
    return baseline,provenance

def canon(d, ex):
    return H(b''.join(n.encode()+b'\0'+str(len(v)).encode()+b'\0'+H(v).encode()+b'\n' for n,v in sorted(d.items()) if n not in ex))


def rows(d):
    return [dict(path=n,size=len(v),sha256=H(v)) for n,v in sorted(d.items())]


def pack(p, d):
    with zipfile.ZipFile(p, 'w', compression=zipfile.ZIP_DEFLATED) as z:
        for n,b in sorted(d.items()):
            i=zipfile.ZipInfo(n,(2026,12,20,0,0,0));i.compress_type=zipfile.ZIP_DEFLATED;i.external_attr=0o100644<<16;z.writestr(i,b)
    return H(p.read_bytes())


def load_published_38h_baseline(repo, baseline_dir):
    if baseline_dir is None: raise ValueError('exact distributed 38H baseline required for 38I')
    root=repo if (repo/'release-ops/public-accepted-fixes.json').is_file() else repo.parent.parent
    catalog=json.loads((root/'release-ops/baselines/public-38i-baseline-origin-catalog.json').read_bytes())
    row=next(x for x in catalog['entries'] if x['identity']['public']['version']=='3.1.0-g3.6-workspace.38h')
    ev=row['evidence']
    expected={'package':row['source_archive'],'version':'3.1.0-g3.6-workspace.38h','source_commit':'b5c9c5d543a187eee9bc14a92faee927043c5e64','package_sha256':'69c44aec6c03c2990cc8a93a10b97733d90abf630bd7a02cbd9332f220ca7ed3','target_tree_sha256':'5eedeb782b08434c40ac607f0614dccfc2d3c1658376400586d1e3becf609bac','origin_sha256':ORIGIN_SHA}
    assert row['source_archive_sha256']==expected['package_sha256'] and row['identity']['public']['managed_tree_sha256']==expected['target_tree_sha256']
    assert ev['field_host_accepted'] is False and ev['run_id']==52509244741 and ev['artifact_id']==18137709775
    receipt=json.loads((P(baseline_dir)/'factory-build-receipt.json').read_bytes())
    assert all(receipt.get(k)==v for k,v in expected.items()) and not receipt['installation_authorized'] and not receipt['production_authorized'] and not receipt['release_ready']
    raw=(P(baseline_dir)/expected['package']).read_bytes()
    assert H(raw)==expected['package_sha256']
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        assert z.testzip() is None
        m=json.loads(z.read('manifest.json'))
        assert m['version']==expected['version'] and m['target_managed_tree_sha256']==expected['target_tree_sha256']
        assert m['compatibility']['host_handler_policy']=='sokna-public-host-handler-v1'
        files={f['path']:z.read('payload/'+f['path']) for f in m['files']}
        assert len(files)==len(m['files'])==267 and all(len(files[f['path']])==f['size'] and H(files[f['path']])==f['sha256'] for f in m['files'])
        assert tree(files)==expected['target_tree_sha256']
        ht=files['.htaccess'];assert H(ht)==ev['product_htaccess_sha256']
    return {'version':expected['version'],'managed_tree_sha256':expected['target_tree_sha256'],'product_htaccess_base64':base64.b64encode(ht).decode('ascii')},ev


def prepare(repo, origin, out, source_commit=None, candidate_code='37q', installed_baseline_dir=None, additional_installed_baseline_dir=None, current_installed_baseline_dir=None, published_38h_baseline_dir=None):
    # Candidate mode builds fresh release-intent bytes, never relabels a QA ZIP.
    assert candidate_code in ('37q','37u','37y','37z','38c','38d','38e','38f','38g','38h','38i')
    V = ({'38h':'3.1.0-g3.6-workspace.38h','38i':'3.1.1-g3.6-workspace.38i'}.get(candidate_code,'3.0.0-g3.6-workspace.'+candidate_code)) if source_commit is not None else globals()['V']
    additional_baselines=[];additional_baseline_provenance=[]
    if source_commit is not None:
        baseline38d,provenance38d=load_installed_baseline(repo,installed_baseline_dir,candidate_code)
        additional_baselines.append(baseline38d);additional_baseline_provenance.append(provenance38d)
        if candidate_code in ('38g','38h','38i'):
            baseline38e,provenance38e=load_field_accepted_38e_baseline(repo,additional_installed_baseline_dir)
            additional_baselines.append(baseline38e);additional_baseline_provenance.append(provenance38e)
            if candidate_code in ('38h','38i'):
                baseline38g,provenance38g=load_field_accepted_38g_baseline(repo,current_installed_baseline_dir)
                additional_baselines.append(baseline38g);additional_baseline_provenance.append(provenance38g)
            if candidate_code=='38i':
                baseline38h,provenance38h=load_published_38h_baseline(repo,published_38h_baseline_dir)
                additional_baselines.append(baseline38h);additional_baseline_provenance.append(provenance38h)
        elif additional_installed_baseline_dir is not None:
            raise ValueError('additional installed baseline is only valid for 38G')
        if any(b['version']>=V for b in additional_baselines): raise ValueError('installed baseline must be older than the candidate')
    additional_baseline=additional_baselines[0] if additional_baselines else None
    additional_baseline_provenance_one=additional_baseline_provenance[0] if additional_baseline_provenance else None
    if source_commit is not None:
        import subprocess
        assert subprocess.check_output(['git','-C',str(repo),'rev-parse','HEAD'],text=True).strip()==source_commit
    classification = 'F10_RELEASE_CANDIDATE_NOT_AUTHORIZED' if source_commit is not None else 'QA_ONLY_NOT_INSTALL'
    scope = 'F10 in-place upgrade candidate; source and field approval pending' if source_commit is not None else 'first-hop target inspection only'
    if H(origin.read_bytes()) != ORIGIN_SHA:
        raise ValueError('wrong historical JX bytes')
    out.mkdir(parents=True, exist_ok=False)
    with zipfile.ZipFile(origin) as z:
        if z.testzip() is not None:
            raise ValueError('bad JX CRC')
        ref=json.loads(z.read('tools/clean-install-identity-v1.json'))
        old={r['path']:z.read(r['path']) for r in ref['files']}
        protected={r['path']:z.read(r['path']) for r in ref['protected_files']}
        assert tree(old)==CANON
        assert all(H(protected[r['path']])==r['sha256'] for r in ref['protected_files'])
    root=repo/'apps/public'
    source={p.relative_to(root).as_posix():p.read_bytes() for p in root.rglob('*') if p.is_file()}
    assert all(source.get(n)==b for n,b in protected.items()), 'protected source changed'
    assert not any(n.startswith(('storage/','tools/','var/')) or n in ('config.php','install.lock','php.ini','.user.ini','sokna-first-hop.php') for n in source)
    assert all(n not in source for n in PRESERVED_RUNTIME_FILES), 'legacy host-owned runtime resources are not release inputs'
    preserved_runtime_files={n:{'sha256':H(old[n]),'size':len(old[n])} for n in PRESERVED_RUNTIME_FILES}
    assert all(n in old for n in PRESERVED_RUNTIME_FILES), 'exact JX preserved resources are required'
    origin_managed_tree=tree({n:b for n,b in old.items() if n not in PRESERVED_RUNTIME_FILES})
    managed={n:b for n,b in source.items() if n not in protected}
    assert {n:b for n,b in old.items() if n.startswith('database/migrations/')}=={n:b for n,b in managed.items() if n.startswith('database/migrations/')}
    rid='sokna-'+candidate_code+'-f10-candidate' if source_commit is not None else 'sokna-36o-first-hop-target-qa-not-install'
    managed['VERSION.txt']=(V+'\n').encode()
    name='src/Update/emergency-owner-v1.json';o=json.loads(managed[name]);o['release_version']=V;assert o['sha256']==H(managed['src/Update/EmergencyOwnerCandidate.php']);managed[name]=J(o)
    name='resources/release-identity-v1.json';i=json.loads(managed[name]);i.update(version=V,release_set_id=rid,qualification={'tier':classification,'claim_rule':scope});i['baseline']['source_versions']=[ORIGIN]+[b['version'] for b in additional_baselines];ex=set(i['source']['digest_excludes']);i['source'].update(canonical_tree_sha256=canon(managed,ex),canonical_file_count=len(set(managed)-ex),managed_file_count=len(managed),source_ref=('git:'+source_commit) if source_commit is not None else 'exact current tracked source; fixture only');managed[name]=J(i)
    name='resources/build-provenance.json';p=json.loads(managed[name]);p.update(version=V,release_set_id=rid,classification=classification,qualification_only=True,installation_authorized=False,production_authorized=False,consolidated_source_sha256=i['source']['canonical_tree_sha256'],scope=scope);p.update(source_commit=source_commit,source='git:'+source_commit,operator_warning='Not authorized for installation; exact candidate qualification required') if source_commit is not None else None;managed[name]=J(p)
    assert managed['recovery.php']!=old['recovery.php']
    assert managed['src/Recovery/StableRecoveryService.php']!=old['src/Recovery/StableRecoveryService.php']
    from copy import deepcopy
    manifest={'format':'sokna-component-package-v1','schema_version':1,'component':'public-edge','version':V,'target_managed_tree_sha256':tree(managed),'files':rows(managed),'contracts':{'local_public_contract':1,'public_managed_tree_policy':'sokna-public-runtime-excluded-v1'},'compatibility':{'host_handler_policy':'sokna-public-host-handler-v1','supported_baselines':[{'version':ORIGIN,'managed_tree_sha256':origin_managed_tree,'product_htaccess_base64':base64.b64encode(old['.htaccess']).decode('ascii')}]+additional_baselines},'qualification':classification,'provenance':{'installation_authorized':False,'production_host_qualified':False}}
    spec=importlib.util.spec_from_file_location('existing_browser_builder',repo/'release-ops/first-hop/build_browser_entry.py');builder=importlib.util.module_from_spec(spec);spec.loader.exec_module(builder)
    cases={}
    def case(name, files, change=None):
        m=deepcopy(manifest);m['files']=rows(files);m['target_managed_tree_sha256']=tree(files)
        if change:change(m)
        d=out/name;d.mkdir();z=d/'qa-target.zip';sha=pack(z,{'manifest.json':J(m)}|{'payload/'+n:b for n,b in files.items()});entry=d/'sokna-first-hop.php';builder.build(repo,origin,entry,z);cases[name]={'sha256':sha,'entry_sha256':H(entry.read_bytes()),'target_tree':m['target_managed_tree_sha256']}
    case('valid',managed)
    # The next ordinary update is a separate exact test snapshot, not an
    # owner package. It preserves all protected paths and the Recovery entry.
    successor_versions={'3.1.1-g3.6-workspace.38i':'3.1.2-g3.6-workspace.38j-successor-qa','3.1.0-g3.6-workspace.38h':'3.1.1-g3.6-workspace.38i-successor-qa','3.0.0-g3.6-workspace.38g':'3.0.0-g3.6-workspace.38h-successor-qa','3.0.0-g3.6-workspace.38f':'3.0.0-g3.6-workspace.38g-successor-qa','3.0.0-g3.6-workspace.38e':'3.0.0-g3.6-workspace.38f-successor-qa','3.0.0-g3.6-workspace.38d':'3.0.0-g3.6-workspace.38e-successor-qa','3.0.0-g3.6-workspace.38c':'3.0.0-g3.6-workspace.38d-successor-qa','3.0.0-g3.6-workspace.37z':'3.0.0-g3.6-workspace.38c-successor-qa','3.0.0-g3.6-workspace.37y':'3.0.0-g3.6-workspace.38a-successor-qa','3.0.0-g3.6-workspace.37u':'3.0.0-g3.6-workspace.37v-successor-qa'}
    successor_version=(successor_versions.get(V,'3.0.0-g3.6-workspace.37r-successor-qa') if source_commit is not None else '3.0.0-g3.6-workspace.36p-successor-qa')
    successor=managed.copy();successor['VERSION.txt']=(successor_version+'\n').encode()
    # Deliberately change executable managed owners, not just version metadata.
    # These are disposable contract witnesses, NEVER production features.
    def change(path, old, new):
        data=successor[path];assert data.count(old)==1,(path,old);successor[path]=data.replace(old,new)
    change('src/Update/RoutinePublicUpdateService.php',b"'unified_full_v1_supported'=>true,",b"'unified_full_v1_supported'=>true,'qa_successor_routine_contract'=>'executed',")
    change('src/Update/IndependentEmergencyRoutineBridge.php',b"$snapshot['channel'] = 'emergency_independent_routine_v2';",b"$snapshot['channel'] = 'emergency_independent_routine_v2';$snapshot['qa_successor_emergency_contract']='executed';")
    change('src/Maintenance/PublicMaintenanceKernel.php',b'public const PROTOCOL_MINOR=4;',b'public const PROTOCOL_MINOR=5;')
    change('src/Recovery/StableRecoveryService.php',b"'format'=>'sokna-stable-recovery-snapshot-v1',",b"'format'=>'sokna-stable-recovery-snapshot-v1','qa_successor_recovery_contract'=>'executed',")
    change('src/Update/PublicUpdatePreflight.php',b"'scope'=>'first_hop_file_fence_only'",b"'scope'=>'first_hop_file_fence_only','qa_successor_preflight_contract'=>'executed'")
    migration='0014_qa_successor_additive'
    sql=b'CREATE TABLE IF NOT EXISTS scm_qa_successor_marker (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB;\n'
    successor['database/migrations/'+migration+'.sql']=sql
    name='resources/public-db-backup-profile-v1.json';bp=json.loads(successor[name]);bp['tables'].append('scm_qa_successor_marker');bp['tables'].sort();bp['sql_sha256'][migration]=H(sql);successor[name]=J(bp)
    assert all(successor[n]==v for n,v in managed.items() if n.startswith('database/migrations/'))
    name='src/Update/emergency-owner-v1.json';o=json.loads(successor[name]);o['release_version']=successor_version;successor[name]=J(o)
    name='resources/release-identity-v1.json';i=json.loads(successor[name]);i.update(version=successor_version,release_set_id='sokna-'+successor_version.rsplit('.',1)[1].split('-',1)[0]+'-successor-qa-not-install',qualification={'tier':'QA_ONLY_NOT_INSTALL','claim_rule':'ordinary successor fixture only'});i['baseline']['source_versions']=[V];ex=set(i['source']['digest_excludes']);i['source'].update(canonical_tree_sha256=canon(successor,ex),canonical_file_count=len(set(successor)-ex),managed_file_count=len(successor));successor[name]=J(i)
    name='resources/build-provenance.json';p=json.loads(successor[name]);p.update(version=successor_version,release_set_id=i['release_set_id'],consolidated_source_sha256=i['source']['canonical_tree_sha256'],scope='ordinary successor fixture only',classification='QA_ONLY_NOT_INSTALL');successor[name]=J(p)
    sm=deepcopy(manifest);sm.update(version=successor_version,files=rows(successor),target_managed_tree_sha256=tree(successor),qualification='QA_ONLY_NOT_INSTALL');sm['compatibility']['supported_baselines']=[{'version':V,'managed_tree_sha256':tree(managed),'product_htaccess_base64':base64.b64encode(managed['.htaccess']).decode('ascii')}]
    sha=pack(out/'qa-successor.zip',{'manifest.json':J(sm)}|{'payload/'+n:b for n,b in successor.items()});successor_info={'version':successor_version,'package_sha256':sha,'target_tree':tree(successor),'target_raw_handler_tree':tree(successor|{'.htaccess':successor['.htaccess']+SUFFIX}),'target_fpm_handler_tree':tree(successor|{'.htaccess':successor['.htaccess']+FPM_SUFFIX}),'migration':migration,'functional_changes':sorted(n for n,v in successor.items() if managed.get(n)!=v and n not in ('VERSION.txt','resources/release-identity-v1.json','resources/build-provenance.json','src/Update/emergency-owner-v1.json'))}
    case('bad-baseline',managed,lambda m:m['compatibility']['supported_baselines'][0].update(managed_tree_sha256='0'*64))
    case('no-host-policy',managed,lambda m:m['compatibility'].pop('host_handler_policy'))
    case('bad-target-tree',managed,lambda m:m.update(target_managed_tree_sha256='0'*64))
    case('bad-recovery',managed|{'recovery.php':b'<?php function broken('})
    case('protected-path',managed|{'emergency.php':protected['emergency.php']})
    case('preserved-runtime-path',managed|{PRESERVED_RUNTIME_FILES[0]:old[PRESERVED_RUNTIME_FILES[0]]})
    case('bad-member',managed,lambda m:next(row for row in m['files'] if row['path']=='index.php').update(sha256='0'*64))
    # Tamper the compiled package pin (not the operator-selected payload) to
    # verify the web entry fails before any package scratch/stage is created.
    d=out/'wrong-pin';d.mkdir();raw=(out/'valid/sokna-first-hop.php').read_bytes();pin=cases['valid']['sha256'].encode();assert raw.count(pin)==1;bad=raw.replace(pin,b'0'*64);(d/'sokna-first-hop.php').write_bytes(bad);cases['wrong-pin']={'entry_sha256':H(bad)}
    # Deliberately package a symlink member. Builder permits valid ZIP transport;
    # the runtime must reject special entries even if their bytes match manifest.
    d=out/'special-member';d.mkdir();z=d/'qa-target.zip';data={'manifest.json':J(manifest)}|{'payload/'+n:b for n,b in managed.items()}
    with zipfile.ZipFile(z,'w',compression=zipfile.ZIP_DEFLATED) as a:
        for n,b in sorted(data.items()):
            x=zipfile.ZipInfo(n,(2026,12,20,0,0,0));x.compress_type=zipfile.ZIP_DEFLATED;x.external_attr=(0o120777 if n=='payload/index.php' else 0o100644)<<16;a.writestr(x,b)
    builder.build(repo,origin,d/'sokna-first-hop.php',z);cases['special-member']={'sha256':H(z.read_bytes()),'entry_sha256':H((d/'sokna-first-hop.php').read_bytes())}
    (out/'expectations.json').write_bytes(J({'source_commit':source_commit,'source_tree':tree(source),'origin_sha256':ORIGIN_SHA,'target_version':V,'target_tree':tree(managed),'target_raw_handler_tree':tree(managed|{'.htaccess':managed['.htaccess']+SUFFIX}),'target_fpm_handler_tree':tree(managed|{'.htaccess':managed['.htaccess']+FPM_SUFFIX}),'managed_files':len(managed),'changes':sum(old.get(n)!=b for n,b in managed.items()),'deletes':len(set(old)-set(managed)-set(PRESERVED_RUNTIME_FILES)),'preserved_runtime_files':preserved_runtime_files,'additional_baseline':additional_baseline_provenance_one,'additional_baselines':additional_baseline_provenance,'legacy_origin_tree_sha256':tree(old),'legacy_origin_file_count':len(old),'origin_managed_tree_sha256':origin_managed_tree,'cases':cases,'successor':successor_info,'release_ready':False}))


if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--repo',required=True,type=P);p.add_argument('--origin',required=True,type=P);p.add_argument('--out',required=True,type=P);p.add_argument('--source-commit',help='Build a new F10 release-intent candidate from exact checkout; NOT release approval');p.add_argument('--candidate-code',choices=['37q','37u','37y','37z','38c','38d','38e','38f','38g','38h','38i'],default='37q');p.add_argument('--installed-baseline-dir',type=P);p.add_argument('--additional-installed-baseline-dir',type=P);p.add_argument('--current-installed-baseline-dir',type=P);p.add_argument('--published-38h-baseline-dir',type=P);a=p.parse_args();prepare(a.repo,a.origin,a.out,a.source_commit,a.candidate_code,a.installed_baseline_dir,a.additional_installed_baseline_dir,a.current_installed_baseline_dir,a.published_38h_baseline_dir)
