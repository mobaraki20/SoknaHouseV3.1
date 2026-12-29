#!/usr/bin/env python3
"""Guard the Local Public probe timeout and distinguish product version from build ID."""
from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[2]
api = (ROOT / "apps/local/public/system/api.php").read_text()
js = (ROOT / "apps/local/public/assets/system-diagnostics.js").read_text()

assert "$core->publicEdgePublisher()->updateStatus(15)" in api
assert "function publicBuildCode(v)" in js
assert "node.textContent=shortVersion(raw)" in js
assert "build.textContent=code?'ساخت '+code:''" in js
assert "build.hidden=!code" in js
assert "function shortVersion(v)" in js
print("PASS: Public probe has a 15-second async budget and shows product/build identity separately.")
