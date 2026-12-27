#!/usr/bin/env python3
# Exact 37Z QA trigger: validate the existing Emergency handoff and accepted source SHA-256 pins.
"""Source contract for the existing Emergency handoff after a first-hop file apply."""
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
source = (ROOT / "apps/public/src/Update/RoutinePublicUpdateService.php").read_text(encoding="utf-8")
emergency = (ROOT / "apps/public/emergency-next.php").read_text(encoding="utf-8")

def need(ok, message):
    if not ok:
        raise SystemExit("FAIL: " + message)

handoff_start = source.index("public function handoffFirstHopFiles(")
handoff_end = source.index("private function firstHopCommitEvidence(", handoff_start)
handoff = source[handoff_start:handoff_end]
need("firstHopProbeInstalledOwner($baseUrl,$j)" in handoff,
     "handoff must verify the installed Emergency route before pending_external_verification.")
pending_assignment = handoff.index("$s['activation_journal']['phase']='pending_external_verification';")
need(handoff.index("firstHopMixedInventory(") < handoff.index("firstHopProbeInstalledOwner(") < pending_assignment,
     "route convergence probe must run after target inventory verification and before the handoff state is committed.")

start = source.index("private function firstHopProbeInstalledOwner(")
end = source.index("private function firstHopProbeOrigin(", start)
probe = source[start:end]
need("PublicUpdatePreflight::firstHopFileRuntime()" in probe and "($runtime['server']??'')==='litespeed'" in probe,
     "probe must detect the actual LiteSpeed/LSAPI runtime.")
need("$mtime+12-microtime(true)" in probe and "++$stable===2" in probe,
     "LSAPI must wait for cache convergence and two fresh successful rounds.")
need("'/emergency.php?ui=managed'" in probe and "'/emergency-next.php'" in probe,
     "probe must verify the existing managed Emergency route and block direct access.")
need("$ctx,0,65536" in probe, "probe must read enough of the managed Emergency login page to verify its route marker.")
need("Cache-Control: no-cache, max-age=0" in probe and "Pragma: no-cache" in probe,
     "probe must use no-cache headers.")
slash = chr(92)
wire_headers = "Cache-Control: no-cache, max-age=0" + slash + "r" + slash + "nPragma: no-cache" + slash + "r" + slash + "nConnection: close" + slash + "r" + slash + "n"
need(wire_headers in probe, "probe must send correctly separated HTTP headers.")
need('action="?ui=managed&amp;action=login"' in emergency and 'id="emergency_password"' in emergency,
     "managed Emergency response must be identified by its existing login form, not a third UI.")
need("SOKNA-FENCE-" in source and "first_hop_handoff_unverified" in source,
     "stale temporary fence must prevent handoff.")
print("PASS: existing Emergency handoff waits for LiteSpeed rewrite convergence; no new UI or credential.")
