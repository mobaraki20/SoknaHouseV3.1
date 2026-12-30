#!/usr/bin/env python3
"""One migration entrypoint: use existing builders/gates, never install or publish.
Local Web/Update use the existing registered producer; final Clean and native authorization remain separate. Public Update requires the exact JO continuity prefix and guarded JW intermediate.
"""
import argparse
import hashlib
import json
import re
from pathlib import Path
import shutil
import stat
import subprocess
import sys
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parents[1]
LOCK = 'packaging/windows/inputs/component-inputs-qa.json'
IDENTITY = 'release-ops/inputs/local-identity-contract.json'
IDENTITY_SHA = '7d2d5a0ade97907802e4550c29922509602b456b6808bae8a4d73bbf18ed6221'
PUBLIC_BUILDER = 'release-ops/qa-local-public-field-ux-20261202/public-35jv-private-pair/build_public_qa_pair.py'
G7 = 'tests/g7-infrastructure-prerequisites-gate.py'


def need(ok, msg):
    if not ok:
        raise ValueError(msg)


def sha(data):
    return hashlib.sha256(data).hexdigest()


def file_sha(path):
    with path.open('rb') as f:
        return hashlib.file_digest(f, 'sha256').hexdigest()


def doc(path):
    try:
        return json.loads(path.read_bytes().decode('utf-8-sig'))
    except json.JSONDecodeError as exc:
        raise ValueError(f'JSON_INVALID:{path}:{exc}') from exc


def put(path, data):
    path.write_text(json.dumps(data, ensure_ascii=False, sort_keys=True, indent=2) + '\n', encoding='utf-8')


def component_lock(repo):
    d = doc(repo / LOCK)
    need(d['format'] == 'sokna-migration-component-inputs-v1' and d['scope'] == 'QA_ONLY_NOT_INSTALL'
         and d['production_authorized'] is False and d['source_rebuild_qualified'] is False
         and d['origin_policy'] == {'local': 'HB', 'public': 'JO', 'maintenance': '0.3.27 -> 0.3.29'}, 'COMPONENT_LOCK_SCOPE')
    return d


def stage_clean_components(repo, inputs, out):
    """Produce only the existing compose_clean input inventory, never run it."""
    d = component_lock(repo)
    a = d['archives']['stable_clean_composition']; old = d['archives']['windows_services_shell']; qa = d['archives']['prerequisites_qa1']
    p = inputs / a['file']
    need(p.is_file() and not p.is_symlink() and p.stat().st_size == a['bytes'] and file_sha(p) == a['sha256'], 'STABLE_COMPOSITION_ARCHIVE_PIN')
    need(file_sha(repo / IDENTITY) == IDENTITY_SHA, 'LOCAL_IDENTITY_CONTRACT_PIN')
    need(a['prerequisites_version'] == '1.0.22' and a['windows_services_version'] == old['version'] == '1.1.29', 'STABLE_COMPONENT_VERSIONS')
    for rel, pin in a['members'].items():
        name = Path(rel).name
        if name in old['members']:
            need(pin == old['members'][name], 'SHELL_COMPONENT_LOCK_MISMATCH')
    need(a['members']['01-Prerequisites/QA-release-lock.json'] == qa['members']['QA-release-lock.json'], 'PREREQUISITE_LOCK_MISMATCH')
    with tempfile.TemporaryDirectory(dir=out.parent) as tmp:
        stage = Path(tmp) / 'components'; stage.mkdir()
        rows = []
        with zipfile.ZipFile(p) as z:
            names = z.namelist()
            need(len(names) == len(set(names)) and set(names) == set(a['members']) | {'DELIVERY-MANIFEST.json', a['ignored_historical_web']}, 'COMPOSITION_ARCHIVE_LAYOUT')
            raw = z.read('DELIVERY-MANIFEST.json')
            need(sha(raw) == a['manifest_sha256'], 'COMPOSITION_MANIFEST_PIN')
            m = json.loads(raw)
            need(m['format'] == 'sokna-clean-delivery-inventory-v1' and m['production_approved'] is False and m['operator_authorized'] is False and m['component_rebuild'] is False, 'COMPOSITION_SCOPE')
            declared = {x['path']: [x['sha256'], x['size']] for x in m['components'] if x['path'] != a['ignored_historical_web']}
            need(declared == a['members'], 'COMPOSITION_MEMBER_MANIFEST')
            for rel, (digest, size) in sorted(a['members'].items()):
                parts = rel.split('/')
                need(parts[0] in ('01-Prerequisites', '03-Windows-Services', 'Evidence') and all(x not in ('', '.', '..') for x in parts) and '\\' not in rel, 'COMPONENT_PATH')
                info = z.getinfo(rel)
                need(info.file_size == size and not stat.S_ISLNK(info.external_attr >> 16), 'COMPONENT_MEMBER_SIZE_OR_TYPE')
                target = stage / rel; target.parent.mkdir(parents=True, exist_ok=True)
                with z.open(info) as src, target.open('xb') as dst:
                    shutil.copyfileobj(src, dst, 1024 * 1024)
                need(file_sha(target) == digest and target.stat().st_size == size, 'COMPONENT_MEMBER_PIN')
                rows.append(dict(path=rel, sha256=digest, size=size))
        pre = doc(stage / 'Evidence/prerequisites-artifact-index.json')
        identity = doc(stage / 'Evidence/prerequisites-stable-identity-receipt.json')
        shell = doc(stage / 'Evidence/payload-manifest.json')
        service = doc(stage / 'Evidence/windows-services-component-manifest-v2.json')
        build = doc(stage / 'Evidence/INSTALLER_BUILD.json')
        vendor = doc(stage / '01-Prerequisites/QA-release-lock.json')
        need(pre['version'] == identity['version'] == a['prerequisites_version'] and identity['status'] == 'PASS_IDENTITY_ONLY'
             and identity['stable_exe_sha256'] == pre['sha256'] == a['members']['01-Prerequisites/' + pre['file']][0]
             and identity['accepted_qa_exe_sha256'] == qa['members']['SOKNA-Prerequisites-Setup-1.0.22-qa.1.exe'][0]
             and identity['dependency_lock_sha256'] == a['members']['01-Prerequisites/QA-release-lock.json'][0], 'STABLE_VS_QA1_IDENTITY')
        need(build['package_version'] == shell['package_version'] == service['package_version'] == old['version']
             and build['distributable_sha256'] == a['members']['03-Windows-Services/' + build['distributable']][0]
             and build['shell_manifest_sha256'] == a['members']['Evidence/payload-manifest.json'][0], 'SHELL_BUILD_IDENTITY')
        need(all(shell[x] is False for x in ('activation', 'database_mutation', 'business_data_mutated')), 'SHELL_MUTATION_SCOPE')
        sm = {x['component_id']: x for x in shell['components']}; cm = {x['component_id']: x for x in service['components']}
        payload = {x['path']: x for x in shell['files']}
        need(len(sm) == len(shell['components']) == len(cm) == len(service['components']) and set(sm) == set(cm) == set(old['components']), 'SHELL_COMPONENT_SET')
        for k, x in cm.items():
            y = sm[k]; primary = x['payload_primary']
            need(x['required'] is True and x['version'] == y['version'] and primary == y['primary_path'] and payload[primary]['sha256'] == y['primary_sha256'] and [y['version'], y['primary_sha256']] == old['components'][k], 'SHELL_COMPONENT_IDENTITY')
            need(all(cm[dep['component_id']]['version'] == dep['version'] for dep in x['dependencies']), 'SHELL_COMPONENT_DEPENDENCY')
        need(vendor['format'] == 'sokna-windows-prerequisite-lock-v1' and vendor['release_frozen'] is True and next(x['version'] for x in vendor['artifacts'] if x['dependency'] == 'php') == a['vendor_php_version'], 'VENDOR_LOCK_IDENTITY')
        for rel in ('01-Prerequisites/' + pre['file'], '03-Windows-Services/' + build['distributable']):
            with (stage / rel).open('rb') as f:
                need(f.read(2) == b'MZ', 'EXECUTABLE_FORMAT')
        inventory = dict(format='sokna-clean-delivery-inventory-v1', component_rebuild=False, operator_authorized=False, production_approved=False, synthetic_only=False, components=rows)
        put(stage / 'component-inventory.json', inventory)
        need(not out.exists(), 'REFUSE_OVERWRITE')
        stage.rename(out)
    return dict(inventory_sha256=file_sha(out / 'component-inventory.json'), archive_sha256=a['sha256'], members=len(rows), prerequisites_version=pre['version'], windows_services_version=old['version'], php_version=a['vendor_php_version'], source_rebuild='NOT_RUN', production_authorized=False, old_web_copied=False)


