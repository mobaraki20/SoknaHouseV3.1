#!/usr/bin/env python3
"""Only synthetic fixture, not a reconstruction/admission of 35JY."""
import hashlib
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest
import sys

OPS = Path(__file__).resolve().parents[1]
sys.path.insert(0,str(OPS))
import candidate_output
import candidate_admission
import test_audit as fixtures


class ProducerContract(unittest.TestCase):
    def setUp(self):
        self.fixture = fixtures.ReleaseAudit()
        self.fixture.setUp()
        self.addCleanup(self.fixture.tearDown)
        self.root = self.fixture.dir/'producer'
        self.root.mkdir()
        source, checkpoint, active, register = self.fixture.public_registered_clean_source()
        registry = self.fixture.dir/'version-registry.json'
        registry.write_text(json.dumps({'format':'sokna-release-version-ledger-v1','historical_complete':False,'released':[],'observed':[]}))
        path = OPS/'qa-local-public-field-ux-20261202/public-35jv-private-pair/build_public_qa_pair.py'
        spec=importlib.util.spec_from_file_location('public_builder_fixture',path)
        module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
        b=module.clean_from_source(source,checkpoint,'3.0.0-g3.6-workspace.35zzza-synthetic-producer-qa',self.root/'candidate',active,register,registry)
        (self.root/'factory-result.json').write_text(json.dumps(dict(status='PASS_STATIC_QA_NOT_INSTALL',production_authorized=False,candidate_sha256=b['clean_sha256'],candidate_file=b['clean_file'],source_sha256=b['source_sha256'])))
        (self.root/'module-coverage.json').write_text('{}')
        (self.root/'builder.log').write_text('Synthetic fixture only')
        self.original=(self.root/'candidate'/b['clean_file']).read_bytes()
        self.file=b['clean_file']

    def central(self):
        c=self.root/'candidate'
        return candidate_admission.inspect(c/'candidate-contract.json',c,'1',candidate_output.ARTIFACT,'1')

    def test_flat_same_run_fixture(self):
        c=self.root/'candidate'
        candidate_output.prepare(self.root)
        self.assertEqual((c/self.file).read_bytes(),self.original)
        result=self.central()
        self.assertTrue(result['factory_validated_exact_bytes'],result)
        self.assertFalse(result['production_authorized'])
        self.assertFalse(result['source_approved'])
        self.assertFalse(result['operator_release_authorized'])
        self.assertEqual(result['candidate_zip_sha256'],[hashlib.sha256(self.original).hexdigest()])
        with self.assertRaises(ValueError):
            candidate_output.prepare(self.root)

    def test_undeclared_file_fails_unchanged_gate(self):
        candidate_output.prepare(self.root)
        (self.root/'candidate'/'unregistered.txt').write_text('synthetic')
        result=self.central()
        self.assertFalse(result['factory_validated_exact_bytes'])
        self.assertTrue(result['errors'])

    def test_tampered_sidecar_fails_unchanged_gate(self):
        candidate_output.prepare(self.root)
        (self.root/'candidate'/'builder-output.txt').write_text('tampered')
        result=self.central()
        self.assertFalse(result['factory_validated_exact_bytes'])
        self.assertTrue(result['errors'])

    def test_refuse_nonfresh_output(self):
        (self.root/'candidate'/'extra.txt').write_text('synthetic')
        with self.assertRaises(ValueError):
            candidate_output.prepare(self.root)


if __name__ == '__main__':
    unittest.main()
