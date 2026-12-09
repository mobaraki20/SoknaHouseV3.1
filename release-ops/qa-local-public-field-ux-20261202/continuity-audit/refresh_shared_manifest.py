#!/usr/bin/env python3
"""Rebuild the existing shared-staff-ui-v2 ledger, not the UI or a release package.
Requires exact audited source files; emits one byte-identical metadata file for both hosts.
Use before final source identity stamping; pass the intended immutable Local release version.
"""
import argparse,hashlib,json,pathlib
P=pathlib.Path
H=lambda b:hashlib.sha256(b).hexdigest()

def refresh(local,public,version,receipt):
    n='resources/SHARED_STAFF_UI_MANIFEST.json'
    old=(local/n).read_bytes();assert old==(public/n).read_bytes()
    m=json.loads(old)
    assert m['schema']==2 and m['contract']=='shared-staff-ui-v2' and m['artifact_sha256_algorithm']=='shared-local-path-sha256-ledger-v2'
    def ledger(rows):return H(''.join(r['local_path']+'\0'+r['sha256']+'\n' for r in sorted(rows,key=lambda x:x['local_path'])).encode())
    assert ledger(m['files'])==m['artifact_sha256']
    assert receipt['scope']=='SOURCE_CONTINUITY_AUDIT_ONLY' and receipt['production_authorized'] is False
    pins=receipt['expected_source_sha256']
    def actual(row):
        a=(local/row['local_path']).read_bytes();b=(public/row['public_path']).read_bytes()
        ha,hb=H(a),H(b)
        assert ha==pins['local'][row['local_path']] and hb==pins['public'][row['public_path']],row['local_path']
        return {'local_sha256':ha,'public_sha256':hb,'local_size_bytes':len(a),'public_size_bytes':len(b)}
    reasons={
      'public/assets/product-ui.css':('host-specific-style-scope','Field UX R2 recorded CSS as a host-specific exception: Local-only screens and host-specific report capabilities are retained; do not overwrite either file.'),
      'public/assets/reports-workspace.js':('report-host-capability-adapter','Field UX R2 recorded reports JS as a host-specific exception: Local authoritative document detail and Public projected-data/permission adapter remain distinct.')}
    common=[];exceptions=[];seen=set()
    for r in m['files']:
        a=actual(r);seen.add(r['local_path'])
        if a['local_sha256']==a['public_sha256']:
            common.append({**r,'sha256':a['local_sha256'],'size':a['local_size_bytes']})
        else:
            owner,reason=reasons[r['local_path']]
            exceptions.append({'local_path':r['local_path'],'public_path':r['public_path'],'owner':owner,'comparison':'host-adapter-with-shared-visual-contract','reason':reason,'reviewed_at':'2026-12-03',**a})
    assert len(common)==25 and {r['local_path'] for r in exceptions}==set(reasons)
    old_exceptions=[]
    for row in m['host_exceptions']:
        assert row['local_path'] not in seen;seen.add(row['local_path']);old_exceptions.append({**row,**actual(row)})
    assert len(old_exceptions)==10
    m['files']=common;m['host_exceptions']=old_exceptions+exceptions;m['artifact_sha256']=ledger(common);m['local_version']=version
    m['classification_note']='Field UX cumulative 2026-12-03: 25 shared paths byte-identical; 12 explicitly preserved host exceptions. This ledger proves byte identity, not visual or behavioral acceptance.'
    return (json.dumps(m,ensure_ascii=False,indent=2,sort_keys=True)+'\n').encode()

if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('local',type=P);p.add_argument('public',type=P);p.add_argument('version');p.add_argument('receipt',type=P);p.add_argument('output',type=P);a=p.parse_args()
    assert a.version.strip() and not a.output.exists()
    raw=refresh(a.local,a.public,a.version,json.loads(a.receipt.read_bytes()));a.output.write_bytes(raw)
    m=json.loads(raw);print('PASS refreshed shared UI metadata only',len(m['files']),len(m['host_exceptions']),m['artifact_sha256'],H(raw))
