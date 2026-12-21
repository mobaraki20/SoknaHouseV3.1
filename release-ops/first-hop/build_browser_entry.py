#!/usr/bin/env python3
"""Assemble a single temporary PHP inspection entry; no release or installer output.

Uses the current Public engine and byte-pinned historical JX reference, not a
copy of the update engine. The artifact is intentionally internal QA only.
"""
import argparse
import base64
import hashlib
import pathlib
import re
import zipfile

ORIGIN_SHA = '080d62d0288afa345754bd891a0f356b437bf8839bd1c1949a2b7cebc5756cae'
REFERENCE_SHA = '14a5035cefc222c1f33e3508a9d4b15cceef62b06bb40e83f0b49456c44a4b89'
HTACCESS_SHA = '82d438b07ca26f4a70afc9537464035bb8754e30b716b361d4d6ec21b4c8e335'


def digest(raw):
    return hashlib.sha256(raw).hexdigest()


def body(raw):
    text = raw.decode('utf-8')
    # All selected files are standalone unbracketed namespace declarations.
    text, n = re.subn(r'\A<\?php\s*declare\(strict_types=1\);\s*(?=namespace\s)', '', text, count=1)
    if n != 1 or '?>' in text or not text.startswith('namespace '):
        raise ValueError('unexpected PHP source shape')
    return text.rstrip() + '\n'


def build(repo, origin, output, target=None):
    if digest(origin.read_bytes()) != ORIGIN_SHA:
        raise ValueError('wrong original JX archive')
    with zipfile.ZipFile(origin) as z:
        ref = z.read('tools/clean-install-identity-v1.json')
        ht = z.read('.htaccess')
        if digest(ref) != REFERENCE_SHA or digest(ht) != HTACCESS_SHA:
            raise ValueError('wrong original JX reference')
        # Reuse the installed JX authority and lock code, not a new credential system.
        source = [z.read('src/' + path) for path in (
            'Emergency/PublicUpdateException.php', 'Emergency/EmergencyAccessService.php',
            'Core/PublicLifecycleAdmission.php', 'Maintenance/MaintenanceException.php',
            'Maintenance/PublicMaintenanceStorage.php')]
    # Bundle the exact target runtime classes, not an alternate backup engine.
    # Database/Migrations retain their regular-file bootstrap for ordinary use;
    # their class-exists guards avoid loading installed duplicates here.
    source.extend((repo / 'apps/public/src' / name).read_bytes() for name in (
        'Core/Config.php', 'Core/Database.php', 'Core/ResumablePublicSchema.php', 'Core/Migrations.php',
        'Backup/PublicDatabaseWriteGate.php', 'Backup/PublicDatabaseRecovery.php',
        'Backup/PublicBackupEnvelope.php', 'Backup/ActivationBackupReceipt.php',
        'Backup/PublicRestoreNamespace.php', 'Backup/PublicUpdateDbBackupProvider.php',
        'Update/PublicHostHandler.php', 'Update/PublicUpdatePreflight.php', 'Update/RoutinePublicUpdateService.php'))
    source.append((repo / 'apps/public/src/Update/TransitionBrowserEntry.php').read_bytes())
    out = '<?php\ndeclare(strict_types=1);\n' + '\n'.join(body(raw) for raw in source)
    args = ["base64_decode('" + base64.b64encode(ref).decode('ascii') + "',true)",
            "base64_decode('" + base64.b64encode(ht).decode('ascii') + "',true)"]
    if target is not None:
        raw = target.read_bytes()
        if not 0 < len(raw) <= 8388608:
            raise ValueError('target package size outside first-hop bound')
        # Static size/layout checks here are not the runtime admission. The
        # original ZIP bytes and pin are embedded without rebuilding them.
        with zipfile.ZipFile(target) as z:
            if z.testzip() is not None or len(z.namelist()) != len(set(z.namelist())) or 'manifest.json' not in z.namelist():
                raise ValueError('invalid original target archive')
        args += ["'" + base64.b64encode(raw).decode('ascii') + "'", "'" + digest(raw) + "'"]
    out += '\\Sokna\\PublicEdge\\FirstHop\\BrowserEntry::serve(' + ','.join(args) + ');\n'
    # Never overwrite an existing destination, including an installed product.
    if output.name != 'sokna-first-hop.php':
        raise ValueError('wrong temporary entry name')
    with output.open('xb') as f:
        f.write(out.encode('utf-8'))


if __name__ == '__main__':
    p = argparse.ArgumentParser()
    p.add_argument('--repo', required=True, type=pathlib.Path)
    p.add_argument('--origin', required=True, type=pathlib.Path)
    p.add_argument('--output', required=True, type=pathlib.Path)
    p.add_argument('--target', type=pathlib.Path, help='Exact internal QA full update ZIP; no install or release authorization')
    a = p.parse_args()
    build(a.repo, a.origin, a.output, a.target)
