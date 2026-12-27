#!/usr/bin/env python3
"""Source contract: handoff returns before the installed Emergency route is read."""
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
source = (ROOT / "apps/public/src/Update/RoutinePublicUpdateService.php").read_text(encoding="utf-8")
entry = (ROOT / "apps/public/src/Update/TransitionBrowserEntry.php").read_text(encoding="utf-8")
emergency = (ROOT / "apps/public/emergency-next.php").read_text(encoding="utf-8")

def need(ok, message):
    if not ok:
        raise SystemExit("FAIL: " + message)

handoff_start = source.index("public function handoffFirstHopFiles(")
handoff_end = source.index("private function firstHopCommitEvidence(", handoff_start)
handoff = source[handoff_start:handoff_end]
need("firstHopProbeInstalledOwner" not in handoff,
     "handoff must not self-request Emergency while holding the exclusive lifecycle lease.")
need("firstHopMixedInventory(" in handoff and "$this->healthCheck();" in handoff,
     "handoff must still verify the exact target inventory and health before returning.")
pending = handoff.index("$s['activation_journal']['phase']='pending_external_verification';")
need(handoff.index("firstHopMixedInventory(") < handoff.index("$this->healthCheck();") < pending,
     "exact target and health must be verified before pending external handoff is persisted.")
need("'commit_url'=>$j['first_hop_web_fence']['base_path'].'/emergency.php?ui=managed'" in handoff,
     "handoff must return the existing installed-owner URL.")

# The new request is made by the browser only after the handoff response exits.
need("if(j.code==='first_hop_handoff_ready'||j.code==='first_hop_commit_ready')" in entry,
     "browser must enter installed-owner verification only after handoff response.")
need("let view=await consoleRequest('',{},deadline);" in entry,
     "browser must perform a fresh read-only GET to the installed Emergency owner.")
need("for(let attempt=0;attempt<30;attempt++)" in entry and "if(!e.transient||attempt===29||Date.now()>=deadline)throw e;" in entry,
     "browser must use the finite handoff budget, reconcile each transient POST through a fresh GET, and fail closed at the final attempt.")
need("if([502,503,504].includes(r.status))" in entry and "await sleep(1500)" in entry,
     "browser must poll transient maintenance responses without replaying POSTs.")
need("action=\"?ui=managed&amp;action=login\"" in emergency and 'id="emergency_password"' in emergency,
     "the existing managed Emergency login view remains the owner surface.")
need("basename($reqPath)!=='emergency.php'" in emergency,
     "the side-by-side Emergency implementation remains inaccessible by direct URL.")
print("PASS: handoff releases the shared lifecycle lease before the browser verifies the existing Emergency owner.")
