"""Synthetic source admission: original VERSION can be older than frozen R233 source."""
from __future__ import annotations

import hashlib
import io
import json
import pathlib
import sys
import tempfile
import unittest
import zipfile

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parents[1]))
import source_gate as g
from audit import sha


def zip_bytes(files):
    b = io.BytesIO()
    with zipfile.ZipFile(b, "w", compression=zipfile.ZIP_DEFLATED) as z:
        for name, data in sorted(files.items()):
            z.writestr(name, data)
    return b.getvalue()


def canonical(x):
    return (json.dumps(x, sort_keys=True, ensure_ascii=False, separators=(",", ":")) + "\n").encode()


class SourceGate(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.base = pathlib.Path(self.temp.name)
        self.local = {
            "VERSION.txt": b"old-local-v1\n",
            "bootstrap.php": b"<?php\n",
            "database/migrations/0001_m2.sql": b"CREATE TABLE test (id INT);\n",
            "public/index.php": b"<?php echo 'app';\n",
            "resources/local-managed-files-v1.json": b"",
        }
        self.local["resources/local-managed-files-v1.json"] = canonical({
            "format": "sokna-local-managed-files-v1",
            "files": sorted(self.local),
        })
        self.public = {
            ".htaccess": b"RewriteEngine On\n",
            "VERSION.txt": b"old-public-v1\n",
            "bootstrap.php": b"<?php\n",
            "index.php": b"<?php echo 'public';\n",
            "setup/index.php": b"<?php\n",
            "database/migrations/0001_p.sql": b"SELECT 1;\n",
            "src/Update/EmergencyOwnerCandidate.php": b"<?php class Dummy {}\n",
            "src/Update/emergency-owner-v1.json": b"",
            "src/Emergency/PublicUpdateService.php": b"<?php class Emergency {}\n",
        }
        self.public["src/Update/emergency-owner-v1.json"] = canonical({
            "release_version": "much-older-35hk",
            "sha256": sha(self.public["src/Update/EmergencyOwnerCandidate.php"]),
        })

    def tearDown(self):
        self.temp.cleanup()

    def pin(self, comp, files):
        packed = zip_bytes(files)
        src = self.base / (comp + ".zip")
        src.write_bytes(packed)
        record = {
            "zip_sha256": sha(packed),
            "source_tree_sha256": g.source_tree({n: (sha(b), len(b)) for n, b in files.items()}),
            "file_count": len(files),
            "original_version": files["VERSION.txt"].decode().strip(),
            "migration_count": len([p for p in files if p.startswith("database/migrations/")]),
        }
        register = {"format": "sokna-release-source-register-v1", "checkpoints": {
            "T": {"status": "SOURCE_ONLY_NOT_INSTALLABLE", "sources": {comp: record}}
        }}
        reg = self.base / "register.json"
        reg.write_text(json.dumps(register, ensure_ascii=False), encoding="utf-8")
        return src, reg

    def test_local_source_pinned_pass_and_no_release_authorization(self):
        p, reg = self.pin("local", self.local)
        r = g.inspect(p, "T", "local", reg)
        self.assertEqual(r["source_integrity"], "PASS", r)
        self.assertEqual(r["release_blockers"], [])
        self.assertFalse(r["release_authorized"])

    def test_public_source_old_emergency_owner_is_not_release_ready(self):
        p, reg = self.pin("public", self.public)
        r = g.inspect(p, "T", "public", reg)
        self.assertEqual(r["source_integrity"], "PASS")
        self.assertIn("PUBLIC_RELEASE_OWNER_VERSION_STAMP_REQUIRED", r["release_blockers"])

    def test_r233_style_missing_3_inventory_paths_reported(self):
        data = dict(self.local)
        extra = {f"src/NewFeature/{i}.php": b"<?php echo 'new';\n" for i in range(3)}
        data.update(extra)
        p, reg = self.pin("local", data)
        r = g.inspect(p, "T", "local", reg)
        self.assertEqual(r["source_integrity"], "PASS")
        self.assertEqual(len(r["inventory_missing"]), 3)
        self.assertIn("LOCAL_MAINTENANCE_TARGET_INVENTORY_INCOMPLETE", r["release_blockers"])

    def test_corrupt_pinned_archive_is_rejected(self):
        p, reg = self.pin("local", self.local)
        p.write_bytes(p.read_bytes() + b"tamper")
        r = g.inspect(p, "T", "local", reg)
        self.assertEqual(r["source_integrity"], "FAIL")
        self.assertIn("SOURCE_ZIP_SHA256_NOT_PINNED", r["errors"])

    def test_original_version_mismatch_is_rejected(self):
        p, reg = self.pin("public", self.public)
        data = json.loads(reg.read_text())
        data["checkpoints"]["T"]["sources"]["public"]["original_version"] = "fake-future"
        reg.write_text(json.dumps(data))
        self.assertIn("SOURCE_ORIGINAL_VERSION_CHANGED",
                      g.inspect(p, "T", "public", reg)["errors"])

    def test_public_flat_clean_version_stamp_only(self):
        src, reg = self.pin("public", self.public)
        target = dict(self.public)
        target["VERSION.txt"] = b"new-public-v2\n"
        target["src/Update/emergency-owner-v1.json"] = canonical({
            "release_version": "new-public-v2",
            "sha256": sha(target["src/Update/EmergencyOwnerCandidate.php"])
        })
        final = self.base / "public-clean.zip"
        final.write_bytes(zip_bytes(target))
        r = g.inspect(src, "T", "public", reg, final, "public-root-clean")
        self.assertEqual(r["source_integrity"], "PASS", r)
        self.assertEqual(r["candidate_comparison"]["functional_drift_count"], 0)

    def test_public_flat_clean_code_drift_is_rejected(self):
        src, reg = self.pin("public", self.public)
        target = dict(self.public)
        target["VERSION.txt"] = b"new-public-v2\n"
        target["index.php"] = b"<?php echo 'regressed';"
        final = self.base / "public-clean.zip"
        final.write_bytes(zip_bytes(target))
        r = g.inspect(src, "T", "public", reg, final, "public-root-clean")
        self.assertIn("SOURCE_TO_CANDIDATE_FUNCTIONAL_BYTE_DRIFT", r["errors"])

    def test_local_component_is_not_maintenance_release_set(self):
        src, reg = self.pin("local", self.local)
        target = dict(self.local)
        target["VERSION.txt"] = b"new-local-v2\n"
        m = {"component": "local", "format": "sokna-component-package-v1",
             "version": "new-local-v2"}
        final = self.base / "legacy.zip"
        final.write_bytes(zip_bytes({"manifest.json": canonical(m),
                                     **{"payload/" + name: b for name, b in target.items()}}))
        right = g.inspect(src, "T", "local", reg, final, "local-legacy-update")
        self.assertEqual(right["source_integrity"], "PASS", right)
        wrong = g.inspect(src, "T", "local", reg, final, "local-maintenance-update")
        self.assertIn("CANDIDATE_MAINTENANCE_RELEASE_SET_REQUIRED", wrong["errors"])

    def test_public_routine_managed_exclusions(self):
        src, reg = self.pin("public", self.public)
        target = {n: b for n, b in self.public.items() if not n.startswith("src/Emergency/")}
        target["VERSION.txt"] = b"new-public-v2\n"
        target["src/Update/emergency-owner-v1.json"] = canonical({
            "release_version": "new-public-v2",
            "sha256": sha(target["src/Update/EmergencyOwnerCandidate.php"]),
        })
        manifest = {"format": "sokna-component-package-v1", "component": "public-edge",
                    "version": "new-public-v2"}
        final = self.base / "public-update.zip"
        final.write_bytes(zip_bytes({"manifest.json": canonical(manifest),
                                      **{"payload/" + k: v for k, v in target.items()}}))
        r = g.inspect(src, "T", "public", reg, final, "public-update")
        self.assertEqual(r["source_integrity"], "PASS", r)



    def test_slot_managed_candidate_must_rebuild_exact_593_file_inventory(self):
        source_files = dict(self.local)
        for i in range(3):
            source_files[f"src/NewFeature/{i}.php"] = b"<?php echo 'new';"
        src, reg = self.pin("local", source_files)
        target = dict(source_files)
        target["VERSION.txt"] = b"new-local-v2\n"
        target["resources/local-managed-files-v1.json"] = canonical({
            "format": "sokna-local-managed-files-v1", "files": sorted(target)
        })
        inner = zip_bytes(target)
        final = self.base / "slot-release.zip"
        final.write_bytes(zip_bytes({
            "release-set.json": canonical({"format": "sokna-maintenance-release-set-v2.1"}),
            "artifacts/local/web.zip": inner,
        }))
        r = g.inspect(src, "T", "local", reg, final, "local-maintenance-update")
        self.assertEqual(r["source_integrity"], "PASS", r)
        self.assertNotIn("LOCAL_MAINTENANCE_TARGET_INVENTORY_INCOMPLETE", r["release_blockers"])
        self.assertEqual(r["candidate_comparison"]["functional_drift_count"], 0)
        broken = dict(target)
        broken["resources/local-managed-files-v1.json"] = source_files["resources/local-managed-files-v1.json"]
        final.write_bytes(zip_bytes({"release-set.json": b"{}",
                                    "artifacts/local/web.zip": zip_bytes(broken)}))
        r2 = g.inspect(src, "T", "local", reg, final, "local-maintenance-update")
        self.assertIn("MAINTENANCE_CANDIDATE_INVENTORY_MISMATCH", r2["errors"])

    def test_public_candidate_owner_must_be_restamped(self):
        src, reg = self.pin("public", self.public)
        final = self.base / "bad-clean.zip"
        target = dict(self.public)
        target["VERSION.txt"] = b"new-public-v2\n"
        final.write_bytes(zip_bytes(target))
        r = g.inspect(src, "T", "public", reg, final, "public-root-clean")
        self.assertIn("CANDIDATE_PUBLIC_OWNER_RELEASE_IDENTITY_STALE", r["errors"])

    def test_registered_metadata_does_not_accept_unpinned_candidate_or_functional_drift(self):
        data = dict(self.public)
        metadata = {"resources/SHARED_STAFF_UI_MANIFEST.json", "resources/build-provenance.json",
                    "resources/release-identity-v1.json"}
        data.update({name: b"{}" for name in metadata})
        data["setup/api.php"] = b"<?php"
        src, reg = self.pin("public", data)
        target = dict(data)
        target["VERSION.txt"] = b"new-public-v2\n"
        target["src/Update/emergency-owner-v1.json"] = canonical({
            "release_version": "new-public-v2", "sha256": sha(target["src/Update/EmergencyOwnerCandidate.php"])})
        target.update({name: b'{"new":true}' for name in metadata})
        # Valid current generated Clean identity with protected Emergency file.
        from audit import tree
        protected = {k: v for k, v in target.items() if k.startswith("src/Emergency/")}
        managed = {k: v for k, v in target.items() if k not in protected}
        def manifest_rows(entries):
            return [{"path": k, "sha256": sha(v), "size": len(v)} for k,v in sorted(entries.items())]
        identity = "tools/clean-install-identity-v1.json"
        target[identity] = canonical({"format":"sokna-public-clean-install-identity-v1", "component":"public-edge",
            "version":"new-public-v2", "managed_tree_policy":"sokna-public-runtime-excluded-v1",
            "managed_tree_sha256":tree({k:(sha(v),len(v)) for k,v in managed.items()}),
            "files":manifest_rows(managed), "protected_files":manifest_rows(protected)})
        final = self.base / "new.zip"
        final.write_bytes(zip_bytes(target))
        old = g.inspect(src, "T", "public", reg, final, "public-root-clean")
        self.assertIn("SOURCE_TO_CANDIDATE_FUNCTIONAL_BYTE_DRIFT", old["errors"])
        registry = json.loads(reg.read_text())
        profile = {"package_sha256":sha(final.read_bytes()), "version":"new-public-v2",
                   "restamped":{n:sha(target[n]) for n in metadata}, "generated":{identity:sha(target[identity])}}
        registry["checkpoints"]["T"]["sources"]["public"]["qa_candidate_metadata"] = {"public-root-clean":profile}
        reg.write_text(json.dumps(registry))
        r = g.inspect(src, "T", "public", reg, final, "public-root-clean")
        self.assertEqual(r["source_integrity"], "PASS", r)
        self.assertFalse(r["release_authorized"])
        final.write_bytes(final.read_bytes() + b"tamper")
        r = g.inspect(src, "T", "public", reg, final, "public-root-clean")
        self.assertIn("PUBLIC_QA_METADATA_CONTRACT_MISMATCH", r["errors"])
        # Even if the outer digest is re-pinned, the named metadata pins must match.
        profile["package_sha256"] = sha(final.read_bytes())
        profile["restamped"][next(iter(metadata))] = "0" * 64
        reg.write_text(json.dumps(registry))
        r = g.inspect(src, "T", "public", reg, final, "public-root-clean")
        self.assertIn("PUBLIC_QA_METADATA_FILE_PIN_MISMATCH", r["errors"])
        # Exact metadata pins do not authorize any functional code drift, even
        # if a new outer ZIP SHA and a consistent generated identity are pinned.
        changed = dict(target)
        changed["index.php"] = b"<?php echo 'unreviewed';"
        managed["index.php"] = changed["index.php"]
        changed[identity] = canonical({"format":"sokna-public-clean-install-identity-v1", "component":"public-edge",
            "version":"new-public-v2", "managed_tree_policy":"sokna-public-runtime-excluded-v1",
            "managed_tree_sha256":tree({k:(sha(v),len(v)) for k,v in managed.items()}),
            "files":manifest_rows(managed), "protected_files":manifest_rows(protected)})
        final.write_bytes(zip_bytes(changed))
        profile["package_sha256"] = sha(final.read_bytes())
        profile["restamped"] = {n:sha(changed[n]) for n in metadata}
        profile["generated"] = {identity:sha(changed[identity])}
        reg.write_text(json.dumps(registry))
        r = g.inspect(src, "T", "public", reg, final, "public-root-clean")
        self.assertIn("SOURCE_TO_CANDIDATE_FUNCTIONAL_BYTE_DRIFT", r["errors"])


    def test_registered_local_generated_metadata_preserves_exact_source_and_quarantine(self):
        from audit import tree
        data = dict(self.local)
        data.update({"public/setup/index.php": b"<?php", "public/setup/api.php": b"<?php"})
        generated = {"resources/build-provenance.json", "resources/release-identity-v1.json"}
        inv = "resources/local-managed-files-v1.json"
        data[inv] = canonical({"format": "sokna-local-managed-files-v1", "schema_version": 1,
                               "files": sorted(set(data) | generated)})
        src, reg = self.pin("local", data)
        version = data["VERSION.txt"].decode().strip()
        pins = "1" * 64
        release_id = "qa-local-fixture"
        def package(files, extra=None, install=False):
            target = dict(files)
            digest = sha("".join(n + "\0" + str(len(b)) + "\0" + sha(b) + "\n"
                                 for n, b in sorted(target.items())).encode())
            target["resources/build-provenance.json"] = canonical({"format": "sokna-build-provenance-v1",
                "version": version, "release_set_id": release_id, "consolidated_source_sha256": pins})
            target["resources/release-identity-v1.json"] = canonical({"format": "sokna-release-component-identity-v1",
                "schema_version": 1, "component": "local", "version": version, "release_set_id": release_id,
                "source": {"digest_excludes": sorted(generated), "managed_file_count": len(target) + 1,
                           "canonical_file_count": len(files), "canonical_tree_sha256": digest,
                           "source_ref": "Exact cumulative QA source SHA256:" + pins}})
            if extra:
                target.update(extra)
            inner = zip_bytes(target)
            identity = {"release_id": release_id, "version": version,
                "managed_tree_sha256": tree({n: (sha(b), len(b)) for n, b in target.items()}),
                "managed_files": len(target), "schema_fingerprint": "fixture", "migration_head": "0001_m2",
                "authority_epoch_policy": "preserved"}
            manifest = {"format": "sokna-maintenance-release-set-v2.1", "schema_version": "2.1",
                "release_type": "local_only", "release_set_id": release_id, "for_install": install,
                "production_pass": False, "signature": None, "status": "QA_ONLY_NOT_INSTALL",
                "targets": {"local": identity}, "supported_baselines": [{"local": identity}],
                "artifacts": {"local-web": {"path": "artifacts/local/web.zip", "sha256": sha(inner), "size_bytes": len(inner),
                                             "component": "local-web", "kind": "web-tree-zip-v1"}},
                "database": {"local": {"rollback_after_boundary": "forbidden"}},
                "install_plan": [{"phase": "preflight", "mutation": False}],
                "pre_update_backup_policy": {"required": True, "on_failure": "reject_pre_mutation",
                                             "system_recovery_snapshot_required": True}}
            outer = zip_bytes({"release-set.json": canonical(manifest), "artifacts/local/web.zip": inner})
            return outer, {"package_sha256": sha(outer), "web_sha256": sha(inner), "version": version,
                "source_pins_sha256": pins, "generated": {n: sha(target[n]) for n in generated}}
        final = self.base / "qa.zip"
        outer, profile = package(data)
        final.write_bytes(outer)
        self.assertIn("MAINTENANCE_CANDIDATE_UNKNOWN_FILES", g.inspect(src, "T", "local", reg, final, "local-maintenance-update")["errors"])
        registry = json.loads(reg.read_text())
        record = registry["checkpoints"]["T"]["sources"]["local"]
        def evaluate(blob, contract):
            final.write_bytes(blob)
            record["qa_candidate_metadata"] = {"local-maintenance-update": contract}
            reg.write_text(json.dumps(registry))
            return g.inspect(src, "T", "local", reg, final, "local-maintenance-update")
        r = evaluate(outer, profile)
        self.assertEqual(r["source_integrity"], "PASS", r)
        self.assertTrue(r["exact_qa_candidate_metadata_verified"])
        self.assertFalse(r["release_authorized"])
        self.assertNotIn("LOCAL_MAINTENANCE_TARGET_INVENTORY_INCOMPLETE", r["release_blockers"])
        self.assertIn("CANDIDATE_OLD_SOURCE_VERSION_NOT_STAMPED", r["release_blockers"])
        self.assertIn("LOCAL_MAINTENANCE_TARGET_INVENTORY_INCOMPLETE", g.inspect(src, "T", "local", reg)["release_blockers"])
        for blob, contract, expected in (
            (outer + b"tamper", profile, "LOCAL_QA_METADATA_CONTRACT_MISMATCH"),
            (outer, {**profile, "web_sha256": "0" * 64}, "LOCAL_QA_METADATA_CONTRACT_MISMATCH"),
            (outer, {**profile, "generated": {n: "0" * 64 for n in generated}}, "LOCAL_QA_METADATA_FILE_PIN_MISMATCH"),
            (*package({**data, "public/index.php": b"<?php echo 'unreviewed';"}), "LOCAL_QA_CANONICAL_SOURCE_BYTE_DRIFT"),
            (*package(data, {"unexpected.php": b"<?php"}), "LOCAL_QA_METADATA_CONTRACT_MISMATCH"),
            (*package(data, install=True), "LOCAL_QA_METADATA_QUARANTINE_OR_SOURCE_PIN_MISMATCH"),
        ):
            with self.subTest(expected=expected):
                r = evaluate(blob, contract)
                self.assertEqual(r["source_integrity"], "FAIL", r)
                self.assertIn(expected, r["errors"])
                self.assertFalse(r["release_authorized"])
                self.assertNotIn("exact_qa_candidate_metadata_verified", r)
                self.assertIn("LOCAL_MAINTENANCE_TARGET_INVENTORY_INCOMPLETE", r["release_blockers"])

    def test_registered_builder_restamp_is_deterministic_and_fail_closed(self):
        import copy
        shared = "resources/SHARED_STAFF_UI_MANIFEST.json"
        source_pin = "1" * 64
        version = "3.0.0-g6.2-workspace.232fixture-qa"
        common = "public/index.php"
        host = "bootstrap.php"
        files = {**self.local, shared: b"old shared metadata"}
        source = {n: (sha(b), len(b)) for n, b in files.items()}
        sm = {
            "schema": 2, "contract": "shared-staff-ui-v2",
            "runtime_dependency_on_local_assets": False,
            "artifact_sha256_algorithm": "shared-local-path-sha256-ledger-v2",
            "local_version": "old-local-v1",
            "files": [{"local_path": common, "sha256": sha(files[common]), "size": len(files[common])}],
            "host_exceptions": [{"local_path": host, "local_sha256": sha(files[host]),
                                 "local_size_bytes": len(files[host])}],
            "artifact_sha256": sha((common + "\0" + sha(files[common]) + "\n").encode()),
        }
        reg = self.base / "register.json"
        input_path = self.base / "inputs" / "shared.json"
        input_path.parent.mkdir()
        raw = canonical(sm)
        input_path.write_bytes(raw)
        sm["local_version"] = version
        target = {**files, "VERSION.txt": (version + "\n").encode(),
                  shared: (json.dumps(sm, ensure_ascii=False, sort_keys=True, indent=2) + "\n").encode()}
        c = {"source_pins_sha256": source_pin,
             "restamped": {n: sha(target[n]) for n in ("VERSION.txt", shared)},
             "shared_manifest_input": {"file": "inputs/shared.json", "sha256": sha(raw)}}
        pin = {"zip_sha256": source_pin}
        def verify(contract, src=source, payload=target):
            return g.registered_local_restamp(contract, pin, version, src, {}, payload, reg)
        self.assertEqual(verify(c), {"VERSION.txt", shared})
        altered = {**target, shared: target[shared] + b"\n"}
        repinned = copy.deepcopy(c)
        repinned["restamped"][shared] = sha(altered[shared])
        self.assertIsNone(verify(repinned, payload=altered))
        self.assertIsNone(verify(c, src={**source, common: ("0" * 64, 1)}))
        self.assertIsNone(verify(c, src={**source, host: ("0" * 64, 1)}))
        self.assertIsNone(verify({**c, "source_pins_sha256": "0" * 64}))
        self.assertIsNone(verify({**c, "restamped": {**c["restamped"], host: sha(files[host])}}))
        self.assertIsNone(verify({**c, "shared_manifest_input": {"file": "../shared.json", "sha256": sha(raw)}}))
        input_path.write_bytes(raw + b"\n")
        self.assertIsNone(verify(c))


if __name__ == "__main__":
    unittest.main(verbosity=2)
