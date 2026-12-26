#!/usr/bin/env python3
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "release-ops"))
import factory  # noqa: E402

PNG = b"\x89PNG\r\n\x1a\n" + b"fixture"
BASE = {
    "factory-build-receipt.json": b"{}",
    "factory-result.json": b"{}",
    "receipt.json": b"{}",
    "installed-hall.png": PNG,
}

def rejects(members, expected):
    try:
        factory.validate_local_clean_native_receipt_members(members)
    except ValueError as exc:
        assert str(exc) == expected, (str(exc), expected)
        return
    raise AssertionError("expected rejection: " + expected)

# Legacy R11/R12 receipt layout remains valid.
assert factory.validate_local_clean_native_receipt_members(dict(BASE)) is True
# R14's additional editor screenshot is accepted only as a valid bounded PNG.
r14 = dict(BASE, **{"schedule-editor.png": PNG})
assert factory.validate_local_clean_native_receipt_members(r14) is True
# Unknown members and malformed screenshots remain fail-closed.
rejects(dict(BASE, **{"unexpected.txt": b"x"}), "CLEAN_NATIVE_RECEIPT_LAYOUT")
rejects(dict(BASE, **{"schedule-editor.png": b"not-a-png"}), "CLEAN_NATIVE_RECEIPT_SCREENSHOT_INVALID")
rejects({k:v for k,v in BASE.items() if k != "receipt.json"}, "CLEAN_NATIVE_RECEIPT_LAYOUT")
# Exact R15B admin guest preview screenshot is the only new accepted name.
assert factory.validate_local_clean_native_receipt_members(dict(BASE, **{"guest-theme-preview.png": PNG})) is True
rejects(dict(BASE, **{"guest-theme-preview.png": b"not-a-png"}), "CLEAN_NATIVE_RECEIPT_SCREENSHOT_INVALID")
rejects(dict(BASE, **{"guest-theme-preview.png": PNG + bytes(4 * 1024 * 1024)}), "CLEAN_NATIVE_RECEIPT_SCREENSHOT_INVALID")
# R15DQA original receipt adds seven known screenshot names, not an unrestricted extension rule.
r15dqa_names = ('guest-banner-manual-controls.png', 'preparation-carryover-close.png',
    'preparation-carryover-real-checkout.png', 'preparation-carryover-open-guard.png',
    'preparation-newest-first.png', 'reports-top-pagination.png', 'subscriber-archive.png')
r15dqa = dict(BASE, **{name: PNG for name in r15dqa_names})
assert factory.validate_local_clean_native_receipt_members(r15dqa) is True
rejects(dict(r15dqa, **{"unknown.png": PNG}), "CLEAN_NATIVE_RECEIPT_LAYOUT")
for name in (*r15dqa_names, "installed-hall.png"):
    rejects(dict(r15dqa, **{name: b"bad"}), "CLEAN_NATIVE_RECEIPT_SCREENSHOT_INVALID")
    rejects(dict(r15dqa, **{name: PNG + bytes(4 * 1024 * 1024)}), "CLEAN_NATIVE_RECEIPT_SCREENSHOT_INVALID")
print("PASS local clean native receipt layout: 26/26")