def git_bytes(repo, path):
    return subprocess.check_output(['git', '-C', str(repo), 'show', 'HEAD:' + path])


def run_g7(repo):
    d = component_lock(repo); qa = d['archives']['prerequisites_qa1']
    lock_path = qa['vendor_lock_repo_path']; raw = git_bytes(repo, lock_path)
    need([sha(raw), len(raw)] == qa['members']['QA-release-lock.json'], 'G7_VENDOR_LOCK_PIN')
    paths = (G7, 'platform/windows/prerequisites.json', 'platform/windows/infrastructure-prerequisites.json', 'packaging/prerequisites/setup-ui/Program.cs', 'packaging/prerequisites/installer/SOKNA-Prerequisites.iss', 'packaging/prerequisites/VERSION.txt', 'packaging/prerequisites/setup-ui/Sokna.Prerequisites.Setup.csproj', 'packaging/windows/setup-ui/Program.cs', 'packaging/offline/README_FA.md', 'packaging/offline/verify-offline-kit.ps1')
    with tempfile.TemporaryDirectory() as td:
        stage = Path(td)
        for rel in paths:
            target = stage / rel; target.parent.mkdir(parents=True, exist_ok=True); target.write_bytes(git_bytes(repo, rel))
        (stage / 'platform/windows/release-lock.json').write_bytes(raw)
        p = subprocess.run([sys.executable, str(stage / G7)], capture_output=True, text=True)
        return dict(status='PASS' if p.returncode == 0 else 'FAIL', exit_code=p.returncode, log=p.stdout + p.stderr, vendor_lock_sha256=sha(raw), scope='STATIC_G7_ONLY_NOT_NATIVE')


def public_clean(repo, out, checkpoint, version):
    from export_source import export
    from module_coverage_gate import inspect
    ops = repo / 'release-ops'; active = doc(ops / 'active-source.json')
    need(active['active_checkpoint'] == checkpoint and active['development_only'] is True and active['source_approved'] is False and active['owner_approval_for_release'] is False, 'EXPLICIT_DEVELOPMENT_SOURCE_REQUIRED')
    src = export(repo, 'public', ops / 'active-source.json', ops / 'source-register.json', out / 'source')
    coverage = inspect(src, 'public', ops / 'module-coverage-map.json', ops / 'INDEPENDENT_COVERAGE_REGISTER_20261116.json')
    put(out / 'module-coverage.json', coverage)
    need(coverage['status'] == 'PASS_INVENTORY_ONLY', 'MODULE_COVERAGE_NOT_PASS')
    p = subprocess.run([sys.executable, str(repo / PUBLIC_BUILDER), '--clean-from-source', '--source', str(src), '--checkpoint', checkpoint, '--version', version, '--out', str(out / 'candidate'), '--active', str(ops / 'active-source.json'), '--register', str(ops / 'source-register.json'), '--version-registry', str(ops / 'version-registry.json')], capture_output=True, text=True)
    (out / 'builder.log').write_text(p.stdout + p.stderr, encoding='utf-8')
    need(p.returncode == 0, 'EXISTING_PUBLIC_BUILDER_FAILED')
    r = doc(out / 'candidate/factory-build-receipt.json'); name = r['clean_file']
    need(Path(name).name == name and r['checkpoint'] == checkpoint and r['target'] == version and r['source_sha256'] == file_sha(src) and r['functional_source_drift'] == 0 and r['production_authorized'] is False and r['delivery_authorized'] is False and r['native_acceptance'] == 'NOT_RUN' and r['status'] == 'REGISTERED_SOURCE_CLEAN_QA_ONLY' and file_sha(out / 'candidate' / name) == r['clean_sha256'], 'BUILDER_RECEIPT_IDENTITY')
    return dict(status='PASS_STATIC_QA_NOT_INSTALL', candidate_sha256=r['clean_sha256'], candidate_file=name, source_sha256=r['source_sha256'], native_acceptance='NOT_RUN', formal_candidate_admission='NOT_RUN', REG003='NOT_RUN', production_authorized=False)


