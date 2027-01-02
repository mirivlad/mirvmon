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

DEFAULT_IMAGE_ID = "sha256:" + "a" * 64


def default_metadata(family="debian", name="13.8", arch="amd64", image_id=DEFAULT_IMAGE_ID):
    return {
        "OS": {"Family": family, "Name": name},
        "ImageID": image_id,
        "ImageConfig": {"architecture": arch, "os": "linux"},
    }


def target_result(target, result_class, result_type, vulnerabilities=None):
    result = {"Target": target, "Class": result_class, "Type": result_type}
    result["Vulnerabilities"] = list(vulnerabilities or [])
    return result


def core_app_results(os_vulns=None, legacy_vulns=None):
    return [
        target_result(
            "mirvmon:test (debian 13.8)",
            "os-pkgs",
            "debian",
            os_vulns,
        ),
        target_result(
            "app/agent-dist/mirvmon-agent-linux-amd64",
            "lang-pkgs",
            "gobinary",
        ),
        target_result(
            "app/agent-dist/mirvmon-agent-windows-amd64.exe",
            "lang-pkgs",
            "gobinary",
        ),
        target_result(
            "app/agent-dist/mirvmon-agent-windows-legacy-amd64.exe",
            "lang-pkgs",
            "gobinary",
            legacy_vulns,
        ),
        target_result("usr/local/bin/frankenphp", "lang-pkgs", "gobinary"),
        target_result(
            "app/vendor/composer/installed.json",
            "lang-pkgs",
            "composer-vendor",
        ),
    ]


def base_report(
    *results,
    artifact="mirvmon:test",
    metadata=None,
    artifact_type="container_image",
    created_at="2026-12-30T00:00:00Z",
):
    return {
        "SchemaVersion": 2,
        "CreatedAt": created_at,
        "Trivy": {"Version": "0.77.0"},
        "ArtifactName": artifact,
        "ArtifactType": artifact_type,
        "Metadata": default_metadata() if metadata is None else metadata,
        "Results": list(results) if results else core_app_results(),
    }


def app_report(
    os_vulns=None,
    legacy_vulns=None,
    *,
    artifact="mirvmon:test",
    metadata=None,
):
    return base_report(
        *core_app_results(os_vulns, legacy_vulns),
        artifact=artifact,
        metadata=metadata,
    )


def database_report(*, arch="amd64", artifact="timescale/test@sha256:" + "b" * 64):
    results = [
        target_result(f"{artifact} (alpine 3.24.4)", "os-pkgs", "alpine"),
        target_result("usr/local/bin/gosu", "lang-pkgs", "gobinary"),
        target_result(
            "usr/local/bin/timescaledb-parallel-copy", "lang-pkgs", "gobinary"
        ),
        target_result("usr/local/bin/timescaledb-tune", "lang-pkgs", "gobinary"),
    ]
    return {
        "SchemaVersion": 2,
        "CreatedAt": "2026-12-30T00:00:00Z",
        "Trivy": {"Version": "0.77.0"},
        "ArtifactName": artifact,
        "ArtifactType": "container_image",
        "Metadata": default_metadata("alpine", "3.24.4", arch, "sha256:" + "c" * 64),
        "Results": results,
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
        self.assertEqual(policy.evaluate_report(app_report(), set())[0], [])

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
            base_report(metadata={}),
            base_report(metadata={"OS": {"Family": "debian", "Name": "13.8"}}),
            base_report(
                metadata={
                    "OS": {"Family": "debian", "Name": "13.8"},
                    "ImageID": "bad",
                    "ImageConfig": {"os": "linux", "architecture": "amd64"},
                }
            ),
            base_report(
                metadata={
                    "OS": {"Family": "debian", "Name": "13.8"},
                    "ImageID": DEFAULT_IMAGE_ID,
                    "ImageConfig": {},
                }
            ),
            base_report({"Target": "", "Class": "os-pkgs", "Type": "debian"}),
            base_report(vulnerability("CVE-2026-1", severity="BOGUS")),
            {
                **app_report(),
                "Results": [
                    {
                        "Target": "os",
                        "Class": "os-pkgs",
                        "Type": "debian",
                        "Vulnerabilities": [
                            {
                                **vulnerability("CVE-2026-1"),
                                "InstalledVersion": 1,
                            }
                        ],
                    }
                ],
            },
        ]
        for report in invalid:
            with self.subTest(report=report):
                with self.assertRaises(ValueError):
                    policy.evaluate_report(report, set())

    def test_empty_metadata_and_results_are_not_clean(self):
        empty_both = {
            "SchemaVersion": 2,
            "CreatedAt": "2026-12-30T00:00:00Z",
            "Trivy": {"Version": "0.77.0"},
            "ArtifactName": "mirvmon:test",
            "ArtifactType": "container_image",
            "Metadata": {},
            "Results": [],
        }
        empty_results = base_report()
        empty_results["Results"] = []
        empty_metadata = base_report(metadata={})
        for report in (empty_both, empty_results, empty_metadata):
            with self.subTest(report=report):
                with self.assertRaises(ValueError):
                    policy.evaluate_report(report, set())

    def test_missing_required_target_or_os_result_fails(self):
        for index in (5, 4, 3, 1, 0):
            report = app_report()
            removed = report["Results"].pop(index)
            with self.subTest(target=removed["Target"]):
                with self.assertRaises(ValueError):
                    policy.evaluate_report(report, set())

    def test_expected_platform_artifact_and_image_id_must_match(self):
        report = app_report()
        self.assertEqual(
            policy.evaluate_report(
                report,
                set(),
                expected_platform="linux/amd64",
                expected_artifact="mirvmon:test",
                expected_image_id=DEFAULT_IMAGE_ID,
            )[0],
            [],
        )
        cases = [
            {"expected_platform": "linux/arm64"},
            {"expected_artifact": "other:image"},
            {"expected_image_id": "sha256:" + "d" * 64},
        ]
        for kwargs in cases:
            with self.subTest(kwargs=kwargs):
                with self.assertRaises(ValueError):
                    policy.evaluate_report(report, set(), **kwargs)

    def test_database_profile_requires_alpine_os_and_helpers(self):
        report = database_report(arch="arm64")
        artifact = report["ArtifactName"]
        self.assertEqual(
            policy.evaluate_report(
                report,
                set(),
                profile="database",
                expected_platform="linux/arm64",
                expected_artifact=artifact,
                expected_image_id="sha256:" + "c" * 64,
            )[0],
            [],
        )
        broken = database_report()
        broken["Results"].pop()
        with self.assertRaises(ValueError):
            policy.evaluate_report(broken, set(), profile="database")
        wrong_os = database_report()
        wrong_os["Metadata"]["OS"]["Family"] = "debian"
        with self.assertRaises(ValueError):
            policy.evaluate_report(wrong_os, set(), profile="database")


