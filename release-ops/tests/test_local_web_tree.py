"""Self-contained Web Tree contract tests, independent of expiring Actions artifacts."""
import hashlib
import json
import pathlib
import sys
import tempfile
import unittest
import zipfile

sys.path.insert(0,str(pathlib.Path(__file__).resolve().parents[1]))
from audit import audit
from local_web_tree import META

H=lambda b:hashlib.sha256(b).hexdigest()
J=lambda d:json.dumps(d,sort_keys=True).encode()

def fixture():
    version="3.0.0-g6.2-workspace.231zz-synthetic-qa"
    release="local-synthetic-qa"
    pin="b"*64
    d={"VERSION.txt":(version+"\n").encode(),
       "bootstrap.php":b"<?php require_once __DIR__ . '/src/Core.php';",
       "src/Core.php":b"<?php // synthetic",
       "public/index.php":b"<?php // synthetic",
       "public/setup/index.php":b"<?php // synthetic",
       "public/setup/api.php":b"<?php // synthetic"}
    inv="resources/local-managed-files-v1.json"
    d[inv]=J({"format":"sokna-local-managed-files-v1","schema_version":1,
              "files":sorted(set(d)|set(META)|{inv})})
    digest=H("".join(p+"\0"+str(len(v))+"\0"+H(v)+"\n" for p,v in sorted(d.items())).encode())
    d["resources/build-provenance.json"]=J({"format":"sokna-build-provenance-v1","version":version,"release_set_id":release,"consolidated_source_sha256":pin})
    d["resources/release-identity-v1.json"]=J({"format":"sokna-release-component-identity-v1","schema_version":1,"component":"local","version":version,"release_set_id":release,"source":{"digest_excludes":sorted(META),"managed_file_count":len(d)+1,"canonical_file_count":len(d)-1,"canonical_tree_sha256":digest,"source_ref":"SHA256:"+pin+" synthetic QA"}})
    return d

class LocalWebTreeTest(unittest.TestCase):
    def inspect(self,d,kind="local-clean"):
        with tempfile.TemporaryDirectory() as t:
            p=pathlib.Path(t)/"fixture.zip"
            with zipfile.ZipFile(p,"w",zipfile.ZIP_DEFLATED) as z:
                for n,b in d.items():z.writestr(n,b)
            return audit(p,expected_kind=kind)
    def test_explicit_valid(self):
        r=self.inspect(fixture())
        self.assertEqual(r["static"],"PASS",r["errors"])
        self.assertFalse(r["release_authorized"])
        self.assertIn("LOCAL_WEB_TREE_SOURCE_AUTHORITY_REQUIRES_INDEPENDENT_PINNED_ARCHIVE",r["not_proven"])
    def test_auto_does_not_guess(self):
        self.assertEqual(self.inspect(fixture(),"auto")["static"],"FAIL")
    def test_altered_payload(self):
        d=fixture();d["public/index.php"]=b"changed"
        self.assertIn("LOCAL_WEB_TREE_CANONICAL_DIGEST_MISMATCH",self.inspect(d)["errors"])
    def test_extra_file(self):
        d=fixture();d["extra.php"]=b"x"
        self.assertIn("LOCAL_WEB_TREE_INVENTORY_MISMATCH",self.inspect(d)["errors"])
    def test_missing_setup(self):
        d=fixture();del d["public/setup/api.php"]
        self.assertIn("LOCAL_WEB_TREE_REQUIRED_FILES_MISSING",self.inspect(d)["errors"])
    def test_private_state(self):
        d=fixture();d["storage/private.json"]=b"{}"
        self.assertIn("LOCAL_WEB_TREE_PRIVATE_STATE_OR_AMBIGUOUS_LAYOUT",self.inspect(d)["errors"])
    def test_false_source_pin(self):
        d=fixture();n="resources/build-provenance.json";p=json.loads(d[n]);p["consolidated_source_sha256"]="c"*64;d[n]=J(p)
        self.assertIn("LOCAL_WEB_TREE_SOURCE_PIN_MISMATCH",self.inspect(d)["errors"])
    def test_wrong_version(self):
        d=fixture();d["VERSION.txt"]=b"wrong"
        self.assertIn("LOCAL_WEB_TREE_IDENTITY_MISMATCH",self.inspect(d)["errors"])

    def test_exact_cumulative_qa_pin(self):
        d=fixture();n="resources/release-identity-v1.json";i=json.loads(d[n])
        i["source"]["source_ref"]="Exact cumulative QA source SHA256:"+"b"*64;d[n]=J(i)
        r=self.inspect(d)
        self.assertEqual(r["static"],"PASS",r["errors"])
        self.assertFalse(r["release_authorized"])
        self.assertIn("LOCAL_WEB_TREE_SOURCE_AUTHORITY_REQUIRES_INDEPENDENT_PINNED_ARCHIVE",r["not_proven"])
    def test_cumulative_qa_pin_mismatch_and_ambiguous_suffix(self):
        for ref in ("Exact cumulative QA source SHA256:"+"c"*64,
                    "Exact cumulative QA source SHA256:"+"b"*64+" suffix",
                    "prefix Exact cumulative QA source SHA256:"+"b"*64):
            d=fixture();n="resources/release-identity-v1.json";i=json.loads(d[n])
            i["source"]["source_ref"]=ref;d[n]=J(i)
            self.assertIn("LOCAL_WEB_TREE_SOURCE_PIN_MISMATCH",self.inspect(d)["errors"])