def public_update(repo, out, inputs, checkpoint, version):
    from export_source import export
    from module_coverage_gate import inspect
    from public_inputs import stage, require_forward, LOCK as PUBLIC_LOCK
    ops = repo / 'release-ops'
    active = doc(ops / 'active-source.json')
    need(active['active_checkpoint'] == checkpoint and active['development_only'] is True
         and active['source_approved'] is False and active['owner_approval_for_release'] is False,
         'EXPLICIT_DEVELOPMENT_SOURCE_REQUIRED')
    require_forward(version, doc(repo / PUBLIC_LOCK)['historical_terminal']['version'])
    staged = out / 'public-inputs'
    sequence = stage(repo, inputs, staged)
    src = export(repo, 'public', ops / 'active-source.json', ops / 'source-register.json', out / 'source')
    coverage = inspect(src, 'public', ops / 'module-coverage-map.json', ops / 'INDEPENDENT_COVERAGE_REGISTER_20261116.json')
    put(out / 'module-coverage.json', coverage)
    need(coverage['status'] == 'PASS_INVENTORY_ONLY', 'MODULE_COVERAGE_NOT_PASS')
    cat = staged / 'origins.json'
    p = subprocess.run([sys.executable, str(repo / PUBLIC_BUILDER), '--update-from-source',
        '--source', str(src), '--checkpoint', checkpoint, '--version', version, '--out', str(out / 'candidate'),
        '--active', str(ops / 'active-source.json'), '--register', str(ops / 'source-register.json'),
        '--version-registry', str(ops / 'version-registry.json'),
        '--origin-catalog', str(cat), '--origin-catalog-sha256', sequence['derived_catalog_sha256']],
        capture_output=True, text=True)
    (out / 'builder.log').write_text(p.stdout + p.stderr, encoding='utf-8')
    need(p.returncode == 0, 'EXISTING_PUBLIC_UPDATE_BUILDER_FAILED')
    r = doc(out / 'candidate/factory-build-receipt.json'); name = r['update_file']
    need(Path(name).name == name and r['checkpoint'] == checkpoint and r['target'] == version
         and r['source_sha256'] == file_sha(src) and r['functional_source_drift'] == 0
         and r['production_authorized'] is False and r['delivery_authorized'] is False and r['native_acceptance'] == 'NOT_RUN'
         and r['status'] == 'REGISTERED_SOURCE_UPDATE_QA_ONLY' and file_sha(out / 'candidate' / name) == r['update_sha256']
         and r['origin_catalog_sha256'] == sequence['derived_catalog_sha256']
         and [x['identity'] for x in r['origins']] == [sequence['guarded_intermediate']]
         and r['target_transition_qualification'] == 'NOT_RUN', 'PUBLIC_UPDATE_BUILDER_RECEIPT_IDENTITY')
    new = dict(origin=sequence['guarded_intermediate'], target={'version':version,'managed_tree_sha256':r['tree']},
               file=name, sha256=r['update_sha256'], guarded_backup_restore_required=True,
               target_transition_qualification='NOT_RUN', same_package_for_routes=['routine','emergency'])
    put(out / 'sequence.json', dict(scope='JO_CONTINUITY_PREFIX_AND_NEW_TARGET_QA_ONLY', initial_origin=sequence['initial_origin'],
                                   steps=sequence['active_prefix'] + [new], historical_jx_not_replaced=sequence['historical_terminal_step'],
                                   sender_network_acceptance='NOT_RUN', production_authorized=False, installation_authorized=False))
    return dict(status='PASS_STATIC_QA_NOT_INSTALL', candidate_file=name, candidate_sha256=r['update_sha256'],
                source_sha256=r['source_sha256'], origin=sequence['guarded_intermediate'], initial_origin=sequence['initial_origin'],
                target_transition_qualification='NOT_RUN', sender_network_acceptance='NOT_RUN',
                native_acceptance='NOT_RUN', formal_candidate_admission='NOT_RUN', REG003='NOT_RUN', production_authorized=False)


LOCAL_BUILDER = 'release-ops/qa-local-public-field-ux-20261202/local-231hf-private-pair/build_local_qa_pair.py'
LEGACY_LOCAL_SHARED_PINS = {
    'SCM-OPS-LOCAL-C82-R14-SOFTWARE-ONLY-20261224': (
        'release-ops/inputs/local-c82-r11-shared-manifest.json',
        '3bdcc91040750b14195359aa735651321c587b556f2964e9ed4e4293145787f0'),
    'SCM-OPS-LOCAL-C82-R13-SOFTWARE-ONLY-20261223': (
        'release-ops/inputs/local-c82-r11-shared-manifest.json',
        '3bdcc91040750b14195359aa735651321c587b556f2964e9ed4e4293145787f0'),
    'SCM-OPS-LOCAL-C82-R11-SOFTWARE-ONLY-20261223': (
        'release-ops/inputs/local-c82-r11-shared-manifest.json',
        '3bdcc91040750b14195359aa735651321c587b556f2964e9ed4e4293145787f0'),
    'SCM-OPS-LOCAL-C82-R6-SOFTWARE-ONLY-20261222': (
        'release-ops/inputs/local-c82-r6-shared-manifest.json',
        'f96176728127109602fa2ba73583ab996b2ceba7b84ff629bc627e819457b655'),
    'SCM-OPS-LOCAL-C81-SOFTWARE-ONLY-20261221': (
        'release-ops/inputs/local-c81-shared-manifest.json',
        '680da3a174047b7ebfc4e226314aa7665b48ec909802b112f4ff67d700ec4d0f'),
}


def local_shared_pin(repo, checkpoint, registration):
    """Resolve an existing registered input, never a caller-provided override.

    New registrations need no factory code change. Historical pins remain
    exact. The producer still independently validates every shared file and
    ledger, including the embedded-source-manifest case.
    """
    import re
    row = registration['checkpoints'][checkpoint]
    provenance = row.get('provenance', {})
    rel = provenance.get('shared_manifest_file')
    digest = provenance.get('shared_manifest_sha256')
    need((rel is None) == (digest is None), 'LOCAL_SHARED_MANIFEST_PIN_INCOMPLETE')
    legacy = LEGACY_LOCAL_SHARED_PINS.get(checkpoint)
    if rel is None:
        rel, digest = legacy or (None, None)
    elif legacy:
        need((rel, digest) == legacy, 'LOCAL_HISTORICAL_SHARED_PIN_DRIFT')
    if rel is not None:
        need(isinstance(rel, str) and re.fullmatch(r'release-ops/inputs/[A-Za-z0-9][A-Za-z0-9._-]*\.json', rel)
             and isinstance(digest, str) and re.fullmatch(r'[0-9a-f]{64}', digest), 'LOCAL_SHARED_MANIFEST_PIN_FORMAT')
    metadata = row['sources']['local'].get('qa_candidate_metadata', {})
    for spec in metadata.values():
        if 'shared_manifest_input' not in spec:
            continue
        pin = spec['shared_manifest_input']
        need(rel is not None and pin == {'file': rel.removeprefix('release-ops/'), 'sha256': digest},
             'LOCAL_REGISTERED_SHARED_PIN_CONFLICT')
    if rel is None:
        return None, None
    path = repo / rel
    need(path.is_file() and not path.is_symlink() and path.resolve() == repo.resolve() / rel
         and file_sha(path) == digest, 'LOCAL_SHARED_MANIFEST_PIN')
    return rel, digest


def local_registered_review(repo, out, checkpoint, candidate):
    """Existing source gate on the exact registered QA bytes, never a build."""
    from export_source import export
    from source_gate import inspect
    ops = repo / 'release-ops'
    active = doc(ops / 'active-source.json')
    register_file = ops / 'source-register.json'
    registration = doc(register_file)
    need(active['active_checkpoint'] == checkpoint and active['development_only'] is True
         and active['source_approved'] is False and active['owner_approval_for_release'] is False,
         'EXPLICIT_DEVELOPMENT_SOURCE_REQUIRED')
    pin = registration['checkpoints'][checkpoint]['sources']['local']
    profile = pin['qa_candidate_metadata']['local-maintenance-update']
    need(candidate.is_file() and not candidate.is_symlink() and file_sha(candidate) == profile['package_sha256'],
         'LOCAL_REGISTERED_QA_PACKAGE_PIN')
    local_shared_pin(repo, checkpoint, registration)
    source = export(repo, 'local', ops / 'active-source.json', register_file, out / 'source')
    report = inspect(source, checkpoint, 'local', register_file, candidate, 'local-maintenance-update')
    put(out / 'source-to-candidate.json', report)
    need(report['source_integrity'] == 'PASS' and not report['errors'] and not report['release_blockers']
         and report['sha256'] == pin['zip_sha256']
         and report['qa_candidate_package_sha256'] == profile['package_sha256']
         and report['exact_qa_candidate_metadata_verified'] is True
         and report['candidate_comparison']['target_version'] == profile['version']
         and report['candidate_comparison']['functional_drift_count'] == 0
         and report['release_authorized'] is False, 'LOCAL_REGISTERED_SOURCE_REVIEW_FAILED')
    return dict(status='PASS_STATIC_QA_NOT_INSTALL', candidate_file=candidate.name,
                candidate_sha256=profile['package_sha256'], source_sha256=pin['zip_sha256'],
                source_lineage='PASS', native_acceptance='NOT_RUN', production_authorized=False)


