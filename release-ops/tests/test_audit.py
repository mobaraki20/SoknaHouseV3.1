#!/usr/bin/env python3
"""Synthetic negative and positive tests of the SAME release-ops/audit.py shipped to GitHub."""
import hashlib
import io
import json
import pathlib
import sys
import tempfile
import unittest
import zipfile

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parents[1]))
import audit as a


def j(obj):
    return (json.dumps(obj, ensure_ascii=False, sort_keys=True, separators=(",", ":")) + "\n").encode()


def zip_bytes(items):
    b = io.BytesIO()
    with zipfile.ZipFile(b, "w", zipfile.ZIP_DEFLATED) as z:
        for name, data in sorted(items.items()):
            z.writestr(name, data)
    return b.getvalue()


def rows(items):
    return [{"path": k, "sha256": a.sha(v), "size": len(v)} for k, v in sorted(items.items())]


class ReleaseAudit(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.dir = pathlib.Path(self.temp.name)

    def tearDown(self):
        self.temp.cleanup()

    def save(self, blob, name="candidate.zip"):
        p = self.dir / name
        p.write_bytes(blob)
        return p

    def public(self, version="3.0.0-g3.6-workspace.35hz-r258", extra=None, edit=None):
        code = b"<?php final class EmergencyOwnerCandidate {}\n"
        owner = {"release_version": version, "sha256": a.sha(code)}
        files = {
            "VERSION.txt": (version + "\n").encode(),
            "src/Update/EmergencyOwnerCandidate.php": code,
            "src/Update/emergency-owner-v1.json": j(owner),
            "assets/product-ui.css": b"/* active UI */\n",
        }
        if extra:
            files.update(extra)
        m = {"format": "sokna-component-package-v1", "schema_version": 1,
             "component": "public-edge", "version": version,
             "target_managed_tree_sha256": a.tree({k: (a.sha(v), len(v)) for k, v in files.items()}),
             "compatibility": {"supported_baselines": [
                 {"version": "3.0.0-g3.6-workspace.35ht-r171", "managed_tree_sha256": "a" * 64}]},
             "files": rows(files)}
        if edit:
            edit(m, files)
        blob = zip_bytes({"manifest.json": j(m), **{"payload/" + k: v for k, v in files.items()}})
        return self.save(blob)


    def public_registered_clean_source(self, append_migration=False, change_migration=False, change_protected=False):
        # Synthetic PHP and SQL strings ONLY; no actual product or account data.
        from source_gate import source_tree
        src_version="3.0.0-g3.6-workspace.35jx-synthetic-source-qa"
        code=b"<?php final class EmergencyOwnerCandidate {}\n"
        sql=b"CREATE TABLE synthetic_qa(id INT);\n"
        ui=b"/* synthetic UI */\n"
        ident="resources/release-identity-v1.json";prov="resources/build-provenance.json"
        files={
            "VERSION.txt":(src_version+"\n").encode(),".htaccess":b"# synthetic\n",
            "bootstrap.php":b"<?php\n","index.php":b"<?php\n","setup/index.php":b"<?php\n","setup/api.php":b"<?php\n",
            "emergency.php":b"<?php\n","src/Emergency/PublicUpdateService.php":b"<?php\n",
            "src/Update/EmergencyOwnerCandidate.php":code,
            "src/Update/emergency-owner-v1.json":j({"format":"sokna-emergency-owner-v1","release_version":src_version,"sha256":a.sha(code)}),
            "assets/synthetic.css":ui,"database/migrations/0001_synthetic.sql":sql,
            "resources/public-db-backup-profile-v1.json":j({"sql_sha256":{"0001_synthetic":a.sha(sql)},"tables":["synthetic_qa"]}),
            "resources/SHARED_STAFF_UI_MANIFEST.json":j({"schema":2,"contract":"shared-staff-ui-v2","artifact_sha256_algorithm":"shared-local-path-sha256-ledger-v2","runtime_dependency_on_local_assets":False,
              "artifact_sha256":a.sha(("assets/synthetic.css\0"+a.sha(ui)+"\n").encode()),"files":[{"local_path":"assets/synthetic.css","public_path":"assets/synthetic.css","sha256":a.sha(ui),"size":len(ui)}],"host_exceptions":[]}),
            ident:j({"format":"sokna-release-component-identity-v1","component":"public-edge","contracts":{},"source":{"digest_excludes":[ident,prov,"manifest.json"]}}),
            prov:j({"format":"sokna-build-provenance-v1"}),
        }
        if append_migration:
            files['database/migrations/0002_synthetic.sql']=b'CREATE TABLE synthetic_extra(id INT);\n'
        if change_migration:
            files['database/migrations/0001_synthetic.sql']+=b'-- changed previous SQL\n'
        if change_protected:
            files['emergency.php']+=b'// changed protected owner\n'
        profile=json.loads(files['resources/public-db-backup-profile-v1.json'])
        profile['format']='sokna-public-db-backup-profile-v1'
        profile['tables']=sorted(set(profile['tables'])|{'schema_migrations','guest_publish_revisions'})
        profile['sql_sha256']={pathlib.Path(n).stem:a.sha(b) for n,b in files.items() if n.startswith('database/migrations/')}
        if append_migration: profile['tables'].append('synthetic_extra')
        files['resources/public-db-backup-profile-v1.json']=j(profile)
        count=len(profile['sql_sha256'])
        source=self.save(zip_bytes(files),"synthetic-source.zip")
        sha=a.sha(source.read_bytes());checkpoint="SYNTHETIC_QA_ONLY_NO_REAL_SOURCE"
        entry={"file":source.name,"zip_sha256":sha,"source_tree_sha256":source_tree({k:(a.sha(v),len(v)) for k,v in files.items()}),"file_count":len(files),"original_version":src_version,"migration_count":count}
        register=self.dir/"source-register.json";register.write_bytes(j({"format":"sokna-release-source-register-v1","checkpoints":{checkpoint:{"status":"SOURCE_ONLY_NOT_INSTALLABLE","sources":{"public":entry}}}}))
        active=self.dir/"active-source.json";active.write_bytes(j({"format":"sokna-release-active-source-v1","active_checkpoint":checkpoint,"components":{"public":{"file":source.name,"sha256":sha,"files":len(files),"migrations":count}}}))
        return source,checkpoint,active,register


    def local_registered_source(self, append_migration=False, change_migration=False):
        from source_gate import source_tree
        src_version="3.0.0-g6.2-workspace.231jx-synthetic-source-qa"
        ui=b"/* synthetic local UI */\n";ident="resources/release-identity-v1.json";prov="resources/build-provenance.json"
        files={"VERSION.txt":(src_version+"\n").encode(),"bootstrap.php":b"<?php\n",
               "public/index.php":b"<?php\n","public/setup/index.php":b"<?php\n","public/setup/api.php":b"<?php\n",
               "public/assets/synthetic.css":ui,"database/migrations/0001_synthetic.sql":b"CREATE TABLE synthetic_qa(id INT);\n",
               "resources/SHARED_STAFF_UI_MANIFEST.json":j({"schema":2,"contract":"shared-staff-ui-v2","artifact_sha256_algorithm":"shared-local-path-sha256-ledger-v2","runtime_dependency_on_local_assets":False,
                 "artifact_sha256":a.sha(("public/assets/synthetic.css\0"+a.sha(ui)+"\n").encode()),"local_version":src_version,
                 "files":[{"local_path":"public/assets/synthetic.css","public_path":"assets/synthetic.css","sha256":a.sha(ui),"size":len(ui)}],"host_exceptions":[]})}
        if append_migration: files['database/migrations/0002_synthetic.sql']=b'CREATE TABLE synthetic_extra(id INT);\n'
        if change_migration:files['database/migrations/0001_synthetic.sql']+=b'-- changed SQL\n'
        inv="resources/local-managed-files-v1.json"
        files[inv]=j({"format":"sokna-local-managed-files-v1","schema_version":1,"files":sorted(set(files)|{inv,ident,prov})})
        source=self.save(zip_bytes(files),"synthetic-local-source.zip")
        sha=a.sha(source.read_bytes());cp="SYNTHETIC_QA_ONLY_NO_REAL_SOURCE";count=1+int(append_migration)
        entry={"file":source.name,"zip_sha256":sha,"source_tree_sha256":source_tree({k:(a.sha(v),len(v)) for k,v in files.items()}),"file_count":len(files),"original_version":src_version,"migration_count":count}
        register=self.dir/"local-source-register.json";register.write_bytes(j({"format":"sokna-release-source-register-v1","checkpoints":{cp:{"status":"SOURCE_ONLY_NOT_INSTALLABLE","sources":{"local":entry}}}}))
        active=self.dir/"local-active-source.json";active.write_bytes(j({"format":"sokna-release-active-source-v1","active_checkpoint":cp,"components":{"local":{"file":source.name,"sha256":sha,"files":len(files),"migrations":count}}}))
        contract=self.dir/"identity-contract.json";contract.write_bytes(j({"format":"sokna-release-component-identity-v1","schema_version":1,"component":"local",
            "source":{"digest_excludes":[ident,prov]},"contracts":{"maintenance_control_protocol":"1.0","maintenance_web_adapter":"sokna-maintenance-web-adapter-v1","local_public_contract":1,"authority_epoch":"sokna-authority-epoch-v1"}}))
        policy=self.dir/"maintenance-contract.json";policy.write_bytes(j(dict(format="sokna-maintenance-release-set-v2.1",schema_version="2.1",release_type="local_only",
            compatibility={"allowed_intermediate_pairs":[],"client_build_window":{},"max_stagger_seconds":0,"protocol_window":{}},dependency_graph=[],
            requirements={"maintenance_supervisor_min":"0.3.29","update_engine_min":"0.3.29"},
            install_plan=[dict(component="local-web",phase=p,mutation=m) for p,m in (("preflight",False),("stage",False),("activate",True))],
            mutation_policy={"guest":"queue","local":"drain_then_block","staff_public":"queue"},
            pre_update_backup_policy={"required":True,"system_recovery_snapshot_required":True,"on_failure":"reject_pre_mutation","recent_local_verified_max_age_seconds":86400,"require_remote_verified_before_db_boundary":False},
            qualification={"failure_matrix_cases_required":1,"failure_matrix_id":"SYNTHETIC_ONLY_NO_NATIVE"},
            database={"local":{"rollback_after_boundary":"forbidden","forward_boundary_phase":"db_forward_boundary"}},
            recovery={"business_backup_restore":"clean_target_only","post_db":"retain_target_updater_forward_recovery_only","pre_db":"rollback_or_discard_allowed",
                      "disaster_restore":"authority_epoch_reenrollment_required","machine_identity":"fresh_reprovision_required","public_reenrollment":"credential_rotation_and_authority_epoch_required"})))
        return source,cp,active,register,contract,policy


    def local_independent_components(self):
        # Non-executable bytes: an assembly fixture, not Windows services or QA identity claims.
        root=self.dir/'independent-components';root.mkdir()
        pe='01-Prerequisites/SYNTHETIC-prerequisites.exe';se='03-Windows-Services/SYNTHETIC-services.exe'
        pre=b'NOT AN EXECUTABLE, synthetic prerequisite';svc=b'NOT AN EXECUTABLE, synthetic services'
        ids=('runtime','print-agent','maintenance','maintenance-update-engine','maintenance-recovery-console')
        shell={"format":"sokna-windows-services-shell-v3","package_version":"0.0.1","components":[dict(component_id=k,version="0.0.1",primary_path="fixture/"+k,primary_sha256=a.sha(k.encode())) for k in ids],"files":[dict(path="fixture/"+k,sha256=a.sha(k.encode()),size=len(k)) for k in ids]}
        sb=j(shell)
        cm={"format":"sokna-windows-component-manifest-v2","package_version":"0.0.1","components":[dict(component_id=k,version="0.0.1",required=True,payload_primary="fixture/"+k,dependencies=[]) for k in ids]}
        files={pe:pre,se:svc,"Evidence/prerequisites-artifact-index.json":j(dict(format="sokna-prerequisites-artifact-v1",schema_version=1,version="0.0.2",file=pathlib.Path(pe).name,sha256=a.sha(pre))),
            "01-Prerequisites/QA-release-lock.json":j(dict(format="sokna-windows-prerequisite-lock-v1",release_frozen=True,artifacts=[])),
            "Evidence/INSTALLER_BUILD.json":j(dict(format="sokna-windows-services-installer-v4-build",package_version="0.0.1",distributable=pathlib.Path(se).name,distributable_sha256=a.sha(svc),distributable_size_bytes=len(svc),shell_manifest_sha256=a.sha(sb))),
            "Evidence/payload-manifest.json":sb,"Evidence/windows-services-component-manifest-v2.json":j(cm)}
        for n,b in files.items():
            p=root/n;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(b)
        inv=root/'components.json';inv.write_bytes(j(dict(format="sokna-clean-delivery-inventory-v1",component_rebuild=False,operator_authorized=False,production_approved=False,synthetic_only=True,components=rows(files))))
        return inv

    def local(self, edit=None, files_edit=None):
        version = "3.0.0-g6.2-workspace.231zz-r258"
        files = {"VERSION.txt": (version + "\n").encode(),
                 "bootstrap.php": b"<?php\n",
                 "public/index.php": b"<?php\n",
                 "resources/local-managed-files-v1.json": b""}
        files["resources/local-managed-files-v1.json"] = j({"format": "sokna-local-managed-files-v1", "files": sorted(files)})
        if files_edit:
            files_edit(files)
        inner = zip_bytes(files)
        t = a.tree({k: (a.sha(v), len(v)) for k, v in files.items()})
        release_id = "sokna-test-release-r258"
        target = dict(zip(a.IDENTITY, [release_id, version, t, "migration-ledger-sha256-v1:some", "0081", "preserved"]))
        target["managed_files"] = len(files)
        base = dict(zip(a.IDENTITY, ["historical-full-r200", "3.0.0.previous", "a" * 64, "schema-proof", "0080", "preserved"]))
        m = {
            "format": "sokna-maintenance-release-set-v2.1", "schema_version": "2.1",
            "release_type": "local_only", "release_set_id": release_id,
            "for_install": False, "production_pass": False, "status": "SOURCE_QA_DO_NOT_INSTALL",
            "targets": {"local": target}, "supported_baselines": [{"local": base}],
            "database": {"local": {"rollback_after_boundary": "forbidden"}},
            "install_plan": [{"phase": "preflight", "mutation": False}, {"phase": "stage", "mutation": False},
                             {"phase": "activate", "mutation": True}],
            "pre_update_backup_policy": {"required": True, "system_recovery_snapshot_required": True,
                                          "on_failure": "reject_pre_mutation"},
            "artifacts": {"local-web": {"path": "artifacts/local/web.zip",
                                        "sha256": a.sha(inner), "size_bytes": len(inner),
                                        "component": "local-web", "kind": "web-tree-zip-v1"}}}
        if edit:
            edit(m)
        blob = zip_bytes({"release-set.json": j(m), "artifacts/local/web.zip": inner})
        return self.save(blob)

    def test_valid_public_is_static_only(self):
        report = a.audit(self.public())
        self.assertEqual(report["static"], "PASS", report)
        self.assertEqual(report["kind"], "public-update")
        self.assertFalse(report["release_authorized"])
        self.assertIn("REAL_WINDOWS_OR_PUBLIC_HOST_STAGE_ACTIVATE_READBACK_NOT_RUN_BY_THIS_TOOL", report["not_proven"])

    def test_valid_local_is_static_only(self):
        r = a.audit(self.local())
        self.assertEqual(r["static"], "PASS", r)
        self.assertFalse(r["release_authorized"])
        self.assertIn("LOCAL_NOT_MARKED_INSTALL_QUALIFIED", r["not_proven"])

    def test_manifest_projection_is_version_independent_and_not_qualification(self):
        def edit(m):
            base = dict(m["supported_baselines"][0]["local"])
            base.update(version="future-origin-2", release_id="different-origin", managed_tree_sha256="b" * 64)
            m["supported_baselines"].append({"local": base})
            m["requirements"] = {"maintenance_supervisor_min": "0.8.1", "update_engine_min": "0.9.2"}
        p = self.local(edit=edit)
        r = a.audit(p)
        with zipfile.ZipFile(p) as z:
            m = json.loads(z.read("release-set.json"))
        d = r["declared_update_contract"]
        self.assertEqual(r["static"], "PASS", r)
        self.assertEqual(d["target_identity"], m["targets"]["local"])
        self.assertEqual(d["declared_baseline_identities"], [x["local"] for x in m["supported_baselines"]])
        self.assertEqual(d["declared_component_minimums"], m["requirements"])
        self.assertEqual(d["local_web_sha256"], m["artifacts"]["local-web"]["sha256"])
        self.assertEqual(d["payload_sql_file_count"], 0)
        self.assertEqual(d["baseline_qualification"], "NOT_PROVEN_BY_STATIC_AUDIT")
        self.assertFalse(d["production_authorized"])
        self.assertFalse(r["release_authorized"])

    def test_public_manifest_projection_and_failed_input(self):
        p = self.public(version="3.0.0-g3.6-workspace.35hz-future-qa")
        with zipfile.ZipFile(p) as z:
            m = json.loads(z.read("manifest.json"))
        r = a.audit(p)
        d = r["declared_update_contract"]
        self.assertEqual(r["static"], "PASS", r)
        self.assertEqual(d["declared_baseline_identities"], m["compatibility"]["supported_baselines"])
        self.assertEqual(d["target_identity"]["managed_tree_sha256"], m["target_managed_tree_sha256"])
        self.assertIsNone(d["local_web_sha256"])
        self.assertFalse(d["production_authorized"])
        self.assertIsNone(a.audit(p, expected_sha="0" * 64)["declared_update_contract"])

    def test_wrong_emergency_version(self):
        def edit(m, files):
            d = json.loads(files["src/Update/emergency-owner-v1.json"])
            d["release_version"] = "old-version"
            files["src/Update/emergency-owner-v1.json"] = j(d)
            m["files"] = rows(files)
            m["target_managed_tree_sha256"] = a.tree({k: (a.sha(v), len(v)) for k, v in files.items()})
        r = a.audit(self.public(edit=edit))
        self.assertIn("PUBLIC_EMERGENCY_OWNER_VERSION_OR_HASH_MISMATCH", r["errors"])

    def test_owner_digest_mismatch(self):
        def edit(m, files):
            d = json.loads(files["src/Update/emergency-owner-v1.json"])
            d["sha256"] = "0" * 64
            files["src/Update/emergency-owner-v1.json"] = j(d)
            m["files"] = rows(files)
            m["target_managed_tree_sha256"] = a.tree({k: (a.sha(v), len(v)) for k, v in files.items()})
        self.assertIn("PUBLIC_EMERGENCY_OWNER_VERSION_OR_HASH_MISMATCH", a.audit(self.public(edit=edit))["errors"])

    def test_undeclared_file_hash_corruption(self):
        def edit(m, files):
            m["files"][0]["sha256"] = "0" * 64
        self.assertIn("MANIFEST_FILE_HASH_OR_SIZE_MISMATCH", a.audit(self.public(edit=edit))["errors"])

    def test_protected_public_file_rejected(self):
        p = self.public(extra={"src/Emergency/PublicUpdateService.php": b"<?php\n"})
        self.assertIn("PROTECTED_PUBLIC_FILE_IN_UPDATE", a.audit(p)["errors"])

    def test_from_version_specific_public_rejected(self):
        def edit(m, files):
            m["compatibility"]["from_version"] = "35ht"
        self.assertIn("PUBLIC_ONE_SOURCE_ONLY_COMPATIBILITY", a.audit(self.public(edit=edit))["errors"])

    def test_public_tree_mismatch(self):
        def edit(m, files):
            m["target_managed_tree_sha256"] = "0" * 64
        self.assertIn("PUBLIC_MANAGED_TREE_MISMATCH", a.audit(self.public(edit=edit))["errors"])

    def test_collision_35gg_quarantined(self):
        self.assertIn("KNOWN_35GG_COLLISION_QUARANTINED", a.audit(self.public(version="3.0.0-g3.6-workspace.35gg-r99-hall-ui-scoped-uat"))["errors"])

    def test_missing_r75_delta_baseline_fails_with_catalog(self):
        p = self.public()
        cat = self.dir / "catalog.json"
        cat.write_text(json.dumps({"entries": [
            {"identity": {"version": "3.0.0-g3.6-workspace.35other", "managed_tree_sha256": "b" * 64},
             "origin": "delta", "source_archive_sha256": "c" * 64}
        ]}))
        self.assertIn("VERIFIED_HISTORICAL_BASELINE_NOT_SUPPORTED", a.audit(p, baseline_catalog=cat)["errors"])

    def test_local_artifact_requires_component_and_kind(self):
        for field in ("component", "kind"):
            for bad in (None, "", "incorrect"):
                with self.subTest(field=field, bad=bad):
                    def edit(m):
                        artifact = m["artifacts"]["local-web"]
                        if bad is None:
                            artifact.pop(field)
                        else:
                            artifact[field] = bad
                    r = a.audit(self.local(edit=edit))
                    self.assertIn("LOCAL_ARTIFACT_COMPONENT_OR_KIND_INVALID", r["errors"])
                    self.assertEqual(r["static"], "FAIL")
                    self.assertFalse(r["release_authorized"])

    def test_local_wrong_managed_inventory(self):
        def break_inventory(files):
            files["resources/local-managed-files-v1.json"] = j({"files": ["VERSION.txt"]})
        self.assertIn("LOCAL_MANAGED_INVENTORY_MISMATCH", a.audit(self.local(files_edit=break_inventory))["errors"])

    def test_local_wrong_release_id(self):
        def edit(m):
            m["targets"]["local"]["release_id"] = "something-else"
        self.assertIn("LOCAL_TARGET_RELEASE_ID_MISMATCH", a.audit(self.local(edit=edit))["errors"])

    def test_local_backup_missing(self):
        def edit(m):
            m["pre_update_backup_policy"]["required"] = False
        self.assertIn("LOCAL_REQUIRED_BACKUP_POLICY_MISSING", a.audit(self.local(edit=edit))["errors"])

    def test_local_component_update_not_installer_release_set(self):
        b = zip_bytes({"manifest.json": j({"format": "sokna-component-package-v1", "component": "local"}),
                       "payload/VERSION.txt": b"test"})
        r = a.audit(self.save(b), expected_kind="local-update")
        self.assertEqual(r["kind"], "local-legacy-update")
        self.assertIn("PACKAGE_KIND_MISMATCH", r["errors"])
        self.assertIn("LEGACY_LOCAL_COMPONENT_SCHEMA_INVALID", r["errors"])

    def test_corrupted_zip(self):
        r = a.audit(self.save(b"not a zip"))
        self.assertEqual(r["static"], "FAIL")

    def test_wrong_package_sha(self):
        self.assertIn("PINNED_PACKAGE_SHA_MISMATCH", a.audit(self.public(), expected_sha="0" * 64)["errors"])

    def test_duplicate_zip_entry(self):
        b = io.BytesIO()
        import warnings
        with warnings.catch_warnings():
            warnings.simplefilter("ignore", UserWarning)
            with zipfile.ZipFile(b, "w") as z:
                z.writestr("manifest.json", b"{}")
                z.writestr("manifest.json", b"{}")
        self.assertIn("PACKAGE_INSPECTION_ERROR_ValueError", a.audit(self.save(b.getvalue()))["errors"])

    def test_traversal_zip_entry(self):
        b = zip_bytes({"../escape.php": b"<?php", "manifest.json": b"{}"})
        self.assertIn("PACKAGE_INSPECTION_ERROR_ValueError", a.audit(self.save(b))["errors"])

    def test_clean_public_valid_static(self):
        version = "3.0.0-g3.6-workspace.35hz-r258"
        files = {"VERSION.txt": (version + "\n").encode(),
                 "public/index.php": b"<?php echo 'hi';"}
        m = {"format": "sokna-public-deploy-v1", "component": "public-edge",
             "version": version, "files": rows(files)}
        r = a.audit(self.save(zip_bytes({"manifest.json": j(m), **files})))
        self.assertEqual(r["static"], "PASS", r)
        self.assertEqual(r["kind"], "public-clean")
        self.assertIsNone(r["declared_update_contract"])

    def test_clean_local_valid_static(self):
        version = "3.0.0-g6.2-workspace.231zz-r258"
        files = {"VERSION.txt": (version + "\n").encode(), "bootstrap.php": b"<?php",
                 "public/index.php": b"<?php", "public/setup/index.php": b"<?php",
                 "public/setup/api.php": b"<?php"}
        m = {"format": "sokna-local-web-clean-install-v1", "component": "local-web",
             "version": version, "files": rows(files)}
        r = a.audit(self.save(zip_bytes({"sokna-install-manifest.json": j(m), **files})))
        self.assertEqual(r["static"], "PASS", r)

    def test_pair_rejects_code_drift(self):
        version = "3.0.0-g3.6-workspace.35hz-r258"
        files = {"VERSION.txt": (version + "\n").encode(),
                 "public/index.php": b"<?php echo 'different';",
                 "assets/product-ui.css": b"/* changed */"}
        m = {"format": "sokna-public-deploy-v1", "component": "public-edge",
             "version": version, "files": rows(files)}
        clean = self.save(zip_bytes({"manifest.json": j(m), **files}), "clean.zip")
        self.assertIn("UPDATE_CLEAN_SHARED_CODE_MISMATCH", a.audit(self.public(), paired=clean)["errors"])

    def test_source_snapshot_mismatch(self):
        source = self.dir / "source"
        source.mkdir()
        (source / "VERSION.txt").write_text("wrong", encoding="utf-8")
        r = a.audit(self.public(), source_dir=source)
        self.assertIn("PACKAGE_DIFFERS_FROM_DECLARED_SOURCE", r["errors"])

    def test_accepted_fix_disappeared(self):
        accepted = self.dir / "accepted.json"
        accepted.write_text(json.dumps({"required_files": [
            {"id": "REG-003", "path": "assets/missing-approved.css", "sha256": "1" * 64}
        ]}))
        r = a.audit(self.public(), accepted=accepted)
        self.assertIn("ACCEPTED_FIX_FILE_MISSING_OR_CHANGED", r["errors"])


    def test_local_232_version_family_and_legacy_codes(self):
        cases = {
            "3.0.0-g6.2-workspace.231hh-n08": "231hh",
            "3.0.0-g6.2-workspace.232b": "232b",
            "3.0.0-g6.2-workspace.232cqa-qa": "232cqa",
            "3.0.0-g3.6-workspace.35jx": "35jx",
            "3.0.0-g6.2-workspace.233a": "",
            "3.0.0-g6.2-workspace.232": "",
            "invalid": "",
        }
        for version, code in cases.items():
            with self.subTest(version=version):
                self.assertEqual(a.short_version_code(version), code)

    def test_local_232_registry_short_code_collision_and_exact_identity(self):
        version = "3.0.0-g6.2-workspace.232b"
        register = self.dir / "version-registry.json"
        record = {"component": "local", "kind": "local-update", "short_code": "232b",
                  "version": version + "-older", "sha256": "f" * 64}
        registry = {"format": "sokna-release-version-ledger-v1", "historical_complete": False,
                    "quarantined_short_versions": [], "released": [], "observed": [record]}
        register.write_text(json.dumps(registry))
        result = {"kind": "local-update", "version": version, "sha256": "a" * 64,
                  "errors": [], "not_proven": []}
        a.check_version_registry(register, result)
        self.assertIn("RELEASE_VERSION_IDENTITY_COLLISION", result["errors"])
        record["version"] = version
        record["sha256"] = result["sha256"]
        register.write_text(json.dumps(registry))
        result["errors"] = []
        a.check_version_registry(register, result)
        self.assertNotIn("RELEASE_VERSION_IDENTITY_COLLISION", result["errors"])

    def test_version_registry_rejects_new_colliding_35hz(self):
        p = self.public()
        register = self.dir / "version-registry.json"
        register.write_text(json.dumps({
            "format": "sokna-release-version-ledger-v1", "historical_complete": False,
            "quarantined_short_versions": ["35gg"],
            "released": [{"component": "public", "kind": "public-update",
                          "short_code": "35hz", "version": "3.0.0-g3.6-workspace.35hz-old",
                          "sha256": "f" * 64}]
        }))
        r = a.audit(p, registry=register)
        self.assertIn("RELEASE_VERSION_IDENTITY_COLLISION", r["errors"])

    def test_version_registry_accepts_exact_existing_same_bytes(self):
        p = self.public()
        register = self.dir / "version-registry.json"
        register.write_text(json.dumps({
            "format": "sokna-release-version-ledger-v1", "historical_complete": False,
            "quarantined_short_versions": ["35gg"],
            "released": [{"component": "public", "kind": "public-update",
                          "short_code": "35hz", "version": "3.0.0-g3.6-workspace.35hz-r258",
                          "sha256": a.sha(p.read_bytes())}]
        }))
        r = a.audit(p, registry=register)
        self.assertEqual(r["static"], "PASS", r)
        self.assertIn("HISTORICAL_RELEASE_VERSION_LEDGER_INCOMPLETE", r["not_proven"])

    def test_two_public_routes_must_use_same_zip(self):
        p = self.public()
        evidence = self.dir / "route-evidence.json"
        with zipfile.ZipFile(p) as z:
            baseline = json.loads(z.read("manifest.json"))["compatibility"]["supported_baselines"][0]
        digest = a.sha(p.read_bytes())
        evidence.write_text(json.dumps({
            "format": "sokna-public-two-route-evidence-v1",
            "package_sha256": digest,
            "baselines": [{
                "identity": baseline,
                "routine": {"status": "PASS", "package_sha256": digest,
                            "evidence_url": "https://github.com/mobaraki20/SoknaCafeV3/actions/runs/1"},
                "emergency": {"status": "PASS", "package_sha256": digest,
                              "evidence_url": "https://github.com/mobaraki20/SoknaCafeV3/actions/runs/2"}
            }]
        }))
        r = a.audit(p, routes=evidence)
        self.assertEqual(r["static"], "PASS", r)
        self.assertIn("PUBLIC_ROUTE_DECLARATION_NOT_INDEPENDENT_HOST_PROOF", r["not_proven"])
        data = json.loads(evidence.read_text())
        data["baselines"][0]["emergency"]["package_sha256"] = "0" * 64
        evidence.write_text(json.dumps(data))
        r2 = a.audit(p, routes=evidence)
        self.assertIn("PUBLIC_TWO_ROUTE_EVIDENCE_MISSING_OR_DIVERGENT", r2["errors"])

    def test_public_route_baseline_omission_denied(self):
        p = self.public()
        evidence = self.dir / "route-evidence.json"
        evidence.write_text(json.dumps({
            "format": "sokna-public-two-route-evidence-v1",
            "package_sha256": a.sha(p.read_bytes()), "baselines": []
        }))
        r = a.audit(p, routes=evidence)
        self.assertIn("PUBLIC_TWO_ROUTE_BASELINE_COVERAGE_INCOMPLETE", r["errors"])



    def test_valid_legacy_local_is_not_maintenance_release_set(self):
        v = "3.0.0-g6.2-workspace.231zz-qa"
        files = {"VERSION.txt": (v + "\n").encode(), "bootstrap.php": b"<?php"}
        m = {"format": "sokna-component-package-v1", "component": "local",
             "updater_contract": 2, "upgrade": {"mode": "legacy-full-bridge"},
             "version": v, "files": rows(files)}
        path = self.save(zip_bytes({"manifest.json": j(m),
                                   **{"payload/" + k: x for k, x in files.items()}}))
        r = a.audit(path, expected_kind="local-legacy-update")
        self.assertEqual(r["static"], "PASS", r)
        self.assertIn("LEGACY_LOCAL_NOT_A_MAINTENANCE_RELEASE_SET", r["not_proven"])
        self.assertIn("PACKAGE_KIND_MISMATCH", a.audit(path, expected_kind="local-update")["errors"])

    def test_real_public_flat_root_clean_format(self):
        v = "3.0.0-g3.6-workspace.35hz-qa"
        code = b"<?php class Candidate {}"
        files = {
            ".htaccess": b"RewriteEngine On\n", "VERSION.txt": (v + "\n").encode(),
            "index.php": b"<?php", "bootstrap.php": b"<?php", "setup/index.php": b"<?php",
            "setup/api.php": b"<?php",
            "src/Emergency/PublicUpdateService.php": b"<?php class Stable {}",
            "src/Update/EmergencyOwnerCandidate.php": code,
            "src/Update/emergency-owner-v1.json": j({"release_version": v, "sha256": a.sha(code)}),
        }
        p = self.save(zip_bytes(files))
        r = a.audit(p, expected_kind="public-clean")
        self.assertEqual(r["kind"], "public-clean")
        self.assertEqual(r["static"], "PASS", r)
        self.assertIn("PUBLIC_FLAT_ROOT_CLEAN_HAS_NO_EMBEDDED_SOURCE_MANIFEST", r["not_proven"])

    def test_flat_root_clean_stale_owner_rejected(self):
        v = "3.0.0-g3.6-workspace.35hz-qa"
        code = b"<?php class Candidate {}"
        files = {
            ".htaccess": b"RewriteEngine On\n", "VERSION.txt": (v + "\n").encode(),
            "index.php": b"<?php", "bootstrap.php": b"<?php", "setup/index.php": b"<?php",
            "setup/api.php": b"<?php",
            "src/Emergency/PublicUpdateService.php": b"<?php class Stable {}",
            "src/Update/EmergencyOwnerCandidate.php": code,
            "src/Update/emergency-owner-v1.json": j({
                "release_version": "3.0.0-g3.6-workspace.35hk-OLD",
                "sha256": a.sha(code)
            }),
        }
        r = a.audit(self.save(zip_bytes(files)), expected_kind="public-clean")
        self.assertIn("PUBLIC_CLEAN_EMERGENCY_OWNER_VERSION_OR_HASH_MISMATCH", r["errors"])



    def test_qa_observed_identity_also_prevents_version_collision(self):
        p = self.public()
        register = self.dir / "version-registry.json"
        register.write_text(json.dumps({
            "format": "sokna-release-version-ledger-v1", "historical_complete": False,
            "quarantined_short_versions": ["35gg"], "released": [],
            "observed": [{
                "component": "public", "kind": "public-update",
                "short_code": "35hz", "version": "3.0.0-g3.6-workspace.35hz-r258",
                "sha256": "0" * 64, "status": "QA_ONLY"
            }]
        }))
        r = a.audit(p, registry=register)
        self.assertIn("RELEASE_VERSION_IDENTITY_COLLISION", r["errors"])



    def test_empty_public_host_bootstrap_cannot_depend_on_missing_emergency_file(self):
        v = "3.0.0-g3.6-workspace.35hz-qa"
        code = b"<?php class Candidate {}"
        files = {
            ".htaccess": b"RewriteEngine On\n",
            "VERSION.txt": (v + "\n").encode(),
            "index.php": b"<?php", "setup/index.php": b"<?php", "setup/api.php": b"<?php",
            "bootstrap.php": (
                b"<?php require_once __DIR__ . '/src/Emergency/PublicUpdateService.php';\n"
                b"require_once __DIR__ . '/src/Emergency/PairingSecretStore.php';\n"
            ),
            "src/Emergency/PublicUpdateService.php": b"<?php class Stable {}",
            "src/Update/EmergencyOwnerCandidate.php": code,
            "src/Update/emergency-owner-v1.json": j({"release_version": v, "sha256": a.sha(code)}),
        }
        r = a.audit(self.save(zip_bytes(files)), expected_kind="public-clean")
        self.assertIn("PUBLIC_CLEAN_BOOTSTRAP_DEPENDENCIES_MISSING", r["errors"])
        self.assertEqual(r.get("missing_bootstrap_files"), ["src/Emergency/PairingSecretStore.php"])
        files["src/Emergency/PairingSecretStore.php"] = b"<?php class PairingSecretStore {}"
        r2 = a.audit(self.save(zip_bytes(files)), expected_kind="public-clean")
        self.assertEqual(r2["static"], "PASS", r2)

    def test_empty_public_clean_rejects_inherited_configured_update_trust(self):
        v = "3.0.0-g3.6-workspace.35hz-qa"
        code = b"<?php class Candidate {}"
        files = {
            ".htaccess": b"RewriteEngine On\n", "VERSION.txt": (v + "\n").encode(),
            "index.php": b"<?php", "setup/index.php": b"<?php", "setup/api.php": b"<?php",
            "bootstrap.php": b"<?php require_once __DIR__ . '/src/Emergency/PublicUpdateService.php';",
            "src/Emergency/PublicUpdateService.php": b"<?php class Stable {}",
            "src/Update/EmergencyOwnerCandidate.php": code,
            "src/Update/emergency-owner-v1.json": j({"release_version": v, "sha256": a.sha(code)}),
            "resources/update-trust-v1.json": j({"format": "sokna-update-trust-v1", "ed25519_public_keys": {"old-machine": "unsafe"}}),
        }
        r = a.audit(self.save(zip_bytes(files)), expected_kind="public-clean")
        self.assertIn("PUBLIC_CLEAN_TRUST_TEMPLATE_INVALID_OR_PRECONFIGURED", r["errors"])
        files["resources/update-trust-v1.json"] = j({"format": "sokna-update-trust-v1", "ed25519_public_keys": {}})
        self.assertEqual(a.audit(self.save(zip_bytes(files)), expected_kind="public-clean")["static"], "PASS")



    def test_exact_rejected_sha_is_not_a_releasable_version_even_if_manifest_looks_valid(self):
        p = self.public()
        register = self.dir / "version-registry.json"
        register.write_text(json.dumps({
            "format": "sokna-release-version-ledger-v1", "historical_complete": False,
            "quarantined_short_versions": [], "released": [], "observed": [],
            "rejected": [{
                "component": "public", "kind": "public-update",
                "sha256": a.sha(p.read_bytes()), "reason": "KNOWN_UNSAFE_ARCHIVE"
            }]
        }))
        r = a.audit(p, registry=register)
        self.assertIn("KNOWN_REJECTED_ARCHIVE_SHA", r["errors"])
        self.assertFalse(r["release_authorized"])


    def test_post_35jo_universal_policy_mandatory(self):
        v = "3.0.0-g3.6-workspace.35jp-universal-qa"
        self.assertIn("PUBLIC_UNIVERSAL_OWNERSHIP_POLICY_REQUIRED",
                      a.audit(self.public(version=v))["errors"])
        def wrong(m, files):
            m["contracts"] = {"public_managed_tree_policy": "legacy"}
        self.assertIn("PUBLIC_UNIVERSAL_OWNERSHIP_POLICY_REQUIRED",
                      a.audit(self.public(version=v, edit=wrong))["errors"])
        def valid(m, files):
            m["contracts"] = {"public_managed_tree_policy": a.PUBLIC_RUNTIME_POLICY}
        self.assertEqual(a.audit(self.public(version=v, edit=valid))["static"], "PASS")
        for n in ("php.ini", ".user.ini", "PHP.INI", ".USER.INI"):
            r = a.audit(self.public(version=v, extra={n: b"host setting"}, edit=valid))
            self.assertIn("PUBLIC_HOST_SETTINGS_IN_PAYLOAD", r["errors"])
        self.assertEqual(a.audit(self.public(version="3.0.0-g3.6-workspace.35jo-historical"))["static"], "PASS")

    def test_new_clean_requires_exact_identity(self):
        v = "3.0.0-g3.6-workspace.35jp-universal-qa"
        code = b"<?php class Candidate {}"
        files = {
            ".htaccess": b"RewriteEngine On\n",
            "VERSION.txt": (v + "\n").encode(),
            "index.php": b"<?php", "setup/index.php": b"<?php",
            "setup/api.php": b"<?php", "bootstrap.php": b"<?php",
            "src/Emergency/PublicUpdateService.php": b"<?php class Stable {}",
            "src/Update/EmergencyOwnerCandidate.php": code,
            "src/Update/emergency-owner-v1.json": j({"release_version": v, "sha256": a.sha(code)}),
        }
        def inspect():
            return a.audit(self.save(zip_bytes(files)), expected_kind="public-clean")
        self.assertIn("PUBLIC_CLEAN_FIRST_UPDATE_IDENTITY_REQUIRED", inspect()["errors"])
        protected = {"src/Emergency/PublicUpdateService.php": files["src/Emergency/PublicUpdateService.php"]}
        managed = {n: b for n, b in files.items() if n not in protected}
        identity = {"format": "sokna-public-clean-install-identity-v1",
                    "component": "public-edge", "version": v,
                    "managed_tree_policy": a.PUBLIC_RUNTIME_POLICY,
                    "files": rows(managed), "protected_files": rows(protected),
                    "managed_tree_sha256": a.tree({k: (a.sha(b), len(b)) for k, b in managed.items()})}
        files["tools/clean-install-identity-v1.json"] = j(identity)
        self.assertEqual(inspect()["static"], "PASS")
        for n in ("php.ini", ".user.ini", "PHP.INI"):
            files[n] = b"host setting"
            self.assertIn("PUBLIC_HOST_SETTINGS_IN_CLEAN", inspect()["errors"])
            del files[n]
        files["index.php"] = b"<?php // drift"
        self.assertIn("MANIFEST_FILE_HASH_OR_SIZE_MISMATCH", inspect()["errors"])
        files["index.php"] = managed["index.php"]
        files["src/Emergency/PublicUpdateService.php"] = b"<?php // owner drift"
        self.assertIn("MANIFEST_FILE_HASH_OR_SIZE_MISMATCH", inspect()["errors"])


if __name__ == "__main__":
    unittest.main(verbosity=2)
