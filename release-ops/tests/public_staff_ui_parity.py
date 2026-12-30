#!/usr/bin/env python3
from __future__ import annotations
import argparse, hashlib, json
from pathlib import Path
def sha(b: bytes) -> str:
    return hashlib.sha256(b).hexdigest()
def fail(s: str) -> None:
    raise SystemExit("FAIL: " + s)
def main() -> None:
    p=argparse.ArgumentParser()
    p.add_argument("--local-root",type=Path,required=True)
    p.add_argument("--public-root",type=Path,required=True)
    a=p.parse_args()
    l=a.local_root/"apps"/"local"; q=a.public_root/"apps"/"public"
    lm=(l/"resources"/"SHARED_STAFF_UI_MANIFEST.json").read_bytes()
    pm=(q/"resources"/"SHARED_STAFF_UI_MANIFEST.json").read_bytes()
    if lm!=pm: fail("Local/Public shared UI manifests differ")
    m=json.loads(lm); files=m.get("files",[]); exceptions=m.get("host_exceptions",[])
    if len(files)!=21 or len(exceptions)!=16: fail(f"manifest counts changed: {len(files)}/{len(exceptions)}")
    ledger=[]
    for e in files:
        x=(l/e["local_path"]).read_bytes(); y=(q/e["public_path"]).read_bytes()
        if x!=y: fail("shared bytes differ: "+e["local_path"])
        h=sha(x)
        if h!=e["sha256"] or len(x)!=int(e["size"]): fail("shared hash/size mismatch: "+e["local_path"])
        ledger.append((e["local_path"],h))
    payload="".join(k+"\0"+v+"\n" for k,v in sorted(ledger)).encode("utf-8")
    if sha(payload)!=m.get("artifact_sha256"): fail("shared ledger hash mismatch")
    for e in exceptions:
        if e.get("local_path"):
            x=(l/e["local_path"]).read_bytes()
            if sha(x)!=e["local_sha256"] or len(x)!=int(e["local_size_bytes"]): fail("Local exception mismatch: "+e["local_path"])
        if e.get("public_path"):
            x=(q/e["public_path"]).read_bytes()
            if sha(x)!=e["public_sha256"] or len(x)!=int(e["public_size_bytes"]): fail("Public exception mismatch: "+e["public_path"])
    for app,name in ((l,"Local"),(q,"Public")):
        hall=(app/"resources"/"shared-staff-ui"/"hall-workspace.php").read_text(encoding="utf-8")
        if hall.count('class="sc-panel-title-inline"')<4 or "وضعیت زنده میزها</p>" not in hall: fail(name+" hall titles not inline")
        for t in ("سالن و میزها","منتظر تأیید","در سرویس","میزهای آزاد"):
            if t not in hall: fail(name+" hall title missing: "+t)
        css_path=(app/"public"/"assets"/"product-ui.css") if name=="Local" else (app/"assets"/"product-ui.css")
        css=css_path.read_text(encoding="utf-8")
        if ".sc-hall-section-head>div.sc-panel-title-inline" not in css: fail(name+" hall heading CSS missing")
        if "border-inline-start:1px solid var(--sc-page-rule)" not in css or "text-overflow:ellipsis" not in css: fail(name+" hall title divider/one-line layout missing")
        shell=(app/"src"/"UI"/"ProductShell.php").read_text(encoding="utf-8")
        if "'.($safeSubtitle!==''?'<p>'.$safeSubtitle.'</p>':'')" not in shell: fail(name+" page subtitle not inline")
        if '<details class="sc-page-help" data-page-help>' in shell: fail(name+" header help popover remains")
        if name=="Public":
            if "return $product!==''?$product:'—';" not in shell: fail("Public visible product version is not strictly three-part")
            if "sokna-build" not in shell or "data-build-version" not in shell: fail("Public hidden build identity metadata is missing")
    report_php=(q/"resources"/"shared-staff-ui"/"reports-workspace.php").read_text(encoding="utf-8")
    for token in ('aria-label="بخش‌های گزارش"','id="report-range-from"','id="report-range-to"','data-report-date-error="from"','data-report-date-error="to"','id="report-current-title"','id="report-current-description"'):
        if token not in report_php: fail("Public report markup missing: "+token)
    report_js=(q/"assets"/"reports-workspace.js").read_text(encoding="utf-8")
    for token in ("function validateReportRange()","function syncReportDateA11y()","function rangeValuesValid(","syncReportDateA11y();"):
        if token not in report_js: fail("Public report date validation/accessibility missing: "+token)
    ld=(l/"public"/"assets"/"staff-app"/"data-panels.js").read_bytes()
    pd=(q/"assets"/"staff-app"/"data-panels.js").read_bytes()
    if ld!=pd or b"sc-subscriber-row" not in ld or b"sc-subscriber-card" in ld: fail("customer-list renderer parity failed")
    js=(l/"public"/"assets"/"system-diagnostics.js").read_text(encoding="utf-8")
    if "maintenanceCompletedKey" in js: fail("Local completion notice remains persistent")
    if "publicShortVersion" in js or "node.textContent=visible" not in js or "return m?m[1]:'—'" not in js: fail("Local Public version badge does not enforce three-part product version")
    if "publicBuildCode" in js or "data-public-build-version" in js or "build.textContent=code" in js: fail("Local Public internal build identifier remains visible")
    update_html=(l/"public"/"system"/"index.php").read_text(encoding="utf-8")
    if "data-public-build-version" in update_html: fail("Local Public build identifier markup remains visible")
    local_shell=(l/"src"/"UI"/"ProductShell.php").read_text(encoding="utf-8")
    if "return preg_match('/^v?(\\d+\\.\\d+\\.\\d+)(?:$|[-+])/',$version,$semver)===1?(string)$semver[1]:'—';" not in local_shell: fail("Local shell does not enforce three-part product version")
    if "data-shell-version title=\"'.$displayVersion.'\"" not in local_shell: fail("Local version tooltip exposes internal build metadata")
    connections=(l/"public"/"assets"/"connections-workspace.js").read_text(encoding="utf-8")
    if "return sem?sem[1]:'—'" not in connections or "workspace." in connections: fail("Local connections version label is not strictly three-part")
    if "version.title=err?'نسخه زنده تأیید نشده است.':shortVersion(p.version)" not in connections: fail("Local connections tooltip exposes internal build metadata")
    if "نسخهٔ فعال ${shortVersion(active)} با موفقیت نصب و تأیید شد." in js: fail("Local success confirmation is still displayed after completion")
    if "host.hidden=true;message.textContent='';" not in js: fail("Local completion progress panel is not cleared after successful install")
    php=(l/"src"/"Domain"/"System"/"SystemDiagnosticsService.php").read_text(encoding="utf-8")
    upd=(l/"src"/"Domain"/"Update"/"ComponentUpdateCenterService.php").read_text(encoding="utf-8")
    if "private static function authoritativePublicVersion" not in php or "self::authoritativePublicVersion" not in php: fail("authoritative Public version resolver missing")
    if "private static function authoritativeOwnerVersion" not in upd or "self::authoritativeOwnerVersion" not in upd: fail("update-center active version resolver missing")
    print("PASS: 21 shared files byte-identical; 16 current host exceptions hash-verified; Local/Public page and hall titles aligned; customer list renderer shared; Public build version authoritative; Local success notice transient.")
if __name__=="__main__":
    main()