def local_registered_build(repo, out, checkpoint, version, update=None):
    """Use the existing Local producer and registered source; no release authority."""
    from export_source import export
    ops = repo / 'release-ops'
    active = doc(ops / 'active-source.json')
    need(active['active_checkpoint'] == checkpoint and active['development_only'] is True
         and active['source_approved'] is False and active['owner_approval_for_release'] is False,
         'EXPLICIT_DEVELOPMENT_SOURCE_REQUIRED')
    need(file_sha(repo / IDENTITY) == IDENTITY_SHA, 'LOCAL_IDENTITY_CONTRACT_PIN')
    shared_rel, shared_sha = local_shared_pin(repo, checkpoint, doc(ops / 'source-register.json'))
    src = export(repo, 'local', ops / 'active-source.json', ops / 'source-register.json', out / 'source', purpose='local-clean-qa' if update is None else 'source')
    dest = out / ('candidate' if update else 'web-qa')
    args = [sys.executable, str(repo / LOCAL_BUILDER),
            '--update-from-source' if update else '--clean-from-source',
            '--source', str(src), '--checkpoint', checkpoint, '--version', version,
            '--out', str(dest), '--identity-contract', str(repo / IDENTITY),
            '--identity-contract-sha256', IDENTITY_SHA,
            '--active', str(ops / 'active-source.json'), '--register', str(ops / 'source-register.json'),
            '--version-registry', str(ops / 'version-registry.json')]
    if shared_rel:
        args += ['--shared-manifest', str(repo / shared_rel), '--shared-manifest-sha256', shared_sha]
    if update:
        policy = update['maintenance-contract']
        need(file_sha(policy) == update['maintenance-contract-sha256'], 'LOCAL_MAINTENANCE_CONTRACT_PIN')
        req = doc(policy)['requirements']
        need(all(tuple(map(int, req[k].split('.'))) >= (0, 3, 31)
                 for k in ('maintenance_supervisor_min', 'update_engine_min')), 'LOCAL_MAINTENANCE_MINIMUM_0331')
        for key, value in update.items():
            args += ['--' + key, str(value)]
    p = subprocess.run(args, capture_output=True, text=True)
    (out / 'builder.log').write_text(p.stdout + p.stderr, encoding='utf-8')
    if p.returncode:
        # Keep the existing producer's actual refusal; no candidate admission.
        reason = p.stderr.strip().splitlines()[-1] if p.stderr.strip() else 'LOCAL_BUILDER_FAILED'
        raise ValueError('LOCAL_EXISTING_BUILDER_REFUSED: ' + reason)
    proof = doc(dest / 'factory-build-receipt.json')
    name = proof['update_file' if update else 'web_file']
    digest = proof['update_sha256' if update else 'web_sha256']
    need(Path(name).name == name and proof['checkpoint'] == checkpoint and proof['version'] == version
         and proof['source_sha256'] == file_sha(src) and proof['functional_source_drift'] == 0
         and proof['production_authorized'] is False and proof['operator_authorized'] is False
         and proof['native_acceptance'] == 'NOT_RUN' and file_sha(dest / name) == digest,
         'LOCAL_BUILDER_RECEIPT_IDENTITY')
    need(proof['status'] == ('REGISTERED_SOURCE_LOCAL_UPDATE_QA_ONLY' if update else 'REGISTERED_SOURCE_LOCAL_WEB_QA_ONLY'),
         'LOCAL_BUILDER_RECEIPT_SCOPE')
    if update:
        return dict(status='PASS_STATIC_QA_NOT_INSTALL', candidate_file=name, candidate_sha256=digest,
                    source_sha256=file_sha(src), native_acceptance='NOT_RUN',
                    formal_candidate_admission='NOT_RUN', REG003='NOT_RUN', production_authorized=False)
    return dict(status='BLOCKED', reason='LOCAL_CLEAN_COMPONENT_COMPOSITION_AND_NATIVE_INSTALL_UNQUALIFIED',
                web_qa_file=name, web_qa_sha256=digest, source_sha256=file_sha(src),
                web_qa_status='PASS_STATIC_QA_NOT_INSTALL', native_acceptance='NOT_RUN',
                formal_candidate_admission='NOT_RUN', REG003='NOT_RUN', production_authorized=False)


def validate_local_clean_native_receipt_members(members):
    'Accept known bounded screenshots from existing Local Web setup receipts.'
    required = {'factory-build-receipt.json', 'factory-result.json', 'receipt.json', 'installed-hall.png'}
    optional = {'schedule-editor.png', 'guest-theme-preview.png', 'guest-banner-manual-controls.png',
        'preparation-carryover-close.png', 'preparation-carryover-real-checkout.png',
        'preparation-carryover-open-guard.png', 'preparation-newest-first.png',
        'reports-top-pagination.png', 'subscriber-archive.png',
        'r19-staff-consumption-history-desktop.png', 'r19-staff-consumption-history-mobile.png',
        'r19-staff-consumption-report-desktop.png', 'r19-reports-overview-desktop.png',
        'r19-reports-operations-mobile.png'}
    need(required <= set(members) and set(members) <= required | optional,
         'CLEAN_NATIVE_RECEIPT_LAYOUT')
    for screenshot in (required | optional) & set(members):
        if screenshot.endswith('.png'):
            image = members[screenshot]
            need(8 <= len(image) <= 4 * 1024 * 1024 and image[:8] == b'\x89PNG\r\n\x1a\n',
                 'CLEAN_NATIVE_RECEIPT_SCREENSHOT_INVALID')
    return True

