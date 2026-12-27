#!/usr/bin/env python3
"""Narrow authorization regression for the Local Clean QA source-export purpose."""
import json
import pathlib
import tempfile
import unittest
import sys

ROOT = pathlib.Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))
from source_gate import approved_local_clean_qa, load_register


def fixture():
    checkpoint_id = "SCM-OPS-LOCAL-R19-UX-READBACK-20261227"
    tree = "a" * 40
    archive = "b" * 64
    package = "c" * 64
    source = {
        "git_tree_sha": tree,
        "zip_sha256": archive,
        "source_approved_for_release_preparation": True,
        "owner_approval": {
            "status": "APPROVED_FOR_RELEASE_PREPARATION",
            "checkpoint": checkpoint_id,
            "source_git_tree_sha": tree,
            "source_archive_sha256": archive,
            "production_authorized": False,
            "installation_authorized": False,
        },
        "owner_installable_update": {
            "status": "PASS_OWNER_CONTROLLED_LOCAL_UPDATE",
            "native_acceptance": "PASS",
            "owner_installable": True,
            "distribution_authorized": True,
            "production_authorized": False,
            "live_cafe_installation": False,
            "field_install_verified": False,
            "package_sha256": package,
        },
        "file": "SOKNA-LOCAL-R19-SOFTWARE-ONLY.zip",
        "file_count": 639,
        "migration_count": 101,
        "source_tree_sha256": "d" * 64,
        "original_version": "3.0.0-g6.2-workspace.232b",
    }
    item = {
        "status": "OWNER_INSTALLABLE_QA_ONLY_DISTRIBUTED",
        "source_approved": True,
        "owner_approval_for_release": True,
        "development_only": False,
        "provenance": {"clean_install_path": {
            "route": "local-r19-web-clean",
            "owner_authorized_scope": "QA_ONLY_NOT_INSTALL",
            "status": "R19_WEB_CLEAN_QA_ROUTE_READY_RETRY_AFTER_SOURCE_GATE_SCOPE_FIX",
        }},
        "sources": {"local": source, "public": {
            "zip_sha256": "e" * 64, "source_tree_sha256": "f" * 64, "file_count": 1
        }},
    }
    return checkpoint_id, source, item


class CleanQASourcePurposeTests(unittest.TestCase):
    def test_exact_owner_approved_local_checkpoint_is_allowed_for_clean_qa(self):
        checkpoint_id, source, item = fixture()
        self.assertTrue(approved_local_clean_qa(checkpoint_id, item, source))
        with tempfile.TemporaryDirectory() as td:
            path = pathlib.Path(td) / "register.json"
            path.write_text(json.dumps({
                "format": "sokna-release-source-register-v1",
                "checkpoints": {checkpoint_id: item},
            }))
            self.assertEqual(load_register(path, checkpoint_id, "local", purpose="local-clean-qa"), source)

    def test_default_source_purpose_does_not_accept_promoted_checkpoint(self):
        checkpoint_id, source, item = fixture()
        with tempfile.TemporaryDirectory() as td:
            path = pathlib.Path(td) / "register.json"
            path.write_text(json.dumps({
                "format": "sokna-release-source-register-v1",
                "checkpoints": {checkpoint_id: item},
            }))
            with self.assertRaisesRegex(ValueError, "SOURCE_CHECKPOINT_NOT_VERIFIED_SOURCE_ONLY"):
                load_register(path, checkpoint_id, "local")

    def test_public_component_cannot_use_local_clean_qa_purpose(self):
        checkpoint_id, source, item = fixture()
        with tempfile.TemporaryDirectory() as td:
            path = pathlib.Path(td) / "register.json"
            path.write_text(json.dumps({
                "format": "sokna-release-source-register-v1",
                "checkpoints": {checkpoint_id: item},
            }))
            with self.assertRaisesRegex(ValueError, "SOURCE_CHECKPOINT_NOT_VERIFIED_SOURCE_ONLY"):
                load_register(path, checkpoint_id, "public", purpose="local-clean-qa")

    def test_production_or_install_authority_blocks_clean_qa_export(self):
        checkpoint_id, source, item = fixture()
        source["owner_approval"]["installation_authorized"] = True
        self.assertFalse(approved_local_clean_qa(checkpoint_id, item, source))
        source["owner_approval"]["installation_authorized"] = False
        source["owner_installable_update"]["production_authorized"] = True
        self.assertFalse(approved_local_clean_qa(checkpoint_id, item, source))

    def test_missing_explicit_clean_qa_path_blocks_export(self):
        checkpoint_id, source, item = fixture()
        item["provenance"]["clean_install_path"]["owner_authorized_scope"] = "PRIVATE_OWNER_DELIVERY_ONLY"
        self.assertFalse(approved_local_clean_qa(checkpoint_id, item, source))


if __name__ == "__main__":
    unittest.main()
