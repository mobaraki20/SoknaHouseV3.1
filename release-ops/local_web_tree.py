"""Static Local Clean Web Tree adapter; never grants release or host acceptance."""
import hashlib
import json
import re

META = {"resources/build-provenance.json", "resources/release-identity-v1.json"}
REQUIRED = META | {"VERSION.txt", "bootstrap.php", "public/index.php",
                   "public/setup/index.php", "public/setup/api.php",
                   "resources/local-managed-files-v1.json"}


def check_local_web_tree(z, actual, result):
    result["kind"] = "local-clean"
    def fail(code):
        if code not in result["errors"]:
            result["errors"].append(code)
    def gap(code):
        if code not in result["not_proven"]:
            result["not_proven"].append(code)
    def obj(name):
        if z.getinfo(name).file_size > 4 * 1024 * 1024:
            raise ValueError("WEB_TREE_METADATA_SIZE")
        d = json.loads(z.read(name).decode("utf-8"))
        if not isinstance(d, dict):
            raise ValueError("WEB_TREE_METADATA_TYPE")
        return d
    gap("LOCAL_WEB_TREE_STATIC_ONLY_NATIVE_QUALIFICATION_REQUIRED")
    if not REQUIRED.issubset(actual):
        fail("LOCAL_WEB_TREE_REQUIRED_FILES_MISSING")
        return {}, actual, []
    if any(p in {"manifest.json", "sokna-install-manifest.json", "release-set.json", "config.php", "install.lock", "public/config.php"}
           or p.startswith(("storage/", "var/", "data/", ".git/")) for p in actual):
        fail("LOCAL_WEB_TREE_PRIVATE_STATE_OR_AMBIGUOUS_LAYOUT")
    inv = obj("resources/local-managed-files-v1.json")
    files = inv.get("files")
    if (inv.get("format") != "sokna-local-managed-files-v1" or inv.get("schema_version") != 1
            or not isinstance(files, list) or not all(isinstance(p, str) for p in files)
            or sorted(files) != sorted(actual)):
        fail("LOCAL_WEB_TREE_INVENTORY_MISMATCH")
    identity = obj("resources/release-identity-v1.json")
    prov = obj("resources/build-provenance.json")
    version = z.read("VERSION.txt").decode("utf-8").strip()
    result["version"] = version
    if (not version or identity.get("format") != "sokna-release-component-identity-v1"
            or identity.get("schema_version") != 1 or identity.get("component") != "local"
            or identity.get("version") != version or prov.get("version") != version
            or prov.get("format") != "sokna-build-provenance-v1"
            or not identity.get("release_set_id") or identity.get("release_set_id") != prov.get("release_set_id")):
        fail("LOCAL_WEB_TREE_IDENTITY_MISMATCH")
    source = identity.get("source") or {}
    canonical = {p: v for p, v in actual.items() if p not in META}
    digest = hashlib.sha256("".join(p + "\0" + str(v[1]) + "\0" + v[0] + "\n"
                                    for p, v in sorted(canonical.items())).encode()).hexdigest()
    if (source.get("digest_excludes") is None or sorted(source["digest_excludes"]) != sorted(META)
            or source.get("managed_file_count") != len(actual)
            or source.get("canonical_file_count") != len(canonical)
            or source.get("canonical_tree_sha256") != digest):
        fail("LOCAL_WEB_TREE_CANONICAL_DIGEST_MISMATCH")
    pin = prov.get("consolidated_source_sha256")
    # The 231hd/he producer wrote an exact SHA-pinned QA reference using
    # a different literal prefix. Accept that exact historical grammar,
    # never arbitrary suffix/prefix text and never a different digest.
    ref = source.get("source_ref")
    # The exact historical 231hb origin was produced with a scoped-delta
    # reference. Recognize only that immutable Web archive and its exact pin;
    # this neither accepts other historical grammars nor qualifies installation.
    hb_origin_ref = (
        result.get("sha256") == "0540869b0827145b712c012497134ac5ec6884a12725cb30c3d15cab7788ee0d"
        and version == "3.0.0-g6.2-workspace.231hb-local-toast-preferences-qa-20261202"
        and pin == "37e135a0d318db6fa0305f90f9b683524eb52975574bf95c3d4761a1b4341db1"
        and ref == "Exact 231ha + scoped delta SHA256:" + pin)
    if (not isinstance(pin, str) or not re.fullmatch(r"[a-f0-9]{64}", pin)
            or not isinstance(ref, str)
            or not (ref.startswith("SHA256:" + pin + " ")
                    or ref == "Exact cumulative QA source SHA256:" + pin
                    or hb_origin_ref)):
        fail("LOCAL_WEB_TREE_SOURCE_PIN_MISMATCH")
    imports = re.findall(r'''require_once\s+__DIR__\s*\.\s*['"]/([^'"]+)['"]''', z.read("bootstrap.php").decode("utf-8"))
    if any(p not in actual for p in imports):
        fail("LOCAL_WEB_TREE_BOOTSTRAP_DEPENDENCIES_MISSING")
    gap("LOCAL_WEB_TREE_SOURCE_AUTHORITY_REQUIRES_INDEPENDENT_PINNED_ARCHIVE")
    return identity, actual, []