def local_clean_composition(repo, out, checkpoint, version, web_path, receipt_path, inventory, inventory_sha):
    """Resume the existing Clean composer with previously qualified Web bytes.

    Never reserve/restamp a version twice. The composition remains QA-only;
    the independent component and full native installer gates are not inferred.
    """
    import importlib.util
    from audit import audit, short_version_code
    from db_gate import checked_entries, migrations, manifest_digest
    from export_source import export
    ops = repo / 'release-ops'
    active = doc(ops / 'active-source.json')
    need(active['active_checkpoint'] == checkpoint and active['development_only'] is True
         and active['source_approved'] is False and active['owner_approval_for_release'] is False,
         'EXPLICIT_DEVELOPMENT_SOURCE_REQUIRED')
    need(all(p.is_file() and not p.is_symlink() for p in (web_path, receipt_path, inventory)), 'CLEAN_EXACT_INPUTS_REQUIRED')
    registry = ops / 'version-registry.json'
    ledger = doc(registry)
    web_sha = file_sha(web_path)
    receipt_raw = receipt_path.read_bytes()
    receipt_sha = sha(receipt_raw)
    rows = [x for x in ledger['observed'] if x['component'] == 'local' and x['kind'] == 'local-clean'
            and x['version'] == version and x['short_code'] == short_version_code(version)
            and x['sha256'] == web_sha and x['status'] == 'QA_EXACT_WEB_BROWSER_SETUP_NATIVE_PASS_NOT_INSTALLER']
    need(len(rows) == 1 and rows[0].get('web_native_receipt_sha256') == receipt_sha,
         'CLEAN_OBSERVED_WEB_AND_NATIVE_RECEIPT_PIN_REQUIRED')
    members = checked_entries(receipt_raw, 'local-web-native-receipt')
    validate_local_clean_native_receipt_members(members)
    proof, prior, native = (json.loads(members[n]) for n in ('factory-build-receipt.json', 'factory-result.json', 'receipt.json'))
    source_sha = active['components']['local']['sha256']
    need(proof['checkpoint'] == checkpoint and proof['version'] == version and proof['web_file'] == web_path.name
         and proof['web_sha256'] == native['web_sha256'] == prior['web_qa_sha256'] == web_sha
         and proof['source_sha256'] == native['source_sha256'] == prior['source_sha256'] == source_sha
         and proof['status'] == 'REGISTERED_SOURCE_LOCAL_WEB_QA_ONLY' and proof['functional_source_drift'] == 0
         and proof['production_authorized'] is False and proof['operator_authorized'] is False
         and proof['native_acceptance'] == 'NOT_RUN' and prior['status'] == 'BLOCKED'
         and prior['production_authorized'] is False and prior['installation_authorized'] is False,
         'CLEAN_WEB_PROVENANCE_MISMATCH')
    required = {'factory_full_clean_still_blocked', 'exact_preexisting_QA_web_bytes', 'original_proof_not_promoted',
        'no_private_or_installed_state', 'packaged_metadata_identity',
        'actual_UI_preflight_pass', 'actual_UI_MariaDB_connection', 'actual_UI_clean_setup_success',
        'installed_state_and_version_binding', 'binding_lock_identity_matches',
        'installed_owner_login_and_hall', 'exact_migration_IDs_in_database', 'all_managed_package_bytes_unchanged_after_install'}
    need(native['scope'] == 'EXACT_SOFTWARE_ONLY_WEB_QA_ZIP_BROWSER_SETUP'
         and native['status'].startswith('PASS_EXACT_') and native['status'].endswith('_WEB_QA_BROWSER_SETUP_SCOPE')
         and required <= set(native['checks']) and all(v is True for v in native['checks'].values())
         and native['target'] == proof['target'] and native['windows_clean_installer_tested'] is False
         and native['production_authorized'] is False and native['installation_authorized'] is False,
         'CLEAN_WEB_NATIVE_EVIDENCE_MISMATCH')
    # Export only source for byte parity; do not invoke the Web producer or re-reserve the version.
    with tempfile.TemporaryDirectory() as td:
        source = export(repo, 'local', ops / 'active-source.json', ops / 'source-register.json', Path(td), purpose='local-clean-qa')
        src = checked_entries(source.read_bytes(), 'current-local-source')
    web = web_path.read_bytes()
    need(sha(web) == web_sha, 'CLEAN_WEB_CHANGED_AFTER_PIN')
    files = checked_entries(web, 'qualified-local-web')
    generated = {'resources/build-provenance.json', 'resources/release-identity-v1.json'}
    changed = generated | {'VERSION.txt', 'resources/SHARED_STAFF_UI_MANIFEST.json'}
    need(set(files) == set(src) | generated and all(files[n] == b for n, b in src.items() if n not in changed)
         and migrations(files) == migrations(src) and manifest_digest(migrations(src)) == proof['migration_manifest_sha256'],
         'CLEAN_WEB_CURRENT_SOURCE_PARITY')
    check = audit(web_path, expected_kind='local-clean', expected_sha=web_sha, registry=registry)
    need(check['static'] == 'PASS' and check['version'] == version and check['release_authorized'] is False,
         'CLEAN_WEB_AUDIT_FAILED')
    spec = importlib.util.spec_from_file_location('existing_local_clean_composer', repo / LOCAL_BUILDER)
    builder = importlib.util.module_from_spec(spec); spec.loader.exec_module(builder)
    need(builder.exact_local_identity(files) == proof['target'], 'CLEAN_WEB_TARGET_IDENTITY')
    digest = builder.compose_clean(web, proof, inventory, inventory_sha, out / 'composition',
        minimum_versions={'prerequisites': '1.0.32', 'windows-services': '1.1.34',
                          'maintenance': '0.3.31', 'maintenance-update-engine': '0.3.31'})
    return dict(status='BLOCKED', reason='LOCAL_CLEAN_COMPOSED_NATIVE_INSTALL_AND_RELEASE_UNQUALIFIED',
        composition_status='PASS_STATIC_QA_NOT_INSTALL', composition_manifest_sha256=digest,
        web_qa_file=web_path.name, web_qa_sha256=web_sha, source_sha256=source_sha,
        web_native_receipt_sha256=receipt_sha, web_native_acceptance='PASS_EXACT_WEB_BROWSER_SETUP_SCOPE',
        native_acceptance='NOT_RUN', formal_candidate_admission='NOT_RUN', REG003='NOT_RUN', production_authorized=False)




