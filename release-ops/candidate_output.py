#!/usr/bin/env python3
"""Prepare the flat central-admission contract only for a fresh same-run producer.
Historical/nested artifacts are never repackaged by this routine.
"""
import hashlib
import json
from pathlib import Path

ARTIFACT = 'SOKNA-PUBLIC-CLEAN-MIGRATION-QA-NOT-INSTALL'


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def require(ok, message):
    if not ok:
        raise ValueError(message)


def prepare(root):
    root = Path(root)
    c = root/'candidate'
    b = json.loads((c/'factory-build-receipt.json').read_bytes())
    r = json.loads((root/'factory-result.json').read_bytes())
    name = b['clean_file']
    require(Path(name).name == name and name.endswith('-CLEAN-QA-NOT-INSTALL.zip')
            and set(p.name for p in c.iterdir()) == {name,'factory-build-receipt.json'}
            and all(p.is_file() and not p.is_symlink() for p in c.iterdir()), 'FRESH_PRODUCER_OUTPUT_REQUIRED')
    require(r['status']=='PASS_STATIC_QA_NOT_INSTALL' and r['production_authorized'] is False
            and b['status']=='REGISTERED_SOURCE_CLEAN_QA_ONLY' and b['production_authorized'] is False
            and b['delivery_authorized'] is False and b['source_approved_for_release'] is False
            and b['native_acceptance']=='NOT_RUN' and r['source_sha256']==b['source_sha256']
            and r['candidate_file']==name and digest(c/name)==b['clean_sha256']==r['candidate_sha256'],
            'PRODUCER_RECEIPT_IDENTITY')
    for src,dst in [('factory-result.json','factory-result.json'),('module-coverage.json','module-coverage.json'),('builder.log','builder-output.txt')]:
        p=root/src
        require(p.is_file() and not p.is_symlink() and p.stat().st_size<=1048576, 'SUPPORTING_FILE_INVALID')
        with (c/dst).open('xb') as f:
            f.write(p.read_bytes())
    support=[{'file':n,'sha256':digest(c/n)} for n in ('factory-build-receipt.json','factory-result.json','module-coverage.json','builder-output.txt')]
    spec=dict(schema='sokna-candidate-contract-v1', component='public', producer={'run_id':'same_run','artifact':ARTIFACT},
              production_authorized=False, source_authority={'approved_checkpoint':b['checkpoint'],'source_sha256':b['source_sha256'],'source_approved_for_release':False},
              packages=[dict(component='public',kind='public-clean',file=name,version=b['target'],sha256=b['clean_sha256'])],
              supporting_files=support)
    with (c/'candidate-contract.json').open('x',encoding='utf-8') as f:
        json.dump(spec,f,sort_keys=True,indent=2);f.write('\n')
    return c/'candidate-contract.json'


if __name__ == '__main__':
    import sys
    prepare(Path(sys.argv[1]))
