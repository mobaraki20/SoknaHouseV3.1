#!/usr/bin/env python3
"""Stage durable, immutable historical Public inputs for the existing builder.
Only JW is the guarded intermediate of the JO route; never promote JO directly.
No network, deployment, credential access, or rewriting original archives.
"""
import hashlib
import json
import re
from pathlib import Path
import tempfile

from db_gate import checked_entries

LOCK = 'release-ops/inputs/public-jo-chain.json'


def need(ok, reason):
    if not ok:
        raise ValueError(reason)


def H(data):
    return hashlib.sha256(data).hexdigest()


def J(value):
    return (json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(',', ':')) + '\n').encode()


def tree(files):
    return H(''.join(n + '\0' + H(b) + '\n' for n, b in sorted(files.items())).encode())


def managed(files):
    return {n:b for n,b in files.items() if n.lower() not in ('config.php','install.lock','php.ini','.user.ini')
            and n not in ('README.md','manifest.json','emergency.php','resources/update-trust-v1.json')
            and not n.startswith(('storage/','tools/','Q3_P1_','src/Emergency/'))}


def require_forward(target, historical_terminal):
    def key(version):
        match = re.search(r'(?:^|-)workspace\.([0-9]{1,8})([a-z]{1,5})(?:-|$)', version)
        need(match is not None, 'PUBLIC_TARGET_ORDER_UNKNOWN')
        suffix = 0
        for ch in match.group(2):
            suffix = suffix * 26 + ord(ch) - 96
        return int(match.group(1)), suffix
    need(key(target) > key(historical_terminal), 'PUBLIC_TARGET_NOT_FORWARD_OF_HISTORICAL_TERMINAL')


def pinned_input(root, row):
    name = row['file']
    need(Path(name).name == name and name not in ('.','..'), 'PUBLIC_INPUT_FILENAME')
    p = root / name
    need(p.is_file() and not p.is_symlink() and p.resolve().parent == root.resolve(), 'PUBLIC_INPUT_MISSING:' + name)
    raw = p.read_bytes()
    need(H(raw) == row['sha256'] and ('bytes' not in row or len(raw) == row['bytes']), 'PUBLIC_INPUT_PIN:' + name)
    return raw


