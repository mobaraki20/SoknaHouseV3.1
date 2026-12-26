"""Focused regression for the existing factory's registered shared input resolver."""
import copy
import hashlib
from pathlib import Path
import sys
import tempfile
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from factory import LEGACY_LOCAL_SHARED_PINS, local_shared_pin


class LocalRegisteredInputsTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.repo = Path(self.tmp.name)
        self.rel = 'release-ops/inputs/future-local-shared.json'
        self.path = self.repo / self.rel
        self.path.parent.mkdir(parents=True)
        self.path.write_bytes(b'{"fixture":true}\n')
        self.digest = hashlib.sha256(self.path.read_bytes()).hexdigest()
        self.cp = 'future-registered-source-with-no-factory-code-entry'
        self.row = {'provenance': {'shared_manifest_file': self.rel, 'shared_manifest_sha256': self.digest},
                    'sources': {'local': {'qa_candidate_metadata': {'local-maintenance-update': {
                        'shared_manifest_input': {'file': self.rel.removeprefix('release-ops/'), 'sha256': self.digest}}}}}}
        self.reg = {'checkpoints': {self.cp: self.row}}

    def tearDown(self):
        self.tmp.cleanup()

    def test_future_registered_checkpoint(self):
        self.assertNotIn(self.cp, LEGACY_LOCAL_SHARED_PINS)
        self.assertEqual(local_shared_pin(self.repo, self.cp, self.reg), (self.rel, self.digest))

    def test_prebuild_registration_without_candidate_metadata(self):
        self.row['sources']['local'].clear()
        self.assertEqual(local_shared_pin(self.repo, self.cp, self.reg), (self.rel, self.digest))

    def test_embedded_manifest_path_remains_supported(self):
        self.row['sources']['local'].clear()
        self.row['provenance'].clear()
        self.assertEqual(local_shared_pin(self.repo, self.cp, self.reg), (None, None))

    def test_incomplete_pin(self):
        del self.row['provenance']['shared_manifest_sha256']
        with self.assertRaisesRegex(ValueError, 'LOCAL_SHARED_MANIFEST_PIN_INCOMPLETE'):
            local_shared_pin(self.repo, self.cp, self.reg)

    def test_mismatch_with_registered_candidate(self):
        self.row['sources']['local']['qa_candidate_metadata']['local-maintenance-update']['shared_manifest_input']['sha256'] = '0'*64
        with self.assertRaisesRegex(ValueError, 'LOCAL_REGISTERED_SHARED_PIN_CONFLICT'):
            local_shared_pin(self.repo, self.cp, self.reg)

    def test_changed_manifest_bytes(self):
        self.path.write_bytes(b'changed')
        with self.assertRaisesRegex(ValueError, 'LOCAL_SHARED_MANIFEST_PIN'):
            local_shared_pin(self.repo, self.cp, self.reg)

    def test_invalid_path(self):
        self.row['sources']['local'].clear()
        self.row['provenance']['shared_manifest_file'] = 'release-ops/inputs/../outside.json'
        with self.assertRaisesRegex(ValueError, 'LOCAL_SHARED_MANIFEST_PIN_FORMAT'):
            local_shared_pin(self.repo, self.cp, self.reg)

    def test_missing_manifest(self):
        self.path.unlink()
        with self.assertRaisesRegex(ValueError, 'LOCAL_SHARED_MANIFEST_PIN'):
            local_shared_pin(self.repo, self.cp, self.reg)

    def test_historical_pin_not_replaced_by_new_registration(self):
        legacy = next(iter(LEGACY_LOCAL_SHARED_PINS))
        self.reg['checkpoints'][legacy] = copy.deepcopy(self.row)
        with self.assertRaisesRegex(ValueError, 'LOCAL_HISTORICAL_SHARED_PIN_DRIFT'):
            local_shared_pin(self.repo, legacy, self.reg)


if __name__ == '__main__':
    unittest.main()
