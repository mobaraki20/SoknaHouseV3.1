"""C55 scoped logical-restore application-file copier.
No SQL import, service mutation, credentials, or physical datadir access.
Call only after independent logical database restoration on an admitted host.
"""
import hashlib, os, shutil, stat
from pathlib import Path, PurePosixPath

def sha(path):
    with path.open('rb') as f:
        return hashlib.file_digest(f,'sha256').hexdigest()

def safe_existing(path):
    for p in (path,*path.parents):
        if not p.exists() and not p.is_symlink():
            continue
        st=p.lstat()
        if stat.S_ISLNK(st.st_mode) or getattr(st,'st_file_attributes',0)&0x400:
            raise RuntimeError('C55_REPARSE_REFUSED')

def restore_application_files(source, destination, datadir, manifest):
    source=Path(source).absolute()
    destination=Path(destination).absolute()
    datadir=Path(datadir).absolute()
    for p in (source,destination,datadir): safe_existing(p)
    if datadir.resolve()!=destination.resolve()/'MariaDB':
        raise RuntimeError('C55_DATADIR_BOUNDARY')
    app,excluded={},{}
    seen=set()
    for key,digest in manifest.items():
        if not key.startswith('local/Data/'): continue
        rel=key.removeprefix('local/Data/')
        parts=PurePosixPath(rel).parts
        if not parts or '/'.join(parts)!=rel or any(x in ('.','..') or ':' in x or '\\' in x or x.endswith(('.', ' ')) for x in parts):
            raise RuntimeError('C55_UNSAFE_PATH')
        folded=rel.casefold()
        if folded in seen: raise RuntimeError('C55_DUPLICATE_PATH')
        seen.add(folded)
        if parts[0].casefold()=='mariadb':
            excluded[rel]=digest
            continue
        f=source.joinpath(*parts); d=destination.joinpath(*parts)
        safe_existing(f);safe_existing(d)
        if not f.is_file() or sha(f)!=digest or not d.resolve().is_relative_to(destination.resolve()) or d.resolve().is_relative_to(datadir.resolve()):
            raise RuntimeError('C55_APPLICATION_FILE_SCOPE')
        if d.exists() and (not d.is_file() or sha(d)!=digest):
            raise RuntimeError('C55_DESTINATION_CONFLICT')
        app[rel]=digest
    if not app or not excluded: raise RuntimeError('C55_EMPTY_SCOPE')
    top=set()
    for rel,digest in app.items():
        parts=PurePosixPath(rel).parts
        f=source.joinpath(*parts);d=destination.joinpath(*parts)
        d.parent.mkdir(parents=True,exist_ok=True)
        safe_existing(d)
        if not d.exists(): shutil.copy2(f,d)
        if sha(d)!=digest: raise RuntimeError('C55_COPY_HASH')
        top.add(parts[0])
    # No broad chmod/copy of the Data root; caller applies ACL to these only.
    return {'application':app,'excluded':excluded,'restored_top_level':sorted(top)}

if __name__=='__main__':
    import tempfile
    with tempfile.TemporaryDirectory() as tmp:
        a=Path(tmp)/'source';b=Path(tmp)/'target'
        for root in (a,b): (root/'MariaDB').mkdir(parents=True)
        (a/'MariaDB/ibdata1').write_bytes(b'old physical')
        (b/'MariaDB/ibdata1').write_bytes(b'active physical')
        (a/'media').mkdir();(a/'media/test.dat').write_bytes(b'media')
        m={'local/Data/'+p.relative_to(a).as_posix():sha(p) for p in a.rglob('*') if p.is_file()}
        r=restore_application_files(a,b,b/'MariaDB',m)
        assert len(r['excluded'])==1 and len(r['application'])==1
        assert (b/'MariaDB/ibdata1').read_bytes()==b'active physical'
        assert (b/'media/test.dat').read_bytes()==b'media'
        try: restore_application_files(a,b,b/'MariaDB',m|{'local/Data/../outside':'x'})
        except RuntimeError as e: assert str(e)=='C55_UNSAFE_PATH'
        else: raise AssertionError('unsafe path admitted')
        print('PASS_C55_SCOPED_APPLICATION_RESTORE_NO_PHYSICAL_DB_WRITE')