def stage(repo, inputs, out):
    lock = json.loads((repo / LOCK).read_bytes())
    need(lock['format'] == 'sokna-public-continuity-inputs-v1' and lock['scope'] == 'QA_ONLY_NOT_INSTALL'
         and lock['production_authorized'] is False and lock['policy']['initial_origin_only'] == 'JO'
         and lock['policy']['direct_jo_target_allowed'] is False and lock['policy']['prefix'] == ['JO','JT','JW']
         and lock['policy']['field_authorized'] is False, 'PUBLIC_CONTINUITY_SCOPE')
    a = lock['archives']
    need(set(a) == {'jo','jt','jw','jx','receiver_receipt','guarded_catalog'}, 'PUBLIC_INPUT_SET')
    raws = {k:pinned_input(inputs, row) for k,row in a.items() if k != 'jx'}
    files = {k:checked_entries(raws[k], 'public-' + k) for k in ('jo','jt','jw')}
    jo = lock['initial_origin']
    need(files['jo']['VERSION.txt'].decode().strip() == jo['version'] and tree(managed(files['jo'])) == jo['managed_tree_sha256'], 'PUBLIC_JO_EXACT_IDENTITY')
    rfiles = checked_entries(raws['receiver_receipt'], 'receiver-receipt')
    need(set(rfiles) == {'receiver-continuity.json'}, 'PUBLIC_RECEIVER_RECEIPT_LAYOUT')
    r = json.loads(rfiles['receiver-continuity.json'])
    need(r['scope'] == 'EXACT_PUBLIC_RECEIVER_CHAIN_DISPOSABLE_QA_ONLY'
         and r['status'] == 'PASS_EXACT_PUBLIC_RECEIVER_CONTINUITY_ONLY'
         and r['production_authorized'] is False and r['local_sender_acceptance'] is False
         and r['field_installation'] is False and r['exact_origin_sha256'] == a['jo']['sha256']
         and r['clean_setup_count'] == r['pairing_count'] == 1
         and all(r[k] is True for k in ('database_continuity','ledger_continuity','same_paired_installation','all_package_inputs_unchanged'))
         and len(r['steps']) == 3, 'PUBLIC_RECEIVER_RECEIPT_SCOPE')
    prev = jo
    historical = []
    for key, step in zip(('jt','jw'), r['steps'][:2]):
        m = json.loads(files[key]['manifest.json'])
        target = {'version':m['version'], 'managed_tree_sha256':m['target_managed_tree_sha256']}
        payload = {n[8:]:b for n,b in files[key].items() if n.startswith('payload/')}
        need(set(files[key]) == {'manifest.json'} | {'payload/' + n for n in payload}, 'PUBLIC_HISTORICAL_LAYOUT')
        need(m['format'] == 'sokna-component-package-v1' and m['schema_version'] == 1 and m['component'] == 'public-edge'
             and m['contracts']['public_managed_tree_policy'] == 'sokna-public-runtime-excluded-v1'
             and prev in m['compatibility']['supported_baselines']
             and len(m['files']) == len(payload)
             and {x['path']:(x['sha256'],x['size']) for x in m['files']} == {n:(H(b),len(b)) for n,b in payload.items()}
             and tree(payload) == target['managed_tree_sha256'], 'PUBLIC_HISTORICAL_MANIFEST:' + key)
        need(step['origin'] == prev['version'] and step['target'] == target['version']
             and step['target_tree_sha256'] == target['managed_tree_sha256'] and step['package_sha256'] == a[key]['sha256']
             and all(step[k] is True for k in ('independent_restore','same_installation','protected_files_unchanged','non_audit_tables_preserved','restart_before_commit','pending_cleared','committed'))
             and step['tables_restored'] == 28 and step['protocol'] == ('v2' if key == 'jt' else 'v3')
             and step['automatic_guarded_owner_backup'] is False, 'PUBLIC_HISTORICAL_RECEIVER_SCOPE:' + key)
        if key == 'jt':
            need(m['contracts']['legacy_bridge_v1'] is True, 'PUBLIC_FOUNDATION_REQUIRED')
        historical.append({'origin':prev,'target':target,'sha256':a[key]['sha256'],'file':a[key]['file'],
                           'prior_receiver_only':True,'pre_upload_independent_backup_restore_required':key != 'jx',
                           'guarded_backup_restore_required':key == 'jx'})
        prev = target
    need(historical[1]['target'] == lock['guarded_intermediate'], 'PUBLIC_GUARDED_INTERMEDIATE_IDENTITY')
    # JX is historical evidence only. Reuse its accepted exact receipt and pin,
    # never require its archive as an input to a different target build.
    terminal = lock['historical_terminal']; step = r['steps'][2]
    need(lock['policy']['historical_jx_archive_required_for_new_build'] is False
         and step['origin'] == prev['version'] and step['target'] == terminal['version']
         and step['target_tree_sha256'] == terminal['managed_tree_sha256']
         and step['package_sha256'] == a['jx']['sha256'] and r['final_version'] == terminal['version']
         and r['final_tree_sha256'] == terminal['managed_tree_sha256']
         and step['protocol'] == 'v3' and step['tables_restored'] == 28 and step['automatic_guarded_owner_backup'] is True
         and all(step[k] is True for k in ('independent_restore','same_installation','protected_files_unchanged','non_audit_tables_preserved','restart_before_commit','pending_cleared','committed')), 'PUBLIC_HISTORICAL_TERMINAL_RECEIPT')
    historical.append({'origin':prev,'target':terminal,'sha256':a['jx']['sha256'],'file':a['jx']['file'],
                       'prior_receiver_only':True,'pre_upload_independent_backup_restore_required':False,
                       'guarded_backup_restore_required':True})
    catfiles = checked_entries(raws['guarded_catalog'], 'guarded-origin-catalog')
    rawcat = catfiles['origins.json']
    need(H(rawcat) == a['guarded_catalog']['catalog_sha256'], 'PUBLIC_ORIGIN_CATALOG_PIN')
    cat = json.loads(rawcat)
    need(cat['production_authorized'] is False and cat['synthetic_only'] is False, 'PUBLIC_ORIGIN_CATALOG_SCOPE')
    matches = [row for row in cat['entries'] if row['identity'] == lock['guarded_intermediate']]
    need(len(matches) == 1, 'PUBLIC_EXACT_JW_ORIGIN_REQUIRED')
    row = matches[0]
    members = [row] + row['evidence']
    names = [e['file'] for e in members]
    need(len(names) == len(set(names)) == 3 and all(Path(n).name == n and n not in ('.','..') for n in names), 'PUBLIC_ORIGIN_MEMBER_SET')
    for e in members:
        need(H(catfiles[e['file']]) == e['sha256'], 'PUBLIC_ORIGIN_MEMBER_PIN')
    # Preserve the selected original row and original receipts byte-for-byte.
    # This derived selection is not the original two-origin catalog.
    derived = J({'entries':[row],'production_authorized':False,'synthetic_only':False})
    need(not out.exists(), 'REFUSE_OVERWRITE')
    with tempfile.TemporaryDirectory(dir=out.parent) as td:
        staged = Path(td)/'public-inputs'
        staged.mkdir()
        (staged/'origins.json').write_bytes(derived)
        for e in members:
            (staged/e['file']).write_bytes(catfiles[e['file']])
        prefix = staged/'prefix'
        prefix.mkdir()
        for key in ('jt','jw'):
            (prefix/a[key]['file']).write_bytes(raws[key])
        proof = dict(scope='EXACT_ORIGINAL_INPUTS_AND_DERIVED_JW_CATALOG_ONLY', production_authorized=False,
                     initial_origin=jo, guarded_intermediate=lock['guarded_intermediate'],
                     catalog_archive_sha256=a['guarded_catalog']['sha256'], original_catalog_sha256=H(rawcat),
                     derived_catalog_sha256=H(derived), selected_origin=row['identity'],
                     original_receiver_receipt_sha256=a['receiver_receipt']['sha256'], prior_receiver_steps=historical,
                     active_prefix=historical[:2], historical_terminal_step=historical[2],
                     sender_network_acceptance='NOT_RUN', target_transition_qualification='NOT_RUN',
                     external_verified_backup_before_legacy_upload=True)
        (staged/'sequence-input-receipt.json').write_bytes(J(proof))
        staged.rename(out)
    return proof