class PolicyEvaluationTests(unittest.TestCase):
    def setUp(self):
        self.kev_ids = {"CVE-2026-6653", "CVE-2024-0001"}

    def test_fixable_high_and_critical_block_without_exception(self):
        report = app_report(
            os_vulns=[
                vulnerability(
                    "CVE-2026-6653",
                    purl="pkg:deb/debian/libxml2@2.13.9",
                    severity="CRITICAL",
                    fixed="1.1",
                    status="fixed",
                ),
                vulnerability(
                    "CVE-2026-86138",
                    purl="pkg:deb/debian/libxml2@2.13.9",
                    fixed="1.1",
                    status="fixed",
                ),
            ]
        )
        failures, stats = policy.evaluate_report(report, self.kev_ids)
        self.assertEqual(stats["fixed_high_critical"], 2)
        self.assertTrue(any("fixable CRITICAL CVE-2026-6653" in f for f in failures))
        self.assertTrue(any("fixable HIGH CVE-2026-86138" in f for f in failures))

    def test_fixable_findings_require_path_scoped_compatibility_exception(self):
        report = app_report(
            legacy_vulns=[
                vulnerability(
                    "CVE-2024-24790",
                    pkg="stdlib",
                    version="v1.20.14",
                    fixed="1.21.11",
                    severity="CRITICAL",
                    status="fixed",
                    purl="pkg:golang/stdlib@v1.20.14",
                )
            ]
        )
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
        report = app_report(
            legacy_vulns=[
                vulnerability(
                    "CVE-2024-24790",
                    pkg="stdlib",
                    version="v1.20.14",
                    fixed="1.21.11",
                    severity="CRITICAL",
                    status="fixed",
                    purl="pkg:golang/stdlib@v1.20.14",
                )
            ]
        )
        scoped = exc_entry(
            "CVE-2024-24790",
            ["pkg:golang/stdlib@v1.20.14"],
            paths=["app/agent-dist/other-artifact"],
        )
        failures, _ = policy.evaluate_report(report, self.kev_ids, [scoped])
        self.assertTrue(any("fixable CRITICAL CVE-2024-24790" in f for f in failures))

    def test_unfixable_high_critical_require_exception(self):
        report = app_report(
            os_vulns=[
                vulnerability(
                    "CVE-2026-86138",
                    purl="pkg:deb/debian/libxml2@2.13.9",
                    fixed="",
                    status="affected",
                )
            ]
        )
        failures, _ = policy.evaluate_report(report, self.kev_ids)
        self.assertTrue(any("unreviewed HIGH CVE-2026-86138" in f for f in failures))
        entry = exc_entry("CVE-2026-86138", ["pkg:deb/debian/libxml2"])
        failures, stats = policy.evaluate_report(report, self.kev_ids, [entry])
        self.assertEqual(failures, [])
        self.assertEqual(stats["excepted_high_critical"], 1)

    def test_fixable_low_or_medium_does_not_trigger_fixable_gate(self):
        report = app_report(
            os_vulns=[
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
            ]
        )
        failures, stats = policy.evaluate_report(report, self.kev_ids)
        self.assertEqual(failures, [])
        self.assertEqual(stats["fixed_all"], 2)
        self.assertEqual(stats["fixed_high_critical"], 0)

    def test_kev_any_severity_fails_even_if_previously_excepted(self):
        report = app_report(
            os_vulns=[
                vulnerability(
                    "CVE-2024-0001",
                    pkg="libexample",
                    severity="LOW",
                    fixed="",
                    status="affected",
                )
            ]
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
                    app_report(
                        os_vulns=[
                            vulnerability(
                                "CVE-2026-6653",
                                purl="pkg:deb/debian/libxml2@2.13.9",
                                fixed="1.1",
                                severity="CRITICAL",
                                status="fixed",
                            )
                        ]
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
