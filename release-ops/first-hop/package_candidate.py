#!/usr/bin/env python3
"""Register exact first-hop candidate bytes for the existing shared factory.

No source approval, production authorization or live installation is inferred.
The only user-operated wrapper contains the tested self-contained launcher.
"""
import argparse
import base64
import hashlib
import json
import pathlib
import re
import shutil
import zipfile

P = pathlib.Path
VERSION = '3.0.0-g3.6-workspace.37q'
ARTIFACT = 'SOKNA-PUBLIC-37Q-F10-CANDIDATE-EXACT-INPUT'
INNER = 'SOKNA-PUBLIC-37Q-F10-UPDATE-CANDIDATE.zip'
OUTER = 'SOKNA-PUBLIC-37Q-F10-FIRST-HOP-CANDIDATE.zip'

def H(b): return hashlib.sha256(b).hexdigest()
def J(d): return (json.dumps(d, ensure_ascii=False, sort_keys=True, indent=2)+'\n').encode('utf-8')
def need(condition, message):
    if not condition: raise ValueError(message)

def build(cases, source_commit, registered, handoff, candidate_code='37q'):
    need(candidate_code in ('37q','37u','37y','37z','38c','38d','38e','38f','38g','38h','38i'), 'invalid candidate code')
    VERSION={'38h':'3.1.0-g3.6-workspace.38h','38i':'3.1.1-g3.6-workspace.38i'}.get(candidate_code,'3.0.0-g3.6-workspace.'+candidate_code)
    ARTIFACT='SOKNA-PUBLIC-'+candidate_code.upper()+'-F10-CANDIDATE-EXACT-INPUT'
    INNER='SOKNA-PUBLIC-'+candidate_code.upper()+'-F10-UPDATE-CANDIDATE.zip'
    OUTER='SOKNA-PUBLIC-'+candidate_code.upper()+'-F10-FIRST-HOP-CANDIDATE.zip'
    need(re.fullmatch(r'[0-9a-f]{40}', source_commit), 'invalid source commit')
    e = json.loads((cases/'expectations.json').read_text())
    need(e['target_version']==VERSION and e['release_ready'] is False, 'not F10 candidate')
    need(e.get('source_commit')==source_commit, 'source commit mismatch')
    raw=(cases/'valid/qa-target.zip').read_bytes()
    entry=(cases/'valid/sokna-first-hop.php').read_bytes()
    need(H(raw)==e['cases']['valid']['sha256'] and H(entry)==e['cases']['valid']['entry_sha256'], 'candidate input changed')
    need(entry.count(base64.b64encode(raw))==1 and entry.count(H(raw).encode())==1, 'launcher does not embed exact ZIP and pin')
    with zipfile.ZipFile(cases/'valid/qa-target.zip') as z:
        need(z.testzip() is None and len(z.namelist())==len(set(z.namelist())), 'inner ZIP invalid')
        m=json.loads(z.read('manifest.json'))
        need(m['version']==VERSION and m['target_managed_tree_sha256']==e['target_tree'], 'manifest identity mismatch')
        need(m['qualification']=='F10_RELEASE_CANDIDATE_NOT_AUTHORIZED' and m['provenance']['installation_authorized'] is False, 'incorrect candidate classification')
    registered.mkdir(parents=True, exist_ok=False)
    handoff.mkdir(parents=True, exist_ok=False)
    (registered/INNER).write_bytes(raw)
    with zipfile.ZipFile(handoff/OUTER,'w',compression=zipfile.ZIP_DEFLATED) as z:
        i=zipfile.ZipInfo('sokna-first-hop.php',(2026,12,22,0,0,0));i.compress_type=zipfile.ZIP_DEFLATED;i.external_attr=0o100644<<16;z.writestr(i,entry)
    with zipfile.ZipFile(handoff/OUTER) as z:
        need(z.namelist()==['sokna-first-hop.php'] and z.testzip() is None and z.read('sokna-first-hop.php')==entry,'outer transport mismatch')
    r={'schema':'sokna-f10-first-hop-candidate-receipt-v1','version':VERSION,'source_commit':source_commit,'source_tree_sha256':e['source_tree'],'target_tree_sha256':e['target_tree'],'origin_sha256':e['origin_sha256'],'package':INNER,'package_sha256':H(raw),'launcher_sha256':H(entry),'wrapper':OUTER,'wrapper_sha256':H((handoff/OUTER).read_bytes()),'production_authorized':False,'installation_authorized':False,'release_ready':False}
    (registered/'factory-build-receipt.json').write_bytes(J(r))
    (handoff/'factory-build-receipt.json').write_bytes(J(r))
    (registered/'candidate-contract.json').write_bytes(J({'schema':'sokna-candidate-contract-v1','component':'public','producer':{'run_id':'same_run','artifact':ARTIFACT},'source_authority':{'approved_checkpoint':'F10-'+candidate_code.upper()+'-source-approval-pending','source_sha256':e['source_tree'],'source_approved_for_release':False},'packages':[{'file':INNER,'sha256':H(raw),'component':'public','kind':'public-update','version':VERSION}],'supporting_files':[{'file':'factory-build-receipt.json','sha256':H(J(r))}],'production_authorized':False}))
    return r

if __name__=='__main__':
    a=argparse.ArgumentParser();a.add_argument('--cases',type=P,required=True);a.add_argument('--source-commit',required=True);a.add_argument('--registered',type=P,required=True);a.add_argument('--handoff',type=P,required=True);a.add_argument('--candidate-code',choices=['37q','37u','37y','37z','38c','38d','38e','38f','38g','38h','38i'],default='37q');v=a.parse_args();print(json.dumps(build(v.cases,v.source_commit,v.registered,v.handoff,v.candidate_code),sort_keys=True))