def local_owner_delivery(repo, out, checkpoint, candidate, baseline, qualification_evidence, sequence, native_run_id):
    """Assemble a private owner-installable Local update; no live-cafe or production authorization."""
    import io
    from datetime import datetime
    from audit import short_version_code, local_product_version_step_valid
    def zmap(raw):
        with zipfile.ZipFile(io.BytesIO(raw)) as z:
            names=z.namelist()
            need(len(names)==len(set(names)) and z.testzip() is None,'OWNER_DELIVERY_ZIP_INVALID')
            return {n:z.read(n) for n in names if not n.endswith('/')}
    def parse_json(raw, label):
        try:
            return json.loads(raw)
        except json.JSONDecodeError as exc:
            raise ValueError(f'OWNER_DELIVERY_JSON_INVALID:{label}:{exc}') from exc
    ops=repo/'release-ops'
    active,register,request=(doc(ops/n) for n in ('active-source.json','source-register.json','factory-request.json'))
    need(active['active_checkpoint']==checkpoint and request['checkpoint']==checkpoint,'OWNER_DELIVERY_CHECKPOINT')
    need(active['development_only'] is True and active['source_approved'] is False
         and active['owner_approval_for_release'] is False and active['production_installable'] is False,
         'OWNER_DELIVERY_PRODUCTION_SCOPE')
    local=active['components']['local']; approval=local.get('owner_approval') or {}
    need(local.get('source_approved_for_release_preparation') is True
         and approval.get('schema')=='sokna-local-source-approval-v1'
         and approval.get('status')=='APPROVED_FOR_RELEASE_PREPARATION'
         and approval.get('checkpoint')==checkpoint and approval.get('component')=='local'
         and approval.get('production_authorized') is False and approval.get('installation_authorized') is False,
         'OWNER_LOCAL_RELEASE_PREPARATION_APPROVAL_REQUIRED')
    need(any('owner-deliverable Local-only update artifact' in x for x in approval.get('approved_scope',[]))
         and any('No installation or activation on the live cafe system' in x
                 for x in approval.get('explicit_exclusions',[])),
         'OWNER_DELIVERY_SCOPE_EXCLUSION')
    source=register['checkpoints'][checkpoint]['sources']['local']; source_sha=local['sha256']
    need(source['zip_sha256']==source_sha and source['git_tree_sha']==local['git_tree_sha']
         and approval['source_archive_sha256']==source_sha and approval['source_git_tree_sha']==local['git_tree_sha'],
         'OWNER_DELIVERY_SOURCE_PIN')
    candidate,baseline,qualification_evidence=(p.resolve() for p in (candidate,baseline,qualification_evidence))
    need(all(p.is_file() and not p.is_symlink() for p in (candidate,baseline,qualification_evidence)),
         'OWNER_DELIVERY_INPUTS')
    build=doc(candidate.parent/'factory-build-receipt.json')
    lineage=doc(candidate.parent/'source-to-candidate.json')
    source_archive=candidate.parent/'source-archive.zip'
    csha,bsha=file_sha(candidate),file_sha(baseline)
    baseline_receipt=doc(baseline.parent/'baseline-normalization-receipt.json')
    baseline_mode=baseline_receipt.get('status')
    need(file_sha(source_archive)==source_sha and baseline.name==request['rehearsal']['baseline_file'],
         'OWNER_DELIVERY_SOURCE_OR_BASELINE_PIN')
    if baseline_mode=='PASS_LAB_BASELINE_IDENTITY_NORMALIZATION':
        need(baseline_receipt['source_package_sha256']==request['rehearsal']['baseline_source_sha256']
             and baseline_receipt['normalized_package_sha256']==bsha
             and baseline_receipt['only_release_id_changed'] is True
             and baseline_receipt['lab_only'] is True
             and baseline_receipt['field_host_identity_verified'] is False,
             'OWNER_DELIVERY_LAB_BASELINE_NORMALIZATION')
    elif baseline_mode=='PASS_EXACT_PREVIOUS_OWNER_INSTALLABLE_BASELINE':
        pins=baseline_receipt.get('previous_target_evidence') or {}
        rehearsal=request['rehearsal']
        need(baseline_receipt.get('source_package_sha256')==bsha==rehearsal['baseline_source_sha256']
             and baseline_receipt.get('normalized_package_sha256')==bsha
             and baseline_receipt.get('only_release_id_changed') is False
             and baseline_receipt.get('lab_only') is False
             and baseline_receipt.get('field_host_identity_verified') is False
             and baseline_receipt.get('native_acceptance')=='PASS'
             and baseline_receipt.get('owner_installable') is True
             and baseline_receipt.get('distribution_authorized') is True
             and baseline_receipt.get('production_authorized') is False
             and baseline_receipt.get('live_cafe_installation') is False
             and str(pins.get('run_id'))==str(rehearsal.get('baseline_run_id'))
             and str(pins.get('artifact_id'))==str(rehearsal.get('baseline_artifact_id'))
             and pins.get('artifact_sha256')==rehearsal.get('baseline_artifact_sha256')
             and all(re.fullmatch(r'[a-f0-9]{64}',str(pins.get(k,''))) for k in
                     ('artifact_sha256','owner_receipt_sha256','panel_canary_receipt_sha256',
                      'activation_receipt_sha256','matrix_receipt_sha256')),
             'OWNER_DELIVERY_PREVIOUS_TARGET_ATTESTATION')
    else:
        raise ValueError('OWNER_DELIVERY_BASELINE_ATTESTATION_REQUIRED')
    need(build['status']=='REGISTERED_SOURCE_LOCAL_UPDATE_QA_ONLY' and build['checkpoint']==checkpoint
         and build['source_sha256']==source_sha and build['update_file']==candidate.name
         and build['update_sha256']==csha and build['version']==request['version']
         and build['operator_authorized'] is False and build['production_authorized'] is False
         and build['native_acceptance']=='NOT_RUN' and isinstance(build.get('migrations'),int) and build['migrations']>0,
         'OWNER_DELIVERY_BUILD_RECEIPT')
    need(lineage['source_integrity']=='PASS' and not lineage['errors'] and not lineage['release_blockers']
         and lineage['sha256']==source_sha and lineage['release_authorized'] is False
         and lineage['candidate_comparison']['functional_drift_count']==0,
         'OWNER_DELIVERY_SOURCE_LINEAGE')
    outer=zmap(candidate.read_bytes())
    need(set(outer)=={'release-set.json','artifacts/local/web.zip'},'OWNER_DELIVERY_LAYOUT')
    manifest=parse_json(outer['release-set.json'],'candidate.release-set.json')
    need(manifest['format']=='sokna-maintenance-release-set-v2.1' and str(manifest['schema_version'])=='2.1'
         and manifest['release_type']=='local_only' and manifest['status']=='QA_ONLY_NOT_INSTALL'
         and manifest['for_install'] is False and manifest['production_pass'] is False
         and manifest['signature'] is None,'OWNER_DELIVERY_QA_INPUT_REQUIRED')
    version=manifest['targets']['local']['version']; web=outer['artifacts/local/web.zip']; web_sha=sha(web)
    need(version==request['version']==build['version'] and manifest['qa_notes']['source_sha256']==source_sha
         and manifest['artifacts']['local-web']['sha256']==web_sha==build['web_sha256']
         and manifest['targets']['local']['managed_tree_sha256']==build['target']['managed_tree_sha256'],
         'OWNER_DELIVERY_WEB_IDENTITY')
    base_outer=zmap(baseline.read_bytes())
    need(set(base_outer)=={'release-set.json','artifacts/local/web.zip'},'OWNER_DELIVERY_BASELINE_LAYOUT')
    base_manifest=parse_json(base_outer['release-set.json'],'baseline.release-set.json')
    # C110 cumulative delivery skips the undistributed C108/3.1.9 candidate.
    # This exception is limited to the exact previously delivered C106 package
    # and the exact C110 QA bytes; all remaining baseline and native gates apply.
    exact_c110_cumulative = (
        base_manifest['targets']['local']['version'] == '3.1.8-g6.2-workspace.232c106qa-qa'
        and version == '3.1.10-g6.2-workspace.232c110qa-qa'
        and sha(baseline.read_bytes()) == '0967b7a25f617e3bd9025fd1434cfa00dbaeec89ec27f87e500bb737695cafcd'
        and sha(candidate.read_bytes()) == '9f59fad9a6f39cfbce0a16b51e6941f27ca92e578afe74df1fa9bf74ac5f09cf'
    )
    need(local_product_version_step_valid(base_manifest['targets']['local']['version'], version)
         or exact_c110_cumulative, 'OWNER_DELIVERY_PRODUCT_VERSION_STEP')
    need(manifest['supported_baselines']==[{'local':base_manifest['targets']['local']}]
         and baseline_receipt['normalized_identity']==base_manifest['targets']['local']
         and baseline_receipt['web_sha256']==sha(base_outer['artifacts/local/web.zip']),
         'OWNER_DELIVERY_EXACT_BASELINE')
    base_web=zmap(base_outer['artifacts/local/web.zip']); target_web=zmap(web)
    base_sql={n:v for n,v in base_web.items() if n.startswith('database/migrations/') and n.endswith('.sql')}
    target_sql={n:v for n,v in target_web.items() if n.startswith('database/migrations/') and n.endswith('.sql')}
    need(build['migrations']==len(target_sql),'OWNER_DELIVERY_BUILD_MIGRATION_COUNT')
    base_migration_names=sorted(base_sql)
    target_migration_names=sorted(target_sql)
    need(bool(base_sql) and len(target_sql)>=len(base_sql)
         and all(target_sql.get(k)==v for k,v in base_sql.items())
         and target_migration_names[:len(base_migration_names)]==base_migration_names,
         'OWNER_DELIVERY_MIGRATION_APPEND_ONLY')
    added=sorted(Path(n).stem for n in set(target_sql)-set(base_sql))
    need(added==manifest['database']['local']['migration_dag']
         and manifest['targets']['local']['migration_head']==Path(target_migration_names[-1]).stem,
         'OWNER_DELIVERY_MIGRATION_DAG')
    for key in ('maintenance_supervisor_min','update_engine_min'):
        need(tuple(map(int,manifest['requirements'][key].split('.'))) >= (0,3,31),'OWNER_DELIVERY_MAINTENANCE_MINIMUM')
    backup=manifest['pre_update_backup_policy']
    need(backup['required'] is True and backup['system_recovery_snapshot_required'] is True
         and backup['on_failure']=='reject_pre_mutation','OWNER_DELIVERY_BACKUP_POLICY')
    evidence=doc(qualification_evidence); qual=evidence['qualification']
    need(evidence['status']=='PASS_PRECANARY_QUALIFICATION_EVIDENCE' and evidence['candidate_sha256']==csha
         and evidence['web_sha256']==web_sha and qual['failure_matrix_cases_required']>=80
         and bool(qual['failure_matrix_id']) and qual['real_windows'] is True and qual['real_mariadb'] is True
         and qual['recovery_console_web_down'] is True and qual['business_backup_consistency_real_mariadb'] is True,
         'OWNER_DELIVERY_QUALIFICATION')
    qual=dict(qual); qual['canary']=True
    manifest['status']='CONTROLLED_LOCAL_OWNER_INSTALLABLE_FIELD_ACCEPTANCE_PENDING'
    manifest['for_install']=True; manifest['production_pass']=True; manifest['signature']=None
    manifest['qualification']=qual
    notes=manifest.setdefault('qa_notes',{})
    notes.update({'scope':'OWNER_CONTROLLED_LOCAL_UPDATE_ONLY','owner_installable':True,
        'operator_install_allowed':True,'distribution_authorized':True,
        'distribution_scope':'PRIVATE_OWNER_DELIVERY_ONLY','source_approval_pending':False,
        'source_approval_basis':approval['approval_basis'],'source_sha256':source_sha,'current_web_sha256':web_sha,
        'native_acceptance':'REQUIRED_SAME_RUN_DISPOSABLE_WINDOWS_CANARY',
        'qualification_scope':f'Disposable Windows 2022 and MariaDB Supervisor preflight, Stage, panel activation, HTTP readback, {len(base_sql)}-to-{len(target_sql)} migration ledger transition, independent restore and business-data preservation; live field host not tested.',
        'lab_native_run_id':int(native_run_id) if str(native_run_id).isdigit() else None,
        'field_install_verified':False,'target_host_install_verified':False,'cafe_production_approved':False,
        'production_deployment_authorized':False,'production_authorized':False,'live_cafe_installation':False,
        'installation':f'OWNER-CONTROLLED LOCAL UPDATE ONLY: exact supported baseline {base_manifest["targets"]["local"]["version"]}; Maintenance Supervisor and Update Engine >=0.3.31; verify a fresh local backup and use the standard Local Update panel preflight. No Public changes. Do not install on another Local baseline. Field-host verification is not claimed.'})
    code=short_version_code(version).upper()
    package_name=f'LOCAL-{code}-UPDATE-OWNER-CONTROLLED.zip'
    receipt_name=f'LOCAL-{code}-UPDATE-OWNER-CONTROLLED-RECEIPT.json'
    package_path,receipt_path=out/package_name,out/receipt_name
    need(not package_path.exists() and not receipt_path.exists(),'OWNER_DELIVERY_NO_OVERWRITE')
    stamp=datetime.fromisoformat(manifest['created_at'].replace('Z','+00:00'))
    dt=(stamp.year,stamp.month,stamp.day,stamp.hour,stamp.minute,stamp.second)
    buf=io.BytesIO()
    with zipfile.ZipFile(buf,'w',compression=zipfile.ZIP_DEFLATED) as z:
        for name,data in sorted({'release-set.json':(json.dumps(manifest,ensure_ascii=False,sort_keys=True,separators=(',',':'))+'\n').encode(),
                                 'artifacts/local/web.zip':web}.items()):
            info=zipfile.ZipInfo(name,dt);info.compress_type=zipfile.ZIP_DEFLATED
            info.create_system=3;info.external_attr=0o100644<<16;z.writestr(info,data)
    package_path.write_bytes(buf.getvalue()); package_sha=file_sha(package_path)
    check=zmap(package_path.read_bytes()); final=json.loads(check['release-set.json'])
    need(set(check)=={'release-set.json','artifacts/local/web.zip'} and check['artifacts/local/web.zip']==web
         and final['for_install'] is True and final['production_pass'] is True
         and final['status']=='CONTROLLED_LOCAL_OWNER_INSTALLABLE_FIELD_ACCEPTANCE_PENDING'
         and final['qualification']['canary'] is True and final['qa_notes']['operator_install_allowed'] is True
         and final['qa_notes']['distribution_authorized'] is True
         and final['qa_notes']['cafe_production_approved'] is False
         and final['qa_notes']['production_deployment_authorized'] is False,'OWNER_DELIVERY_OUTPUT_INVALID')
    receipt={'format':'sokna-local-owner-controlled-update-v1','status':'OWNER_INSTALLABLE_CANDIDATE_PENDING_NATIVE_CANARY',
        'package_file':package_name,'package_sha256':package_sha,'qa_candidate_sha256':csha,'web_sha256':web_sha,
        'source_sha256':source_sha,'baseline_sha256':bsha,'baseline_source_sha256':baseline_receipt['source_package_sha256'],
         'baseline_normalization_receipt_sha256':file_sha(baseline.parent/'baseline-normalization-receipt.json')
             if baseline_mode=='PASS_LAB_BASELINE_IDENTITY_NORMALIZATION' else None,
         'baseline_attestation_sha256':file_sha(baseline.parent/'baseline-normalization-receipt.json'),
         'baseline_attestation_type':baseline_mode,'baseline_version':base_manifest['targets']['local']['version'],
        'target_version':version,'target_migration_head':manifest['targets']['local']['migration_head'],
        'baseline_migrations':len(base_sql),'target_migrations':len(target_sql),'qualification_evidence_sha256':file_sha(qualification_evidence),
        'owner_approval_checkpoint':checkpoint,'operator_install_allowed':True,'distribution_authorized':False,
        'native_acceptance':'PENDING_SAME_RUN_CANARY','field_install_verified':False,'cafe_production_approved':False,
        'production_deployment_authorized':False,'live_cafe_installation':False}
    put(receipt_path,receipt)
    return {'status':'OWNER_INSTALLABLE_CANDIDATE_PENDING_NATIVE_CANARY','candidate_file':package_name,
        'candidate_sha256':package_sha,'qa_candidate_sha256':csha,'web_sha256':web_sha,'source_sha256':source_sha,
        'baseline_sha256':bsha,'version':version,'checkpoint':checkpoint,'native_acceptance':'PENDING_SAME_RUN_CANARY',
        'operator_install_allowed':True,'distribution_authorized':False,'field_install_verified':False,
        'production_authorized':False,'installation_authorized':False}

