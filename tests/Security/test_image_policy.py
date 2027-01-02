import datetime as dt
import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "tools"))
import check_image_vulns as policy  # noqa: E402


def base_report(*results):
    return {
        "SchemaVersion": 2,
        "CreatedAt": "2026-12-30T00:00:00Z",
        "Trivy": {"Version": "0.77.0"},
        "ArtifactName": "mirvmon:test",
        "ArtifactType": "container_image",
        "Metadata": {"OS": {"Family": "debian", "Name": "13.8"}},
        "Results": list(results),
    }


def result_with(*vulnerabilities, target="mirvmon:test (debian 13.8)"):
    return {
        "Target": target,
        "Class": "os-pkgs",
        "Type": "debian",
        "Vulnerabilities": list(vulnerabilities),
    }


def vulnerability(
    vuln_id,
    *,
    pkg="libxml2",
    version="1.0",
    fixed="",
    severity="HIGH",
    status="affected",
    purl=None,
):
    item = {
        "VulnerabilityID": vuln_id,
        "PkgName": pkg,
        "InstalledVersion": version,
        "FixedVersion": fixed,
        "Severity": severity,
        "Status": status,
    }
    if purl:
        item["PkgIdentifier"] = {"PURL": purl}
    return item


def report_with(*vulnerabilities):
    return base_report(result_with(*vulnerabilities))


def exc_entry(vuln_id, purls, *, paths=None, expired_at="2027-06-30"):
    entry = {
        "id": vuln_id,
        "purls": list(purls),
        "paths": list(paths or []),
        "expired_at": expired_at,
        "statement": (
            f"{vuln_id} is unfixable in the supported baseline. "
            "Evidence: https://security-tracker.debian.org/tracker/"
        ),
    }
    return ("vulnerabilities", entry)


class ReportValidationTests(unittest.TestCase):
    def test_valid_empty_report_passes(self):
        self.assertEqual(policy.evaluate_report(base_report(), set())[0], [])

    def test_corrupted_reports_are_rejected(self):
        invalid = [
            {},
            {**base_report(), "SchemaVersion": 1},
            {**base_report(), "SchemaVersion": True},
            {**base_report(), "CreatedAt": ""},
            {**base_report(), "Trivy": {}},
            {**base_report(), "ArtifactName": ""},
            {**base_report(), "ArtifactType": ""},
            {**base_report(), "Metadata": []},
            {**base_report(), "Results": {}},
            base_report({"Target": "", "Class": "os-pkgs", "Type": "debian"}),
            base_report(
                {
                    "Target": "x",
                    "Class": "os-pkgs",
                    "Type": "debian",
                    "Vulnerabilities": [{"VulnerabilityID": "CVE-2026-1"}],
                }
            ),
            base_report(
                result_with(vulnerability("CVE-2026-1", severity="BOGUS"))
            ),
            base_report(
                result_with(
                    {
                        **vulnerability("CVE-2026-1"),
                        "InstalledVersion": 1,
                    }
                )
            ),
        ]
        for report in invalid:
            with self.subTest(report=report):
                with self.assertRaises(ValueError):
                    policy.evaluate_report(report, set())


