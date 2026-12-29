#!/usr/bin/env python3
"""Guard the Public status response against hashing the same live tree twice."""
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
routine = (ROOT / "apps/public/src/Update/RoutinePublicUpdateService.php").read_text()
adapter = (ROOT / "apps/public/src/Http/EmergencyLocalHttpAdapter.php").read_text()

assert "public function snapshot(?string $verifiedManagedTree=null): array" in routine
assert "return $this->snapshotFromState($this->state(),$verifiedManagedTree);" in routine
assert "private function snapshotFromState(array $s,?string $verifiedManagedTree=null): array" in routine
assert "($verified?$verifiedManagedTree:$this->managedTreeDigest())" in routine
assert "public function externalEmergencyReconciliationPending(): bool" in routine
assert "$routine->externalEmergencyReconciliationPending()" in adapter
assert "$routine->reconcileExternalEmergencyActivation($actor)" in adapter
assert "$verifiedTree=is_string($reconcile['managed_tree_sha256']??null)?$reconcile['managed_tree_sha256']:null;" in adapter
assert "'routine_update'=>$routine->snapshot($verifiedTree)" in adapter
print("PASS: Public update status reuses the already verified managed-tree digest.")
