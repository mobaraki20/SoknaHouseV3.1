"""Synthetic tests of advisory Local comparison in existing intake."""
import hashlib
import io
import json
import pathlib
import subprocess
import sys
import tempfile
import unittest
import zipfile

sys.path.insert(0,str(pathlib.Path(__file__).resolve().parents[1]))
import intake


def archive(items):
    b=io.BytesIO()
    with zipfile.ZipFile(b,'w') as z:
        for n,v in items.items(): z.writestr(n,v)
    return b.getvalue()


class ExistingLocalPlanning(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root=pathlib.Path(self.temp.name)
        self.before=self.package('before.zip',{'VERSION.txt':b'old','public/assets/a.js':b'old',
            'database/migrations/0001.sql':b'old'})
        self.after=self.package('after.zip',{'VERSION.txt':b'new','public/assets/a.js':b'new',
            'database/migrations/0001.sql':b'new','public/integrations/api.php':b'new'})

    def package(self,name,files,edit=None):
        web=archive(files)
        m={'format':'sokna-maintenance-release-set-v2.1','schema_version':'2.1','release_type':'local_only',
           'for_install':False,'production_pass':False,
           'artifacts':{'local-web':{'path':'artifacts/local/web.zip',
               'sha256':hashlib.sha256(web).hexdigest(),'size_bytes':len(web)}}}
        if edit: edit(m)
        p=self.root/name
        p.write_bytes(archive({'release-set.json':json.dumps(m).encode(),'artifacts/local/web.zip':web}))
        return p

    def cli(self,*extra):
        return subprocess.run([sys.executable,str(pathlib.Path(intake.__file__)),
          '--compare-existing-local',str(self.before),str(self.after),*extra],
          capture_output=True,text=True)

    def test_planning_no_authority(self):
        r=intake.plan_existing_local(self.before,self.after)
        self.assertEqual(r['counts'],{'unchanged':0,'changed':3,'added':1,'removed':0})
        self.assertEqual(r['historical_sql_changed'],['database/migrations/0001.sql'])
        self.assertIn('public_connection_and_update',r['domains'])
        self.assertFalse(r['release_authorized'])
        self.assertFalse(r['production_authorized'])
        self.assertFalse(r['package_constructed'])
        self.assertEqual(r['native_acceptance'],'NOT_EVALUATED')
        self.assertEqual(r['source_to_candidate'],'NOT_EVALUATED')
        self.assertEqual(r['destination_readiness'],'NOT_EVALUATED')
        self.assertFalse(r['after']['for_install'])

    def test_declared_inner_identity_mismatch(self):
        bad=self.package('bad.zip',{'VERSION.txt':b'old'},lambda m:m['artifacts']['local-web'].update(sha256='0'*64))
        with self.assertRaisesRegex(ValueError,'WEB_ARTIFACT_IDENTITY_MISMATCH'):
            intake.plan_existing_local(self.before,bad)

    def test_wrong_schema_or_route_refused(self):
        bad=self.package('bad.zip',{'VERSION.txt':b'old'},lambda m:m.update(release_type='paired'))
        with self.assertRaisesRegex(ValueError,'NOT_LOCAL_ONLY_V21'):
            intake.plan_existing_local(self.before,bad)

    def test_cli_writes_new_advisory_report(self):
        report=self.root/'report.json'
        result=self.cli('--report',str(report))
        self.assertEqual(result.returncode,0,result.stderr)
        self.assertEqual(json.loads(result.stdout),json.loads(report.read_bytes()))
        self.assertFalse(json.loads(result.stdout)['release_authorized'])

    def test_cli_does_not_overwrite_input(self):
        original=self.after.read_bytes()
        result=self.cli('--report',str(self.after))
        self.assertEqual(result.returncode,2,result.stdout)
        self.assertEqual(self.after.read_bytes(),original)

    def test_cli_rejects_mixed_modes(self):
        result=self.cli('--source',str(self.before))
        self.assertEqual(result.returncode,2,result.stdout)

if __name__=='__main__':
    unittest.main()