class PolicyEvaluationTests(unittest.TestCase):
    def setUp(self):
        self.kev_ids = {"CVE-2026-6653", "CVE-2024-0001"}

    def test_fixable_high_and_critical_block_without_exception(self):
        report = report_with(
            vulnerability(
                "CVE-2026-6653", severity="CRITICAL", fixed="1.1", status="fixed"
            ),
            vulnerability(
                "CVE-2026-86138", fixed="1.1", status="fixed"
            ),
        )
        failures, stats = policy.evaluate_report(report, self.kev_ids)
        self.assertEqual(stats["fixed_high_critical"], 2)
        self.assertTrue(any("fixable CRITICAL CVE-2026-6653" in f for f in failures))
        self.assertTrue(any("fixable HIGH CVE-2026-86138" in f for f in failures))

    def test_fixable_findings_require_path_scoped_compatibility_exception(self):
        report = report_with(
            vulnerability(
                "CVE-2024-24790",
                pkg="stdlib",
                version="v1.20.14",
                fixed="1.21.11",
                severity="CRITICAL",
                status="fixed",
                purl="pkg:golang/stdlib@v1.20.14",
            )
        )
        report["Results"][0]["Target"] = (
            "app/agent-dist/mirvmon-agent-windows-legacy-amd64.exe"
        )
        report["Results"][0]["Class"] = "lang-pkgs"
        report["Results"][0]["Type"] = "gobinary"
        unscoped = exc_entry("CVE-2024-24790", ["pkg:golang/stdlib@v1.20.14"])
        failures, _ = policy.evaluate_report(report, self.kev_ids, [unscoped])
        self.assertTrue(any("path-scoped" in f for f in failures))

        scoped = exc_entry(
            "CVE-2024-24790",
            ["pkg:golang/stdlib@v1.20.14"],
            paths=["app/agent-dist/mirvmon-agent-windows-legacy-amd64.exe"],
        )
        failures, stats = policy.evaluate_report(report, self.kev_ids, [scoped])
        self.assertEqual(failures, [])
        self.assertEqual(stats["excepted_fixed"], 1)

    def test_wrong_path_does_not_cover_fixable_finding(self):
        report = report_with(
            vulnerability(
                "CVE-2024-24790",
                pkg="stdlib",
                version="v1.20.14",
                fixed="1.21.11",
                severity="CRITICAL",
                status="fixed",
                purl="pkg:golang/stdlib@v1.20.14",
            )
        )
        scoped = exc_entry(
            "CVE-2024-24790",
            ["pkg:golang/stdlib@v1.20.14"],
            paths=["app/agent-dist/other-artifact"],
        )
        failures, _ = policy.evaluate_report(report, self.kev_ids, [scoped])
        self.assertTrue(any("fixable CRITICAL CVE-2024-24790" in f for f in failures))

    def test_unfixable_high_critical_require_exception(self):
        report = report_with(
            vulnerability(
                "CVE-2026-86138",
                purl="pkg:deb/debian/libxml2@2.13.9",
                fixed="",
                status="affected",
            )
        )
        failures, _ = policy.evaluate_report(report, self.kev_ids)
        self.assertTrue(any("unreviewed HIGH CVE-2026-86138" in f for f in failures))
        entry = exc_entry("CVE-2026-86138", ["pkg:deb/debian/libxml2"])
        failures, stats = policy.evaluate_report(report, self.kev_ids, [entry])
        self.assertEqual(failures, [])
        self.assertEqual(stats["excepted_high_critical"], 1)

    def test_fixable_low_or_medium_does_not_trigger_fixable_gate(self):
        report = report_with(
            vulnerability(
                "CVE-2026-39824",
                pkg="golang.org/x/sys",
                fixed="0.44.0",
                severity="LOW",
                status="fixed",
                purl="pkg:golang/golang.org/x/sys@v0.30.0",
            ),
            vulnerability(
                "CVE-2025-0001",
                pkg="libexample",
                fixed="1.1",
                severity="MEDIUM",
                status="fixed",
            ),
        )
        failures, stats = policy.evaluate_report(report, self.kev_ids)
        self.assertEqual(failures, [])
        self.assertEqual(stats["fixed_all"], 2)
        self.assertEqual(stats["fixed_high_critical"], 0)

    def test_kev_any_severity_fails_even_if_previously_excepted(self):
        report = report_with(
            vulnerability(
                "CVE-2024-0001",
                pkg="libexample",
                severity="LOW",
                fixed="",
                status="affected",
            )
        )
        failures, stats = policy.evaluate_report(report, self.kev_ids)
        self.assertEqual(stats["kev"], 1)
        self.assertTrue(any("KEV CVE-2024-0001 (LOW)" in f for f in failures))


class ExceptionManifestTests(unittest.TestCase):
    def write_manifest(self, text):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        path = Path(directory.name) / ".trivyignore.yaml"
        path.write_text(text, encoding="utf-8")
        return path

    def test_valid_exception_manifest_passes(self):
        path = self.write_manifest(
            "vulnerabilities:\n"
            "  - id: CVE-2026-6653\n"
            "    purls:\n"
            "      - pkg:deb/debian/libxml2\n"
            "    expired_at: 2027-06-30\n"
            '    statement: "CVE-2026-6653 has no fixed Debian trixie package. '
            'Evidence: https://security-tracker.debian.org/tracker/CVE-2026-6653"\n'
            "    paths:\n"
            "      - usr/lib/x86_64-linux-gnu/libxml2.so\n"
            "misconfigurations:\n"
            "  - id: DS-0002\n"
            "    paths:\n"
            "      - docker/Dockerfile\n"
            "    expired_at: 2027-06-30\n"
            '    statement: "Path-scoped Dockerfile exception."\n'
        )
        entries, failures, stats = policy.parse_and_validate_exceptions(
            path, dt.date(2026, 12, 30)
        )
        self.assertEqual(failures, [])
        self.assertEqual(stats, {"vulnerability_entries": 1, "misconfiguration_entries": 1})
        self.assertEqual(entries[0][1]["paths"], ["usr/lib/x86_64-linux-gnu/libxml2.so"])

    def test_expired_and_unscoped_manifests_fail(self):
        path = self.write_manifest(
            "vulnerabilities:\n"
            "  - id: CVE-2026-6653\n"
            "    purls: []\n"
            "    expired_at: 2026-12-29\n"
            '    statement: "too short"\n'
        )
        _, failures, _ = policy.parse_and_validate_exceptions(
            path, dt.date(2026, 12, 30)
        )
        combined = "\n".join(failures)
        self.assertIn("expired on 2026-12-29", combined)
        self.assertIn("must have package PURLs", combined)

    def test_unsafe_path_and_unknown_key_rejected(self):
        path = self.write_manifest(
            "vulnerabilities:\n"
            "  - id: CVE-2026-6653\n"
            "    purls:\n"
            "      - pkg:deb/debian/libxml2\n"
            "    paths:\n"
            "      - ../outside\n"
            "    allow_fixed: true\n"
            "    expired_at: 2027-06-30\n"
            '    statement: "CVE-2026-6653 evidence https://example.invalid/tracker '
            'and a sufficiently long explanation for validation."\n'
        )
        _, failures, _ = policy.parse_and_validate_exceptions(
            path, dt.date(2026, 12, 30)
        )
        combined = "\n".join(failures)
        self.assertIn("unsafe path", combined)
        self.assertIn("unsupported exception keys", combined)