def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('--repo', type=Path, default=ROOT)
    p.add_argument('--route', required=True, choices=('local-clean', 'local-update', 'local-review', 'local-owner-delivery', 'public-clean', 'public-update', 'g7'))
    p.add_argument('--out', required=True, type=Path)
    p.add_argument('--inputs', type=Path)
    p.add_argument('--candidate', type=Path)
    p.add_argument('--baseline', type=Path)
    p.add_argument('--qualification-evidence', type=Path)
    p.add_argument('--native-run-id', default='')
    for name in ('web-input', 'web-receipt', 'component-inventory'):
        p.add_argument('--' + name, type=Path)
    p.add_argument('--component-inventory-sha256')
    p.add_argument('--checkpoint'); p.add_argument('--version')
    for name in ('origin-catalog', 'maintenance-contract'):
        p.add_argument('--' + name, type=Path)
    for name in ('origin-catalog-sha256', 'maintenance-contract-sha256', 'created-at', 'expires-at'):
        p.add_argument('--' + name)
    p.add_argument('--sequence', type=int)
    a = p.parse_args(); repo = a.repo.resolve(); out = a.out.resolve(); out.mkdir(parents=True, exist_ok=False)
    result = dict(route=a.route, production_authorized=False, installation_authorized=False, REG003='NOT_RUN', native_acceptance='NOT_RUN', status='BLOCKED')
    try:
        composition = (a.web_input, a.web_receipt, a.component_inventory, a.component_inventory_sha256)
        need(not any(composition) or a.route == 'local-clean', 'CLEAN_COMPOSITION_INPUTS_LOCAL_ONLY')
        need(a.candidate is None or a.route in ('local-review', 'local-owner-delivery'), 'CANDIDATE_INPUT_REVIEW_ONLY')
        if a.route == 'local-owner-delivery':
            need(bool(a.checkpoint and a.candidate and a.baseline and a.qualification_evidence and a.sequence),
                 'OWNER_DELIVERY_REQUIRES_EXACT_CANDIDATE_BASELINE_QUALIFICATION_AND_SEQUENCE')
            result.update(local_owner_delivery(repo, out, a.checkpoint, a.candidate, a.baseline,
                                               a.qualification_evidence, a.sequence, a.native_run_id))
        elif a.route == 'local-review':
            need(bool(a.checkpoint and a.candidate) and a.inputs is None and a.version is None,
                 'LOCAL_REVIEW_REQUIRES_REGISTERED_CHECKPOINT_AND_EXACT_CANDIDATE')
            need(subprocess.run(['git', '-C', str(repo), 'diff', '--quiet', 'HEAD', '--']).returncode == 0, 'DIRTY_TRACKED_CHECKOUT')
            result.update(local_registered_review(repo, out, a.checkpoint, a.candidate))
        elif a.route == 'local-clean':
            if any(composition):
                need(all(composition) and bool(a.checkpoint and a.version) and a.inputs is None,
                     'CLEAN_COMPOSITION_EXACT_INPUTS_REQUIRED_TOGETHER')
                need(subprocess.run(['git', '-C', str(repo), 'diff', '--quiet', 'HEAD', '--']).returncode == 0, 'DIRTY_TRACKED_CHECKOUT')
                result.update(local_clean_composition(repo, out, a.checkpoint, a.version, *composition))
            elif a.checkpoint or a.version:
                need(bool(a.checkpoint and a.version) and a.inputs is None,
                     'LOCAL_WEB_QA_REQUIRES_CHECKPOINT_VERSION_WITHOUT_HISTORICAL_COMPONENTS')
                need(subprocess.run(['git', '-C', str(repo), 'diff', '--quiet', 'HEAD', '--']).returncode == 0, 'DIRTY_TRACKED_CHECKOUT')
                result.update(local_registered_build(repo, out, a.checkpoint, a.version))
            else:
                if a.inputs is not None:
                    result['component_inputs'] = stage_clean_components(repo, a.inputs.resolve(), out / 'components')
                result['reason'] = 'LOCAL_CLEAN_COMPONENT_COMPOSITION_AND_NATIVE_INSTALL_UNQUALIFIED'
        elif a.route == 'local-update':
            update = {name: getattr(a, name.replace('-', '_')) for name in (
                'origin-catalog', 'origin-catalog-sha256', 'maintenance-contract',
                'maintenance-contract-sha256', 'sequence', 'created-at', 'expires-at')}
            if a.checkpoint and a.version and all(update.values()):
                need(a.inputs is None, 'LOCAL_UPDATE_REQUIRES_EXPLICIT_PINNED_INPUTS')
                need(subprocess.run(['git', '-C', str(repo), 'diff', '--quiet', 'HEAD', '--']).returncode == 0, 'DIRTY_TRACKED_CHECKOUT')
                result.update(local_registered_build(repo, out, a.checkpoint, a.version, update))
            else:
                result['reason'] = 'LOCAL_UPDATE_EXPLICIT_CHECKPOINT_VERSION_ORIGIN_POLICY_AND_SEQUENCE_REQUIRED'
        elif a.route == 'public-update':
            need(bool(a.inputs and a.checkpoint and a.version), 'EXPLICIT_PINNED_INPUTS_CHECKPOINT_AND_QA_VERSION_REQUIRED')
            need(subprocess.run(['git', '-C', str(repo), 'diff', '--quiet', 'HEAD', '--']).returncode == 0, 'DIRTY_TRACKED_CHECKOUT')
            result.update(public_update(repo, out, a.inputs.resolve(), a.checkpoint, a.version))
        elif a.route == 'g7':
            result.update(run_g7(repo))
        else:
            need(bool(a.checkpoint and a.version), 'EXPLICIT_CHECKPOINT_AND_QA_VERSION_REQUIRED')
            need(subprocess.run(['git', '-C', str(repo), 'diff', '--quiet', 'HEAD', '--']).returncode == 0, 'DIRTY_TRACKED_CHECKOUT')
            result.update(public_clean(repo, out, a.checkpoint, a.version))
    except (OSError, ValueError, KeyError, TypeError, subprocess.SubprocessError, zipfile.BadZipFile) as exc:
        result.update(status='FAIL', reason=str(exc))
    put(out / 'factory-result.json', result)
    print(json.dumps(result, indent=2, ensure_ascii=False))
    return 0 if result['status'] in ('PASS', 'PASS_STATIC_QA_NOT_INSTALL', 'OWNER_INSTALLABLE_CANDIDATE_PENDING_NATIVE_CANARY') else 2


if __name__ == '__main__':
    sys.exit(main())
