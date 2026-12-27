#!/usr/bin/env python3
"""Export the exact registered Git tree as source-only input to existing intake.
No network, package building, release authorization or installed host access.
"""
import argparse
import hashlib
import io
import json
from pathlib import Path, PurePosixPath
import subprocess
from source_gate import approved_local_clean_qa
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
    clean_qa = purpose == 'local-clean-qa' and component == 'local' and approved_local_clean_qa(
        active.get('active_checkpoint'), checkpoint, pin)
    if not (source_only or clean_qa):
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
    # A registered source is immutable even when later commits advance the branch.
    # Read only the pinned tree object, require it to exist locally, and then
    # re-verify every path, byte hash, file count, migration count and ZIP hash.
    # This avoids silently exporting newer, unapproved working-tree changes.
    tree = pin['git_tree_sha']
    if (not isinstance(tree, str) or len(tree) != 40
            or any(ch not in '0123456789abcdef' for ch in tree)):
        raise ValueError('PINNED_SOURCE_TREE_INVALID')
    try:
        git('cat-file', '-e', tree + '^{tree}')
    except subprocess.CalledProcessError:
        raise ValueError('PINNED_SOURCE_TREE_OBJECT_MISSING') from None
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