class KevCatalogTests(unittest.TestCase):
    def kev_catalog(self, cves=("CVE-2026-6653",)):
        return {
            "title": "CISA Catalog of Known Exploited Vulnerabilities",
            "catalogVersion": "2026.12.29",
            "dateReleased": "2026-12-29T17:48:43.0698Z",
            "count": len(cves),
            "vulnerabilities": [{"cveID": cve} for cve in cves],
        }

    def test_kev_catalog_validation(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "kev.json"
            path.write_text(
                json.dumps(self.kev_catalog(("CVE-2026-6653", "CVE-2024-0001"))),
                encoding="utf-8",
            )
            self.assertEqual(
                policy.load_kev_ids(path), {"CVE-2026-6653", "CVE-2024-0001"}
            )
            invalid_cases = {
                "root_list": [],
                "missing_title": {
                    k: v for k, v in self.kev_catalog().items() if k != "title"
                },
                "missing_version": {
                    k: v for k, v in self.kev_catalog().items() if k != "catalogVersion"
                },
                "missing_date": {
                    k: v for k, v in self.kev_catalog().items() if k != "dateReleased"
                },
                "bool_count": {**self.kev_catalog(), "count": True},
                "str_count": {**self.kev_catalog(), "count": "1"},
                "zero_count": {**self.kev_catalog(), "count": 0, "vulnerabilities": []},
                "count_mismatch": {**self.kev_catalog(), "count": 2},
                "empty_list": {**self.kev_catalog(), "count": 1, "vulnerabilities": []},
                "bad_entry": {
                    **self.kev_catalog(),
                    "vulnerabilities": [{"cveID": "NOT-A-CVE"}],
                },
                "duplicate": {
                    **self.kev_catalog(),
                    "count": 2,
                    "vulnerabilities": [
                        {"cveID": "CVE-2026-6653"},
                        {"cveID": "CVE-2026-6653"},
                    ],
                },
            }
            for name, payload in invalid_cases.items():
                with self.subTest(case=name):
                    path.write_text(json.dumps(payload), encoding="utf-8")
                    with self.assertRaises(ValueError):
                        policy.load_kev_ids(path)
            path.write_text("", encoding="utf-8")
            with self.assertRaises(ValueError):
                policy.load_kev_ids(path)
            path.write_text("{broken", encoding="utf-8")
            with self.assertRaises(ValueError):
                policy.load_kev_ids(path)


class CliTests(unittest.TestCase):
    def test_policy_failure_blocks_promotion_command(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp_path = Path(tmp)
            kev_path = tmp_path / "kev.json"
            kev_path.write_text(
                json.dumps(
                    {
                        "title": "CISA Catalog of Known Exploited Vulnerabilities",
                        "catalogVersion": "2026.12.29",
                        "dateReleased": "2026-12-29T17:48:43.0698Z",
                        "count": 1,
                        "vulnerabilities": [{"cveID": "CVE-2026-6653"}],
                    }
                ),
                encoding="utf-8",
            )
            report_path = tmp_path / "report.json"
            report_path.write_text(
                json.dumps(
                    report_with(
                        vulnerability(
                            "CVE-2026-6653",
                            purl="pkg:deb/debian/libxml2@2.13.9",
                            fixed="1.1",
                            severity="CRITICAL",
                            status="fixed",
                        )
                    )
                ),
                encoding="utf-8",
            )
            command = (
                f"{sys.executable} {ROOT / 'tools/check_image_vulns.py'} "
                f"--report {report_path} --kev {kev_path} && echo PROMOTED"
            )
            result = subprocess.run(
                command, shell=True, capture_output=True, text=True, check=False
            )
            self.assertNotEqual(result.returncode, 0)
            self.assertNotIn("PROMOTED", result.stdout)

    def test_expired_exception_cli_fails(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / ".trivyignore.yaml"
            path.write_text(
                "vulnerabilities:\n"
                "  - id: CVE-2026-6653\n"
                "    purls:\n"
                "      - pkg:deb/debian/libxml2\n"
                "    expired_at: 2026-12-29\n"
                '    statement: "CVE-2026-6653 evidence https://example.invalid/ '
                'with a long enough explanation for the policy."\n',
                encoding="utf-8",
            )
            result = subprocess.run(
                [
                    sys.executable,
                    str(ROOT / "tools/check_image_vulns.py"),
                    "--exceptions",
                    str(path),
                    "--today",
                    "2026-12-30",
                ],
                capture_output=True,
                text=True,
                check=False,
            )
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("expired", result.stderr + result.stdout)
