import base64,fcntl,hashlib,hmac,http.cookiejar,json,os,pathlib,re,secrets,subprocess,time,urllib.request,urllib.error,urllib.parse,zipfile
r=pathlib.Path(os.environ['RUNNER_TEMP'])
candidate=r/'exact-public'
inputs=json.loads((r/'clean-input.json').read_bytes())
p=candidate/inputs['file']; sha=lambda x:hashlib.sha256(x).hexdigest()
expected=inputs['sha256'];target=inputs['version'];migration_count=inputs['migrations']
assert sha(p.read_bytes())==expected
root=r/'empty-public';root.mkdir()
storage=r/'private-public';storage.mkdir()
with zipfile.ZipFile(p) as z:
    z.extractall(root)
identity=json.loads((root/'tools/clean-install-identity-v1.json').read_text())
assert not (root/'config.php').exists() and not (root/'install.lock').exists()
log=(r/'clean-server.log').open('w')
router=r/'router.php'
router.write_text("<?php\n$p=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);if(in_array($p,['/emergency.php','/recovery.php','/setup/api.php','/setup/index.php'],true))return false;require "+repr(str(root/'index.php'))+";\n")
proc=subprocess.Popen(['php8.3','-d','upload_max_filesize=16M','-d','post_max_size=24M','-S','127.0.0.1:18080','-t',str(root),str(router)],cwd=root,stdout=log,stderr=log)

opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def req(path,body=None):
    data=None if body is None else json.dumps(body).encode()
    request=urllib.request.Request('http://127.0.0.1:18080'+path,data=data,headers={'Content-Type':'application/json'})
    try: res=opener.open(request,timeout=40)
    except urllib.error.HTTPError as ex: res=ex
    return res.status,res.read()
def api(action,body=None):
    status,raw=req('/setup/api.php?action='+action,body)
    return status,json.loads(raw)
try:
    for _ in range(50):
        try:
            status,raw=req('/__sokna_route_probe__')
            if status==204:break
        except OSError:pass
        time.sleep(.2)
    else:raise AssertionError('router did not start')
    status,start=api('status');assert status==200 and start['success'] and not start['setup']['installed'],start
    body=dict(csrf=start['csrf'],storage_dir=str(storage),db=dict(host='127.0.0.1',port='3306',name='sokna_clean_disposable_qa',user='root',password='fixture-db-only',pass_='fixture-db-only'),create_database=True,routing_probe_ok=True,owner_password='DisposableOwnerQA-123',emergency_password='DisposableEmergencyQA-123')
    body['db']['pass']=body['db'].pop('pass_')
    status,denied=api('install',dict(body,csrf='invalid'));assert status==403 and not (root/'config.php').exists(),denied
    status,installed=api('install',body)
    assert status==200 and installed['success'] and installed['installed'] and installed['owner_initialized'] and not installed['paired'],{k:v for k,v in installed.items() if k!='pairing_code'}
    status,raw=req('/health');health=json.loads(raw)
    assert status==200 and health['ok'] and health['applied_migrations']==migration_count and health['pending_migrations']==0 and health['emergency_ready'] and health['version']==target,health
    ledger=json.loads((storage/'routine-update-v2/state.json').read_text())
    assert ledger['active_managed_tree_sha256']==identity['managed_tree_sha256']
    pair=dict(pairing_code='000000000000000000',installation_id='fixture-clean-exact-qa',shared_secret=secrets.token_hex(32),display_name='Synthetic QA')
    status,bad=api('pair',pair);assert status==401,bad
    pair['pairing_code']=installed['pairing_code']
    status,paired=api('pair',pair)
    assert status==200 and paired['paired'] and paired['authority_epoch']==1 and paired['guest_intake_enabled'],paired
    status,again=api('pair',pair);assert status==409,again
    status,end=api('status');assert status==200 and end['setup']['paired']
    # A separate process/owner uses the existing lifecycle mutex.
    # Check read-only health and installed Setup admission, then release.
    with (storage/'public-update-lifecycle.lock').open('rb') as guard:
        fcntl.flock(guard,fcntl.LOCK_EX|fcntl.LOCK_NB)
        status,raw=req('/health');assert status==503
        status,raw=req('/setup/api.php?action=status');assert status==503
        fcntl.flock(guard,fcntl.LOCK_UN)
    status,raw=req('/health');assert status==200 and json.loads(raw)['ok']
    status,end=api('status');assert status==200 and end['setup']['paired']
    print('PASS installed native HTTP admission under exclusive lifecycle lease and recovery after release')

    with zipfile.ZipFile(p) as z:
        assert all(sha((root/n).read_bytes())==sha(z.read(n)) for n in z.namelist() if not n.endswith('/'))
    assert sha(p.read_bytes())==expected
    proof=dict(scope='EXACT_PUBLIC_CLEAN_NATIVE_QA_ONLY',production_authorized=False,origin='empty directory and new MariaDB schema',target=health['version'],sha256=sha(p.read_bytes()),migrations=migration_count,owner_initialized=True,pairing=True,replay_pair_rejected=True,managed_tree=identity['managed_tree_sha256'],all_zip_files_unchanged=True,exclusive_lease_admission=True)
    (r/'clean-acceptance.json').write_text(json.dumps(proof,indent=2))
    print('PASS CLEAN EMPTY INSTALL AND PAIRING QA ONLY',proof)
finally:
    proc.terminate();proc.wait(timeout=10);log.close()
