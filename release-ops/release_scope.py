"""Read-only scope calculation for existing Local Web candidates.
No build, installation, qualification, signing, mutation or authorization.
Designed as an optional planning helper, not a release gate.
"""
from __future__ import annotations
import hashlib, io, json, zipfile
from pathlib import Path, PurePosixPath

METADATA = frozenset(('VERSION.txt','resources/SHARED_STAFF_UI_MANIFEST.json','resources/build-provenance.json','resources/local-managed-files-v1.json','resources/release-identity-v1.json'))

def digest(data):
    return hashlib.sha256(data).hexdigest()

def inventory(data):
    with zipfile.ZipFile(io.BytesIO(data)) as z:
        names = set(); out = {}
        for item in z.infolist():
            n = item.filename
            p = PurePosixPath(n)
            if not n or p.is_absolute() or '..' in p.parts or '\\' in n or ':' in n or n.casefold() in names:
                raise ValueError('AMBIGUOUS_ARCHIVE_PATH')
            names.add(n.casefold())
            if (item.external_attr >> 16) & 0o170000 == 0o120000:
                raise ValueError('ARCHIVE_SYMLINK')
            if not item.is_dir():
                out[n] = digest(z.read(item))
        return out

def classify(path):
    if path in METADATA: return 'identity_metadata'
    if path.startswith('database/migrations/'): return 'migration_lineage'
    if path == 'bootstrap.php': return 'application_bootstrap'
    if path.startswith(('src/Domain/PublicEdge/', 'public/integrations/', 'public/assets/connections-workspace')): return 'public_connection_and_update'
    if path.startswith(('src/Domain/Recovery/', 'src/Domain/Backup/', 'src/Domain/Update/')): return 'backup_recovery_update'
    if path.startswith(('src/Domain/System/', 'public/system/', 'public/assets/system-diagnostics')): return 'system_diagnostics'
    if path.startswith(('src/Domain/GuestContent/', 'src/Domain/GuestLan/', 'public/assets/guest-content', 'public/assets/scds/guest')): return 'guest_content'
    if path.startswith(('public/reports/', 'resources/shared-staff-ui/reports')): return 'reports'
    if path.startswith(('public/assets/', 'assets/')): return 'web_interaction'
    return 'other_review_required'

def compare(before, after):
    added=sorted(after.keys()-before.keys()); removed=sorted(before.keys()-after.keys())
    changed=sorted(k for k in before.keys()&after.keys() if before[k]!=after[k])
    files=[{'path':p,'change':c,'domain':classify(p),'before_sha256':before.get(p),'after_sha256':after.get(p)} for c,paths in [('added',added),('removed',removed),('changed',changed)] for p in paths]
    return {'counts':{'unchanged':len(before.keys()&after.keys())-len(changed),'changed':len(changed),'added':len(added),'removed':len(removed)},'domains':sorted({f['domain'] for f in files}),'historical_sql_changed':[f['path'] for f in files if f['domain']=='migration_lineage' and f['change']!='added'],'sql_added':[f['path'] for f in files if f['domain']=='migration_lineage' and f['change']=='added'],'files':files,'scope':'READ_ONLY_CHANGE_IMPACT_NOT_ACCEPTANCE','release_authorized':False,'native_acceptance':'NOT_EVALUATED'}

def read_package(path):
    # Only inspect the existing local-only release-set and nested Web bytes.
    raw=Path(path).read_bytes()
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        if sorted(z.namelist())!=['artifacts/local/web.zip','release-set.json']: raise ValueError('UNEXPECTED_PACKAGE_LAYOUT')
        m=json.loads(z.read('release-set.json'))
        if (m.get('format')!='sokna-maintenance-release-set-v2.1'
                or m.get('schema_version')!='2.1' or m.get('release_type')!='local_only'):
            raise ValueError('NOT_LOCAL_ONLY_V21')
        web=z.read('artifacts/local/web.zip')
        artifacts=m.get('artifacts')
        if not isinstance(artifacts,dict) or set(artifacts)!={'local-web'}:
            raise ValueError('UNEXPECTED_WEB_ARTIFACT_SET')
        declared=artifacts['local-web']
        if (declared.get('path')!='artifacts/local/web.zip'
                or declared.get('sha256')!=digest(web) or declared.get('size_bytes')!=len(web)):
            raise ValueError('WEB_ARTIFACT_IDENTITY_MISMATCH')
    return inventory(web),{'sha256':digest(raw),'web_sha256':digest(web),'sequence':m.get('sequence'),'requirements':m.get('requirements'),'for_install':m.get('for_install'),'production_pass':m.get('production_pass'),'migration_dag':m.get('database',{}).get('local',{}).get('migration_dag')}

