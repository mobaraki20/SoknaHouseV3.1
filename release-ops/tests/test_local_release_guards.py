#!/usr/bin/env python3
"""Low-cost regression guards for Local snapshot isolation and product versioning."""
from pathlib import Path
import sys
import unittest

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "release-ops"))
from audit import local_product_version_step_valid, next_product_version


class LocalVersionPolicyTests(unittest.TestCase):
    def test_patch_increments(self):
        self.assertEqual(next_product_version("3.1.0"), "3.1.1")
        self.assertEqual(next_product_version("3.1.98"), "3.1.99")

    def test_patch_rolls_over_at_99(self):
        self.assertEqual(next_product_version("3.1.99"), "3.2.0")

    def test_owner_approved_transition_and_future_steps(self):
        self.assertTrue(local_product_version_step_valid("3.0.0-legacy", "3.1.0-build"))
        self.assertTrue(local_product_version_step_valid("3.1.0-build", "3.1.1-build"))
        self.assertTrue(local_product_version_step_valid("3.1.1-build", "3.1.2-build"))
        self.assertTrue(local_product_version_step_valid("3.1.99-build", "3.2.0-build"))
        self.assertFalse(local_product_version_step_valid("3.1.0-build", "3.1.2-build"))
        self.assertFalse(local_product_version_step_valid("3.1.99-build", "3.1.100-build"))


class LocalSnapshotIsolationTests(unittest.TestCase):
    def test_code_only_previous_target_does_not_require_database_mutation(self):
        builder = (ROOT / "release-ops/qa-local-public-field-ux-20261202/local-231hf-private-pair/build_local_qa_pair.py").read_text()
        self.assertIn("code_only_no_db_mutation", builder)
        self.assertIn("core.get('database_mutation_performed') is False and code_only_no_db_mutation", builder)
        self.assertIn("op.get('database_mutation_performed') is False and code_only_no_db_mutation", builder)

    def test_history_is_not_part_of_main_snapshot(self):
        service = (ROOT / "apps/local/src/Domain/StaffConsumption/StaffConsumptionWorkspaceService.php").read_text()
        start = service.index("public function snapshot")
        end = service.index("public function quote", start)
        self.assertNotIn("$this->historyPage", service[start:end])
        history_start = service.index("public function history(")
        history_end = service.index("public function corrections", history_start)
        self.assertIn("$this->historyPage", service[history_start:history_end])

    def test_history_load_is_independent_and_async(self):
        js = (ROOT / "apps/local/public/assets/staff-consumption-workspace.js").read_text()
        start = js.index("function resetHistoryFromSnapshot")
        end = js.index("\nfunction benefitTypeLabel", start)
        body = js[start:end]
        self.assertIn("void loadHistory()", body)
        self.assertIn("panel&&!panel.hidden&&snap", body)
        self.assertNotIn("snap.history", body)

    def test_user_visible_version_prefers_semver(self):
        shell = (ROOT / "apps/local/src/UI/ProductShell.php").read_text()
        start = shell.index("private static function displayVersion")
        end = shell.index("private static function roleLabel", start)
        body = shell[start:end]
        self.assertIn("return preg_match('/^v?(\\d+\\.\\d+\\.\\d+)(?:$|[-+])/',$version,$semver)===1?(string)$semver[1]:'—';", body)
        self.assertNotIn("workspace.", body)
        self.assertIn("data-shell-version title=\"'.$displayVersion.'\"", shell)
        for rel, anchor in [
            ("apps/local/public/assets/system-diagnostics.js","function shortVersion"),
            ("apps/local/public/assets/connections-workspace.js","const shortVersion=")
        ]:
            js = (ROOT / rel).read_text()
            start = js.index(anchor)
            # Match the actual small formatter, not a local variable name or
            # the entire remainder of the asset. Keep the semantic guard.
            import re
            import subprocess
            match = re.match(r"(?:function shortVersion\(v\)|const shortVersion=v=>)\{[^{}\n]*\}", js[start:])
            self.assertIsNotNone(match, rel)
            body = match.group(0)
            self.assertNotIn("workspace.", body)
            cases = [("3.1.10", "3.1.10"), ("3.1.10-g6.2-workspace.232c110qa-qa", "3.1.10"),
                     (" v3.1.1+build ", "3.1.1"), ("3.0.0-legacy", "3.0.0"),
                     ("workspace.232b", "—"), ("3.1", "—"), ("3.1.10junk", "—"), ("", "—")]
            import json
            script = body + ";\nconst cases=" + json.dumps(cases) + ";\n" + (
                "for(const [input,expected] of cases){"
                "if(shortVersion(input)!==expected){throw new Error(JSON.stringify([input,expected,shortVersion(input)]));}}"
            )
            subprocess.run(["node", "-e", script], check=True, capture_output=True, text=True)
        connections = (ROOT / "apps/local/public/assets/connections-workspace.js").read_text()
        self.assertIn("version.title=err?'نسخه زنده تأیید نشده است.':shortVersion(p.version)", connections)

    def test_history_optional_eligibility_is_separate_and_fail_closed(self):
        service = (ROOT / "apps/local/src/Domain/StaffConsumption/StaffConsumptionWorkspaceService.php").read_text()
        base = service.split('$sql="SELECT', 1)[1].split('$q=$this->pdo->prepare($sql)', 1)[0]
        for optional in ("FROM orders", "order_preparation_claims", "print_jobs", "settlement_record_lines", "accounting_origin"):
            self.assertNotIn(optional, base)
        self.assertIn("staff_consumption.history_eligibility_failed", service)
        self.assertIn("eligibility_unavailable", service)
        self.assertIn("private readonly Observability $observability", service)
        bootstrap = (ROOT / "apps/local/src/Core/Bootstrap.php").read_text()
        self.assertIn("$this->staffBenefitCalculation(), $this->observability", bootstrap)
        import subprocess
        result = subprocess.run(["php", str(ROOT / "release-ops/tests/test_local_staff_history_isolation.php")], capture_output=True, text=True, check=True)
        self.assertIn("PASS history remains readable", result.stdout)

    def test_history_api_reports_safe_support_id_and_sqlstate(self):
        api = (ROOT / "apps/local/public/staff-consumption/api.php").read_text()
        js = (ROOT / "apps/local/public/assets/staff-consumption-workspace.js").read_text()
        self.assertIn("staff_consumption.api_failed", api)
        self.assertIn("sql_state", api)
        self.assertIn("driver_code", api)
        self.assertIn("support_id", api)
        self.assertIn("کد پیگیری", js)
        self.assertIn("eligibility_unavailable", js)

    def test_history_load_occurs_only_when_history_tab_is_opened(self):
        js = (ROOT / "apps/local/public/assets/staff-consumption-workspace.js").read_text()
        self.assertIn('root.querySelector(\'[data-tab="history"]\')?.addEventListener', js)
        self.assertIn('panel&&!panel.hidden&&snap', js)


if __name__ == "__main__":
    unittest.main()
