import hashlib,json,pathlib,shutil,tempfile,subprocess,os,sys


def main():
    if len(sys.argv) != 3:
        raise SystemExit("Usage: python test_public_first_hop_origin.py <exact unpacked JX> <Public source>")
    P=pathlib.Path(__file__).resolve().parent
    J=pathlib.Path(sys.argv[1]).resolve(); source=pathlib.Path(sys.argv[2]).resolve(); ref=J/'tools/clean-install-identity-v1.json'; ht=J/'.htaccess'; m=json.loads(ref.read_text()); sha=lambda b:hashlib.sha256(b).hexdigest(); tree=lambda d:sha(b''.join(k.encode()+b'\0'+v.encode()+b'\n' for k,v in sorted(d.items())))
    expected={x['path']:x['sha256'] for x in m['files']}; base=tree(expected); assert base==m['managed_tree_sha256']
    preserved_paths=('resources/H297_MENU_PRODUCT_MODEL_V2.json','resources/MAINTENANCE_V4_S7E5D1B2A_OWNER_HOOKS.json','resources/MAINTENANCE_V4_S7E5D1B_SHARED_OWNER_PROTOCOL.json')
    preserved={n:sha((J/n).read_bytes()) for n in preserved_paths};assert all(expected.get(n)==h for n,h in preserved.items())
    origin_managed_tree=tree({n:h for n,h in expected.items() if n not in preserved_paths})
    state={'format':'sokna-public-routine-update-state-v2','schema_version':2,'managed_tree_policy':m['managed_tree_policy'],'active_version':m['version'],'active_product_tree_sha256':base,'active_managed_tree_sha256':base,'staged':None,'pending_verification':None,'activation_journal':None,'db_forward_fence':None,'history':[]}
    suffix=b'\n<IfModule mime_module>\n  AddHandler application/x-httpd-php .php\n</IfModule>\n'
    def snap(root):
     return {str(p.relative_to(root)):(('link',os.readlink(p)) if p.is_symlink() else ('file',sha(p.read_bytes()),p.stat().st_nlink) if p.is_file() else ('dir',)) for p in root.rglob('*')}
    def test(name,mutate=None,ok=False,raw=None):
     with tempfile.TemporaryDirectory() as d:
      d=pathlib.Path(d); r=d/'public'; s=d/'private'; shutil.copytree(J,r); (s/'routine-update-v2').mkdir(parents=True); st=dict(state); (r/'config.php').write_text('<?php return [];'); (r/'install.lock').write_text(json.dumps({'format':'sokna-public-install-lock-v1','public_instance_id':'public-synthetic-test'})); e=s/'routine-update-v2/state.json'; e.write_text(json.dumps(st)); a=ref
      if mutate:
       new=mutate(r,s,st,e,d)
       if new is not None:a=new
      before=snap(d)
      p=subprocess.run(['php',str(P/'public_first_hop_origin_probe.php'),str(source),str(r),str(s),str(a),str(ht)],capture_output=True,text=True)
      assert before==snap(d),name+' unexpectedly wrote to fixture'
      try: x=json.loads(p.stdout)
      except Exception:raise AssertionError((name,p.returncode,p.stdout,p.stderr))
      assert (p.returncode==0)==ok,(name,p.returncode,x,p.stderr)
      if ok:
       assert x['origin_qualified'] and x['mutation_authorized'] is False and x['managed_count']==len(m['files'])-len(preserved_paths) and x['protected_count']==6 and x['preserved_runtime_count']==3 and x['preserved_runtime_files']==preserved and x['canonical_tree_sha256']==origin_managed_tree
       if raw is not None:assert x['ledger_matches_raw']==raw,(name,x)
      else:assert x['error']=='first_hop_origin_unqualified',(name,x)
      print('PASS',name,json.dumps(x,ensure_ascii=False));return x

    def append(r,s,st,e,d): (r/'.htaccess').write_bytes(ht.read_bytes()+suffix)
    def rawpin(r,s,st,e,d):
     append(r,s,st,e,d); v=tree(expected|{'.htaccess':sha((r/'.htaccess').read_bytes())}); st.update(active_product_tree_sha256=v,active_managed_tree_sha256=v); e.write_text(json.dumps(st))
    # A cPanel MIME slot is configuration metadata. The exact product bytes
    # and both legitimate historical ledger pins remain mandatory.
    field_suffix=('\n# php -- BEGIN cPanel-generated handler, do not edit\n# Set the “ea-php82” package as the default “PHP” programming language.\n<IfModule mime_module>\n  AddHandler application/x-httpd-ea-php82 .php .php8 .phtml\n</IfModule>\n# php -- END cPanel-generated handler, do not edit\n').encode()
    def field_slot(pin,ini=False):
     def f(r,s,st,e,d):
      raw=ht.read_bytes()+field_suffix;(r/'.htaccess').write_bytes(raw)
      digest=tree(expected|{'.htaccess':sha(raw)})
      # Synthetic ini, never a real host path or log location.
      legacy=expected|{'.htaccess':sha(raw) if pin=='raw' else sha(ht.read_bytes())}
      if ini:
       data=b'log_errors = On\n';(r/'.user.ini').write_bytes(data);legacy['.user.ini']=sha(data)
      st.update(active_product_tree_sha256=digest if pin=='raw' else base,active_managed_tree_sha256=tree(legacy));e.write_text(json.dumps(st))
     return f
    def statechange(**kw):
     def f(r,s,st,e,d): st.update(kw);e.write_text(json.dumps(st))
     return f

    def manifest(r,s,st,e,d):p=d/'false.json';p.write_bytes(ref.read_bytes()+b' ');return p

    def link(r,s,st,e,d): p=r/'VERSION.txt';q=d/'version';p.rename(q);p.symlink_to(q)
    def hardlink(r,s,st,e,d):os.link(r/'VERSION.txt',d/'alias')
    def dirlink(r,s,st,e,d): (r/'alias').symlink_to(r/'assets',target_is_directory=True)
    def preserved_mutation(r,s,st,e,d):
     p=r/preserved_paths[0];p.write_bytes(p.read_bytes()+b'fixture mutation')
    def preserved_missing(r,s,st,e,d):(r/preserved_paths[1]).unlink()
    def preserved_link(r,s,st,e,d):
     p=r/preserved_paths[2];q=d/'preserved-resource';p.rename(q);p.symlink_to(q)
    test('exact JX',ok=True,raw=True)
    test('allowlisted handler, canonical ledger',append,True,False)
    test('allowlisted handler, raw ledger',rawpin,True,True)
    test('cPanel ea-php82 canonical ledger',field_slot('canonical'),True,False)
    test('cPanel ea-php82 raw ledger and host ini',field_slot('raw',True),True,True)
    test('cPanel ea-php82 canonical ledger and host ini',field_slot('canonical',True),True,False)
    test('cPanel comment mismatch',lambda r,*_: (r/'.htaccess').write_bytes(ht.read_bytes()+field_suffix.replace('“ea-php82”'.encode(),'“ea-php83”'.encode())) and None)
    test('cPanel unrecognized additional directive',lambda r,*_: (r/'.htaccess').write_bytes(ht.read_bytes()+field_suffix+b'RewriteEngine On\n') and None)
    test('unknown handler',lambda r,*_: (r/'.htaccess').write_bytes(ht.read_bytes()+b'\nRewriteEngine On\n') and None)
    test('managed mutation',lambda r,*_: (r/'index.php').write_text('invalid') and None)
    test('preserved runtime mutation',preserved_mutation)
    test('preserved runtime missing',preserved_missing)
    test('preserved runtime symlink',preserved_link)
    test('protected mutation',lambda r,*_: (r/'emergency.php').write_text('invalid') and None)
    test('unknown managed file',lambda r,*_: (r/'extra.php').write_text('invalid') and None)
    test('unknown protected file',lambda r,*_: (r/'src/Emergency/extra.php').write_text('invalid') and None)
    test('symlink file',link);test('hard link',hardlink);test('directory alias',dirlink)
    test('manifest modified',manifest);test('wrong ledger',statechange(active_product_tree_sha256='0'*64));test('wrong recovery ledger',statechange(active_managed_tree_sha256='0'*64));test('pending transaction',statechange(pending_verification={'transaction_id':'synthetic'}));test('db fence',statechange(db_forward_fence={'transaction_id':'synthetic'}));test('missing state',lambda r,s,st,e,d:e.unlink());test('maintenance marker',lambda r,s,st,e,d:(e.parent/'activation.lock').touch());test('unrecorded ini drift',lambda r,*_:(r/'.user.ini').write_text('memory_limit=128M') and None)
    print('PASS 27/27 origin-only cases; fixtures unchanged; no activation, no database or network')


if __name__ == "__main__":
    main()
