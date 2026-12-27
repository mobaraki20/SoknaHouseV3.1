#!/usr/bin/env python3
"""Static contract: Local and Public Emergency must share one Public update engine."""
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
read = lambda rel: (ROOT / rel).read_text(encoding="utf-8")
bootstrap = read("apps/public/src/Core/Bootstrap.php")
local = read("apps/public/src/Http/EmergencyLocalHttpAdapter.php")
bridge = read("apps/public/src/Update/IndependentEmergencyRoutineBridge.php")
routine = read("apps/public/src/Update/RoutinePublicUpdateService.php")
emergency = read("apps/public/emergency.php")
kernel = read("apps/public/src/Http/PublicHttpKernel.php")

def need(condition, message):
    if not condition:
        raise SystemExit("FAIL: " + message)

need("private ?RoutinePublicUpdateService $routinePublicUpdateService = null;" in bootstrap,
     "Bootstrap must own one cached shared updater.")
need("if($this->routinePublicUpdateService!==null)return $this->routinePublicUpdateService;" in bootstrap,
     "Bootstrap must return the same updater instance.")
need("return $this->routinePublicUpdateService=RoutinePublicUpdateService::fromInstallation(" in bootstrap,
     "Bootstrap must construct the shared updater once from the installation.")

need("$routine=$this->core->routinePublicUpdates();" in local,
     "Local adapter must obtain the Bootstrap shared updater.")
for route in (
    "/api/v1/local/update/v3/upload/start",
    "/api/v1/local/update/v3/upload/chunk",
    "/api/v1/local/update/v3/upload/finish",
    "/api/v1/local/update/v3/activate",
    "/api/v1/local/update/v3/commit",
    "/api/v1/local/update/v3/rollback",
):
    need(route in local, "Missing existing Local v3 route: " + route)
need("method_exists($routine,'supportsStrictMultiBaselineV1')" in local,
     "Local v3 must reject an old/unqualified owner.")
need("$routine->finishUpload((string)($body['upload_id']??''),$actor,$strictV3)" in local,
     "Local finish must preserve strict v3 package admission.")
need("$routine->activateStaged($actor)" in local and "$routine->commitActivation($actor,null,$strictV3,$expected)" in local,
     "Local activate/commit must use the shared updater.")

finish_start = routine.index("public function finishUpload(")
stage_start = routine.index("public function stageUploadedDeltaZip(", finish_start)
finish = routine[finish_start:stage_start]
stage_end = routine.index("public function activateStaged(", stage_start)
stage = routine[stage_start:stage_end]
need("$this->stageUploadedDeltaZip($part,$actor,$requireStrictMultiBaseline)" in finish,
     "Local upload finish must converge on stageUploadedDeltaZip.")
need("$this->verifyZip($zipPath)" in stage and "$this->assertBaseline($m)" in stage,
     "Shared stage must verify package bytes and its declared baseline.")

need("$bootstrap->routinePublicUpdates()" in emergency,
     "Emergency must receive Bootstrap's shared updater.")
need("$this->routine->stageUploadedDeltaZip($path, 'emergency:'.$actor, true)" in bridge,
     "Emergency stage must use the same strict shared stage method.")
need("$this->routine->activateStaged('emergency:'.$actor)" in bridge,
     "Emergency activation must use the same lifecycle engine.")
need("$this->routine->commitActivation('emergency:'.$actor" in bridge,
     "Emergency commit must use the same lifecycle engine.")
need("stageUploadedZip(" in emergency and "activateStaged(" in emergency and "commitPending(" in emergency,
     "Existing Emergency UI must retain stage/activate/commit actions.")

need("new EmergencyLocalHttpAdapter($this->core)" in kernel,
     "PublicHttpKernel must retain the existing Local adapter.")
need(not (ROOT / "apps/public/routine.php").exists(),
     "A third Routine UI file must not be added.")
need(not (ROOT / "apps/public/routine-update.php").exists(),
     "A third Routine update UI file must not be added.")
print("PASS: Local and Emergency share one cached Public updater, exact ZIP admission, and lifecycle engine; no third Routine UI.")
