#!/usr/bin/env python3
"""Export the explicitly pinned checkout as source-only input to existing intake.
No network, package building, release authorization or installed host access.
"""
import argparse
import hashlib
import io
import json
from pathlib import Path, PurePosixPath
import subprocess
import zipfile


def export(repo, component, active_file, register_file, output, purpose='source'):
    if component not in ('local', 'public'):
        raise ValueError('UNKNOWN_SOURCE_COMPONENT')
    active = json.loads(Path(active_file).read_text(encoding='utf-8'))
    register = json.loads(Path(register_file).read_text(encoding='utf-8'))
    if (active.get('format') != 'sokna-release-active-source-v1'
            or register.get('format') != 'sokna-release-source-register-v1'
            or active.get('source_only') is not True
            or active.get('production_installable') is not False):
        raise ValueError('SOURCE_POINTER_INVALID')
    checkpoint = register['checkpoints'][active['active_checkpoint']]
    pin = checkpoint['sources'][component]
    entry = active['components'][component]
    if purpose not in ('source', 'local-clean-qa'):
        raise ValueError('UNKNOWN_SOURCE_EXPORT_PURPOSE')
    source_only = checkpoint.get('status') == 'SOURCE_ONLY_NOT_INSTALLABLE'
    approved_local_clean_qa = False
    if purpose == 'local-clean-qa' and component == 'local':
        owner = pin.get('owner_installable_update') or {}
        approval = pin.get('owner_approval') or {}
        clean_path = (checkpoint.get('provenance') or {}).get('clean_install_path') or {}
        approved_local_clean_qa = (
            checkpoint.get('status') == 'OWNER_INSTALLABLE_QA_ONLY_DISTRIBUTED'
            and checkpoint.get('source_approved') is True
            and checkpoint.get('owner_approval_for_release') is True
            and checkpoint.get('development_only') is False
            and pin.get('source_approved_for_release_preparation') is True
            and clean_path.get('route') == 'local-r19-web-clean'
            and clean_path.get('owner_authorized_scope') == 'QA_ONLY_NOT_INSTALL'
            and approval.get('status') == 'APPROVED_FOR_RELEASE_PREPARATION'
            and approval.get('checkpoint') == active.get('active_checkpoint')
            and approval.get('source_git_tree_sha') == pin.get('git_tree_sha')
            and approval.get('source_archive_sha256') == pin.get('zip_sha256')
            and approval.get('production_authorized') is False
            and approval.get('installation_authorized') is False
            and owner.get('status') == 'PASS_OWNER_CONTROLLED_LOCAL_UPDATE'
            and owner.get('native_acceptance') == 'PASS'
            and owner.get('owner_installable') is True
            and owner.get('distribution_authorized') is True
            and owner.get('production_authorized') is False
            and owner.get('live_cafe_installation') is False
            and owner.get('field_install_verified') is False
            and isinstance(owner.get('package_sha256'), str)
            and len(owner.get('package_sha256')) == 64
        )
    if not (source_only or approved_local_clean_qa):
        raise ValueError('SOURCE_POINTER_PIN_MISMATCH')
    if (entry['sha256'] != pin['zip_sha256']
            or entry['file'] != pin['file']
            or entry['files'] != pin['file_count']
            or entry['migrations'] != pin['migration_count']
            or entry['git_tree_sha'] != pin['git_tree_sha']
            or Path(pin['file']).name != pin['file']):
        raise ValueError('SOURCE_POINTER_PIN_MISMATCH')
    def git(*args):
        return subprocess.check_output(['git', '-C', str(repo), *args])
    tree = git('rev-parse', 'HEAD:apps/' + component).decode().strip()
    if tree != pin['git_tree_sha']:
        raise ValueError('CHECKOUT_SOURCE_TREE_NOT_PINNED')
    entries = {}
    for row in git('ls-tree', '-r', '-z', tree).split(b'\0'):
        if not row:
            continue
        meta, rawpath = row.split(b'\t', 1)
        mode, kind, oid = meta.decode('ascii').split()
        path = rawpath.decode('utf-8')
        parts = PurePosixPath(path).parts
        if (mode != '100644' or kind != 'blob' or path in entries
                or not parts or path.startswith('/') or '\\' in path
                or '..' in parts or '.' in parts or '.git' in parts):
            raise ValueError('UNSUPPORTED_SOURCE_TREE_ENTRY')
        entries[path] = git('cat-file', 'blob', oid)
    sha = lambda data: hashlib.sha256(data).hexdigest()
    digest = sha(''.join(p + ':' + sha(b) + '\n' for p, b in sorted(entries.items())).encode())
    if (digest != pin['source_tree_sha256'] or len(entries) != pin['file_count']
            or entries['VERSION.txt'].decode().strip() != pin['original_version']
            or sum(p.startswith('database/migrations/') and p.endswith('.sql')
                   for p in entries) != pin['migration_count']):
        raise ValueError('SOURCE_CONTENT_PIN_MISMATCH')
    buffer = io.BytesIO()
    with zipfile.ZipFile(buffer, 'w', compression=zipfile.ZIP_STORED) as archive:
        for path, data in sorted(entries.items()):
            info = zipfile.ZipInfo(path, (1980, 1, 1, 0, 0, 0))
            info.create_system = 3
            info.external_attr = 0o100644 << 16
            archive.writestr(info, data)
    raw = buffer.getvalue()
    if sha(raw) != pin['zip_sha256']:
        raise ValueError('SOURCE_EXPORT_ZIP_PIN_MISMATCH')
    output = Path(output)
    output.mkdir(parents=True, exist_ok=True)
    target = output / pin['file']
    with target.open('xb') as f:
        f.write(raw)
    return target


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--repo', required=True, type=Path)
    parser.add_argument('--component', required=True, choices=('local', 'public'))
    parser.add_argument('--active', type=Path, default=Path(__file__).with_name('active-source.json'))
    parser.add_argument('--register', type=Path, default=Path(__file__).with_name('source-register.json'))
    parser.add_argument('--out', required=True, type=Path)
    args = parser.parse_args()
    print(export(args.repo, args.component, args.active, args.register, args.out))


if __name__ == '__main__':
    main()
