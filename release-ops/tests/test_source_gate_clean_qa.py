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


    def test_exact_owner_approved_r20_checkpoint_is_allowed_only_for_r20_clean_qa(self):
        checkpoint_id, source, item = fixture()
        r20_checkpoint = "SCM-OPS-LOCAL-R20-GUEST-UI-PARITY-20261227"
        source["owner_approval"]["checkpoint"] = r20_checkpoint
        item["provenance"]["clean_install_path"].update({
            "route": "local-r20-web-clean",
            "status": "R20_WEB_CLEAN_QA_ROUTE_PREPARED_PENDING_OWNER_UPDATE_CANARY",
        })
        self.assertTrue(approved_local_clean_qa(r20_checkpoint, item, source))
        self.assertFalse(approved_local_clean_qa(checkpoint_id, item, source))
        item["provenance"]["clean_install_path"]["route"] = "local-r19-web-clean"
        self.assertFalse(approved_local_clean_qa(r20_checkpoint, item, source))

    def test_export_uses_registered_tree_when_checkout_has_later_local_changes(self):
        import hashlib
        import io
        import subprocess
        import zipfile
        from export_source import export

        with tempfile.TemporaryDirectory() as td:
            root = pathlib.Path(td)
            repo = root / "repo"
            repo.mkdir()

            def git(*args):
                return subprocess.check_output(
                    ["git", "-C", str(repo), *args], text=True
                ).strip()

            subprocess.check_call(["git", "-C", str(repo), "init"])
            git("config", "user.name", "SOKNA QA")
            git("config", "user.email", "qa@example.invalid")
            files = {
                "VERSION.txt": b"3.1.2-test\n",
                "README.md": b"pinned local source\n",
                "database/migrations/0001_test.sql": b"CREATE TABLE qa_fixture (id INT PRIMARY KEY);\n",
            }
            for rel, data in files.items():
                target = repo / "apps" / "local" / rel
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_bytes(data)
            git("add", "apps/local")
            git("commit", "-m", "pin source tree")
            pinned_tree = git("rev-parse", "HEAD:apps/local")

            sha = lambda data: hashlib.sha256(data).hexdigest()
            source_digest = sha("".join(
                path + ":" + sha(data) + "\n" for path, data in sorted(files.items())
            ).encode())
            buffer = io.BytesIO()
            with zipfile.ZipFile(buffer, "w", compression=zipfile.ZIP_STORED) as archive:
                for path, data in sorted(files.items()):
                    info = zipfile.ZipInfo(path, (1980, 1, 1, 0, 0, 0))
                    info.create_system = 3
                    info.external_attr = 0o100644 << 16
                    archive.writestr(info, data)
            source_zip = buffer.getvalue()
            source_zip_sha = sha(source_zip)

            # Advance the working branch with a different Local tree. Export must
            # still use the owner-registered tree object, never the newer checkout.
            changed = repo / "apps" / "local" / "README.md"
            changed.write_bytes(b"later unapproved working-tree change\n")
            git("add", "apps/local/README.md")
            git("commit", "-m", "later branch change outside registered source")
            self.assertNotEqual(git("rev-parse", "HEAD:apps/local"), pinned_tree)

            checkpoint_id = "PINNED-TREE-EXPORT-TEST"
            filename = "PINNED-LOCAL-SOURCE.zip"
            pin = {
                "file": filename,
                "zip_sha256": source_zip_sha,
                "file_count": len(files),
                "migration_count": 1,
                "git_tree_sha": pinned_tree,
                "source_tree_sha256": source_digest,
                "original_version": "3.1.2-test",
            }
            active = {
                "format": "sokna-release-active-source-v1",
                "active_checkpoint": checkpoint_id,
                "source_only": True,
                "production_installable": False,
                "components": {"local": {
                    "file": filename,
                    "sha256": source_zip_sha,
                    "files": len(files),
                    "migrations": 1,
                    "git_tree_sha": pinned_tree,
                }},
            }
            register = {
                "format": "sokna-release-source-register-v1",
                "checkpoints": {checkpoint_id: {
                    "status": "SOURCE_ONLY_NOT_INSTALLABLE",
                    "sources": {"local": pin},
                }},
            }
            active_path = root / "active-source.json"
            register_path = root / "source-register.json"
            active_path.write_text(json.dumps(active), encoding="utf-8")
            register_path.write_text(json.dumps(register), encoding="utf-8")
            output = root / "exported"
            exported = export(repo, "local", active_path, register_path, output)
            self.assertEqual(exported.name, filename)
            self.assertEqual(exported.read_bytes(), source_zip)
            with zipfile.ZipFile(exported) as archive:
                self.assertIsNone(archive.testzip())
                self.assertEqual(set(archive.namelist()), set(files))


if __name__ == "__main__":
    unittest.main()
