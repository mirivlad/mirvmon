#!/usr/bin/env python3
"""Policy checks for MirvMon container image reports and exception manifests.

The raw report check runs on a Trivy JSON report produced WITHOUT an ignore
file. It fails closed on malformed reports, fixable HIGH/CRITICAL vulnerabilities
(except compatibility-pinned findings explicitly scoped to an artifact path),
unreviewed HIGH/CRITICAL findings, and any CISA KEV finding at any severity.

The exception manifest must remain targeted (CVE + package PURLs or artifact
paths), evidence-backed and time-limited. CISA KEV catalogs are validated before
use; download and validation failures are fail-closed.
"""
from __future__ import annotations

import argparse
import datetime as dt
import json
import re
import sys
from pathlib import Path
from typing import Any

VALID_SEVERITIES = {"UNKNOWN", "LOW", "MEDIUM", "HIGH", "CRITICAL"}
HIGH_CRITICAL = {"HIGH", "CRITICAL"}
CVE_RE = re.compile(r"CVE-\d{4}-\d+")
SHA256_RE = re.compile(r"sha256:[0-9a-f]{64}")

APP_REQUIRED_RESULTS = (
    {"class": "os-pkgs", "types": {"debian"}},
    {
        "class": "lang-pkgs",
        "types": {"gobinary"},
        "target": "app/agent-dist/mirvmon-agent-linux-amd64",
    },
    {
        "class": "lang-pkgs",
        "types": {"gobinary"},
        "target": "app/agent-dist/mirvmon-agent-windows-amd64.exe",
    },
    {
        "class": "lang-pkgs",
        "types": {"gobinary"},
        "target": "app/agent-dist/mirvmon-agent-windows-legacy-amd64.exe",
    },
    {
        "class": "lang-pkgs",
        "types": {"gobinary"},
        "target": "usr/local/bin/frankenphp",
    },
    {
        "class": "lang-pkgs",
        "types": {"composer-vendor", "composer"},
        "target": "app/vendor/composer/installed.json",
    },
)
DATABASE_REQUIRED_RESULTS = (
    {"class": "os-pkgs", "types": {"alpine"}},
    {
        "class": "lang-pkgs",
        "types": {"gobinary"},
        "target": "usr/local/bin/gosu",
    },
    {
        "class": "lang-pkgs",
        "types": {"gobinary"},
        "target": "usr/local/bin/timescaledb-parallel-copy",
    },
    {
        "class": "lang-pkgs",
        "types": {"gobinary"},
        "target": "usr/local/bin/timescaledb-tune",
    },
)


def load_json(path: str | Path) -> Any:
    with Path(path).open(encoding="utf-8") as handle:
        return json.load(handle)


def _require_non_empty_string(value: Any, field: str) -> str:
    if not isinstance(value, str) or not value.strip():
        raise ValueError(f"{field} must be a non-empty string")
    return value


def validate_report(report: Any) -> None:
    if not isinstance(report, dict):
        raise ValueError("Trivy report root must be a JSON object")
    schema_version = report.get("SchemaVersion")
    if type(schema_version) is not int or schema_version != 2:
        raise ValueError(
            f"Trivy report has missing or unsupported SchemaVersion: {schema_version!r}"
        )
    _require_non_empty_string(report.get("CreatedAt"), "Trivy report CreatedAt")
    trivy = report.get("Trivy")
    if not isinstance(trivy, dict):
        raise ValueError("Trivy report missing Trivy metadata object")
    _require_non_empty_string(trivy.get("Version"), "Trivy report Trivy.Version")
    _require_non_empty_string(report.get("ArtifactName"), "Trivy report ArtifactName")
    _require_non_empty_string(report.get("ArtifactType"), "Trivy report ArtifactType")
    if not isinstance(report.get("Metadata"), dict):
        raise ValueError("Trivy report Metadata must be an object")
    results = report.get("Results")
    if not isinstance(results, list):
        raise ValueError("Trivy report Results must be a list")
    for result_index, result in enumerate(results):
        prefix = f"Trivy report Results[{result_index}]"
        if not isinstance(result, dict):
            raise ValueError(f"{prefix} must be an object")
        for field in ("Target", "Class", "Type"):
            _require_non_empty_string(result.get(field), f"{prefix}.{field}")
        if "Vulnerabilities" not in result:
            continue
        vulnerabilities = result.get("Vulnerabilities")
        if not isinstance(vulnerabilities, list):
            raise ValueError(f"{prefix}.Vulnerabilities must be a list")
        for vuln_index, vuln in enumerate(vulnerabilities):
            vprefix = f"{prefix}.Vulnerabilities[{vuln_index}]"
            if not isinstance(vuln, dict):
                raise ValueError(f"{vprefix} must be an object")
            for field in ("VulnerabilityID", "PkgName", "InstalledVersion"):
                _require_non_empty_string(vuln.get(field), f"{vprefix}.{field}")
            severity = _require_non_empty_string(
                vuln.get("Severity"), f"{vprefix}.Severity"
            )
            if severity not in VALID_SEVERITIES:
                raise ValueError(
                    f"{vprefix}.Severity has unsupported value {severity!r}"
                )
            for field in ("FixedVersion", "Status"):
                if field in vuln and vuln[field] is not None and not isinstance(
                    vuln[field], str
                ):
                    raise ValueError(f"{vprefix}.{field} must be a string")
            identifier = vuln.get("PkgIdentifier")
            if identifier is not None and not isinstance(identifier, dict):
                raise ValueError(f"{vprefix}.PkgIdentifier must be an object")


def validate_report_completeness(
    report: Any,
    *,
    profile: str,
    expected_platform: str | None = None,
    expected_artifact: str | None = None,
    expected_image_id: str | None = None,
) -> None:
    if profile not in {"app", "database"}:
        raise ValueError(f"unsupported image profile {profile!r}")
    validate_report(report)
    metadata = report.get("Metadata")
    if not isinstance(metadata, dict) or not metadata:
        raise ValueError("Trivy report Metadata is empty")
    os_info = metadata.get("OS")
    if not isinstance(os_info, dict):
        raise ValueError("Trivy report Metadata.OS is missing")
    for field in ("Family", "Name"):
        _require_non_empty_string(os_info.get(field), f"Trivy report Metadata.OS.{field}")
    image_id = _require_non_empty_string(
        metadata.get("ImageID"), "Trivy report Metadata.ImageID"
    )
    if not SHA256_RE.fullmatch(image_id):
        raise ValueError(f"Trivy report Metadata.ImageID is not a sha256 digest: {image_id!r}")
    if expected_image_id and image_id != expected_image_id:
        raise ValueError(
            f"Trivy report image mismatch: expected {expected_image_id}, got {image_id}"
        )
    config = metadata.get("ImageConfig")
    if not isinstance(config, dict):
        raise ValueError("Trivy report Metadata.ImageConfig is missing")
    config_os = _require_non_empty_string(
        config.get("os"), "Trivy report Metadata.ImageConfig.os"
    )
    config_arch = _require_non_empty_string(
        config.get("architecture"), "Trivy report Metadata.ImageConfig.architecture"
    )
    if expected_platform:
        if expected_platform.count("/") != 1:
            raise ValueError(f"invalid expected platform {expected_platform!r}")
        want_os, want_arch = expected_platform.split("/", 1)
        if (config_os, config_arch) != (want_os, want_arch):
            raise ValueError(
                f"Trivy report platform mismatch: expected {expected_platform}, "
                f"got {config_os}/{config_arch}"
            )
    if expected_artifact and report.get("ArtifactName") != expected_artifact:
        raise ValueError(
            f"Trivy report artifact mismatch: expected {expected_artifact!r}, "
            f"got {report.get('ArtifactName')!r}"
        )
    results = report.get("Results")
    if not isinstance(results, list) or not results:
        raise ValueError("Trivy report Results is empty")
    expected_family = "alpine" if profile == "database" else "debian"
    if str(os_info.get("Family", "")).lower() != expected_family:
        raise ValueError(
            f"Trivy report OS family {os_info.get('Family')!r} does not match "
            f"expected {expected_family!r}"
        )
    required = APP_REQUIRED_RESULTS if profile == "app" else DATABASE_REQUIRED_RESULTS
    for requirement in required:
        target = requirement.get("target")
        matched = False
        for result in results:
            if not isinstance(result, dict):
                continue
            if result.get("Class") != requirement["class"]:
                continue
            if result.get("Type") not in requirement["types"]:
                continue
            if target is not None and result.get("Target") != target:
                continue
            matched = True
            break
        if not matched:
            label = target or f"{requirement['class']}/{sorted(requirement['types'])}"
            raise ValueError(
                f"Trivy report lacks required analysis result for {label} "
                f"({profile} profile)"
            )


def _validate_paths(paths: Any, field: str) -> list[str]:
    if not isinstance(paths, list) or not paths:
        raise ValueError(f"{field} must be a non-empty list")
    normalized: list[str] = []
    for value in paths:
        if not isinstance(value, str) or not value.strip():
            raise ValueError(f"{field} must contain non-empty strings")
        path = value.strip().replace("\\", "/")
        if path.startswith("/") or path.startswith("../") or "/../" in path:
            raise ValueError(f"{field} contains unsafe path {value!r}")
        normalized.append(path)
    return normalized


def parse_exception_entries(text: str) -> list[tuple[str, dict[str, Any]]]:
    """Parse the restricted YAML subset used by .trivyignore.yaml.

    The manifest intentionally uses only section lists, scalar values and
    string lists, so the policy can validate it with the Python standard
    library.
    """
    entries: list[tuple[str, dict[str, Any]]] = []
    section: str | None = None
    current: dict[str, Any] | None = None
    current_key: str | None = None

    def finish() -> None:
        nonlocal current, current_key
        if current is not None:
            if section is None:
                raise ValueError("exception entry without section")
            entries.append((section, current))
        current = None
        current_key = None

    for raw in text.splitlines():
        line = raw.rstrip()
        stripped = line.strip()
        if not stripped or stripped.startswith("#"):
            continue
        if not line.startswith(" "):
            if not stripped.endswith(":"):
                raise ValueError(f"invalid top-level line: {line!r}")
            finish()
            section = stripped[:-1].strip()
            if section not in {"vulnerabilities", "misconfigurations"}:
                raise ValueError(f"unsupported exception section: {section!r}")
            continue
        if line.startswith("  - "):
            finish()
            if section is None:
                raise ValueError("list entry before section")
            current = {}
            item = line[4:].strip()
            if item.endswith(":"):
                current_key = item[:-1].strip()
            elif ": " in item:
                key, value = item.split(": ", 1)
                current[key.strip()] = value.strip().strip('"')
            else:
                raise ValueError(f"invalid list entry: {line!r}")
            continue
        if current is None or not line.startswith("    "):
            raise ValueError(f"invalid indentation: {line!r}")
        if stripped.startswith("- "):
            if current_key not in {"purls", "paths"}:
                raise ValueError(f"list item without list key: {line!r}")
            current.setdefault(current_key, []).append(
                stripped[2:].strip().strip('"')
            )
            continue
        if ": " in stripped:
            key, value = stripped.split(": ", 1)
            current_key = key.strip()
            current[current_key] = value.strip().strip('"')
        elif stripped.endswith(":"):
            current_key = stripped[:-1].strip()
        else:
            raise ValueError(f"invalid exception line: {line!r}")
    finish()
    return entries


def parse_and_validate_exceptions(
    path: str | Path, today: dt.date | None = None
) -> tuple[list[tuple[str, dict[str, Any]]], list[str], dict[str, int]]:
    today = today or dt.date.today()
    failures: list[str] = []
    stats = {"vulnerability_entries": 0, "misconfiguration_entries": 0}
    try:
        entries = parse_exception_entries(Path(path).read_text(encoding="utf-8"))
    except (OSError, ValueError) as exc:
        return [], [f"exception manifest error: {exc}"], stats

    for section, entry in entries:
        entry_id = str(entry.get("id", "")).strip()
        expired_at = str(entry.get("expired_at", "")).strip()
        statement = str(entry.get("statement", "")).strip()
        allowed_keys = (
            {"id", "purls", "paths", "expired_at", "statement"}
            if section == "vulnerabilities"
            else {"id", "paths", "expired_at", "statement"}
        )
        unknown_keys = sorted(set(entry) - allowed_keys)
        if unknown_keys:
            failures.append(
                f"{entry_id or section}: unsupported exception keys {unknown_keys}"
            )
        if section == "vulnerabilities":
            stats["vulnerability_entries"] += 1
            if not CVE_RE.fullmatch(entry_id):
                failures.append(
                    f"vulnerability exception has invalid CVE id: {entry_id!r}"
                )
            purls = [str(p).strip() for p in entry.get("purls", []) if str(p).strip()]
            if not purls or any(not p.startswith("pkg:") for p in purls):
                failures.append(
                    f"{entry_id}: vulnerability exception must have package PURLs"
                )
            if entry.get("paths"):
                try:
                    _validate_paths(entry["paths"], f"{entry_id}.paths")
                except ValueError as exc:
                    failures.append(str(exc))
            if (
                entry_id not in statement
                or "https://" not in statement
                or len(statement) < 60
            ):
                failures.append(
                    f"{entry_id}: statement must contain evidence URL and reason"
                )
        else:
            stats["misconfiguration_entries"] += 1
            if not entry_id:
                failures.append("misconfiguration exception has empty id")
            try:
                _validate_paths(entry.get("paths"), f"{entry_id}.paths")
            except ValueError as exc:
                failures.append(str(exc))
            if len(statement) < 20:
                failures.append(f"{entry_id}: misconfiguration statement is too short")
        try:
            expiry = dt.date.fromisoformat(expired_at)
        except ValueError:
            failures.append(
                f"{entry_id or section}: invalid or missing expired_at {expired_at!r}"
            )
            continue
        if expiry <= today:
            failures.append(
                f"{entry_id or section}: exception expired on {expired_at} "
                f"(today {today.isoformat()})"
            )
    return entries, failures, stats


def load_kev_ids(path: str | Path) -> set[str]:
    data = load_json(path)
    if not isinstance(data, dict):
        raise ValueError("KEV catalog root must be a JSON object")
    for field in ("title", "catalogVersion", "dateReleased"):
        value = data.get(field)
        if not isinstance(value, str) or not value.strip():
            raise ValueError(f"KEV catalog has missing or invalid {field}")
    count = data.get("count")
    if type(count) is not int or count <= 0:
        raise ValueError(f"KEV catalog count must be a positive integer, got {count!r}")
    vulnerabilities = data.get("vulnerabilities")
    if not isinstance(vulnerabilities, list) or not vulnerabilities:
        raise ValueError("KEV catalog vulnerabilities must be a non-empty list")
    if len(vulnerabilities) != count:
        raise ValueError(
            f"KEV catalog count mismatch: count={count}, "
            f"vulnerabilities={len(vulnerabilities)}"
        )
    ids: set[str] = set()
    for index, item in enumerate(vulnerabilities):
        if not isinstance(item, dict):
            raise ValueError(f"KEV entry {index} must be an object")
        cve_id = item.get("cveID")
        if not isinstance(cve_id, str) or not CVE_RE.fullmatch(cve_id):
            raise ValueError(f"KEV entry {index} has invalid cveID {cve_id!r}")
        key = cve_id.upper()
        if key in ids:
            raise ValueError(f"KEV catalog contains duplicate cveID {cve_id}")
        ids.add(key)
    return ids


def _purl_matches(exception_purl: str, vulnerability_purl: str | None) -> bool:
    if not vulnerability_purl:
        return False
    exception_purl = exception_purl.strip().lower()
    vulnerability_purl = vulnerability_purl.strip().lower()
    if exception_purl == vulnerability_purl:
        return True
    if "@" not in exception_purl:
        return vulnerability_purl.startswith(exception_purl + "@")
    return False


def _path_matches(exception_paths: list[str], target: str) -> bool:
    normalized_target = target.strip().replace("\\", "/").lstrip("./")
    for raw in exception_paths:
        path = str(raw).strip().replace("\\", "/").lstrip("./")
        if path and normalized_target == path:
            return True
    return False


def _entry_matches_vulnerability(
    entry: dict[str, Any], vuln: dict[str, Any], target: str
) -> bool:
    if str(entry.get("id", "")) != vuln["VulnerabilityID"]:
        return False
    identifier = vuln.get("PkgIdentifier") or {}
    vulnerability_purl = identifier.get("PURL") if isinstance(identifier, dict) else None
    purls = [str(p).strip() for p in entry.get("purls", []) if str(p).strip()]
    if not any(_purl_matches(purl, vulnerability_purl) for purl in purls):
        return False
    paths = entry.get("paths") or []
    if paths:
        return _path_matches([str(path) for path in paths], target)
    return True


def evaluate_report(
    report: Any,
    kev_ids: set[str],
    exception_entries: list[tuple[str, dict[str, Any]]] | None = None,
    *,
    profile: str = "app",
    expected_platform: str | None = None,
    expected_artifact: str | None = None,
    expected_image_id: str | None = None,
) -> tuple[list[str], dict[str, int]]:
    validate_report_completeness(
        report,
        profile=profile,
        expected_platform=expected_platform,
        expected_artifact=expected_artifact,
        expected_image_id=expected_image_id,
    )
    vulnerability_exceptions = [
        entry
        for section, entry in (exception_entries or [])
        if section == "vulnerabilities"
    ]
    failures: list[str] = []
    stats = {
        "vulnerabilities": 0,
        "fixed_all": 0,
        "fixed_high_critical": 0,
        "excepted_fixed": 0,
        "excepted_high_critical": 0,
        "unreviewed_high_critical": 0,
        "kev": 0,
    }
    for result in report["Results"]:
        target = result["Target"]
        for vuln in result.get("Vulnerabilities", []):
            stats["vulnerabilities"] += 1
            vuln_id = vuln["VulnerabilityID"]
            severity = vuln["Severity"].upper()
            status = str(vuln.get("Status", "") or "").lower()
            fixed_version = str(vuln.get("FixedVersion", "") or "")
            fixable = status == "fixed" or bool(fixed_version)
            matching = [
                entry
                for entry in vulnerability_exceptions
                if _entry_matches_vulnerability(entry, vuln, target)
            ]
            if vuln_id.upper() in kev_ids:
                stats["kev"] += 1
                failures.append(
                    f"KEV {vuln_id} ({severity}) in {vuln['PkgName']} "
                    f"{vuln['InstalledVersion']} ({target})"
                )
            if fixable:
                stats["fixed_all"] += 1
                if severity not in HIGH_CRITICAL:
                    continue
                stats["fixed_high_critical"] += 1
                if not matching:
                    failures.append(
                        f"fixable {severity} {vuln_id} in {vuln['PkgName']} "
                        f"{vuln['InstalledVersion']} -> "
                        f"{fixed_version or status or '?'} ({target})"
                    )
                    continue
                if not any(entry.get("paths") for entry in matching):
                    failures.append(
                        f"fixable {severity} {vuln_id} in {vuln['PkgName']} "
                        f"must use a path-scoped compatibility exception ({target})"
                    )
                    continue
                stats["excepted_fixed"] += 1
                continue
            if severity in HIGH_CRITICAL:
                if not matching:
                    stats["unreviewed_high_critical"] += 1
                    failures.append(
                        f"unreviewed {severity} {vuln_id} in {vuln['PkgName']} "
                        f"{vuln['InstalledVersion']} ({target})"
                    )
                else:
                    stats["excepted_high_critical"] += 1
    return failures, stats


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument(
        "--report", help="Trivy JSON report produced without an ignore file"
    )
    parser.add_argument("--kev", help="CISA known_exploited_vulnerabilities.json path")
    parser.add_argument(
        "--exceptions", help="targeted .trivyignore.yaml manifest path"
    )
    parser.add_argument("--profile", choices=["app", "database"], default="app")
    parser.add_argument("--expected-platform")
    parser.add_argument("--expected-artifact")
    parser.add_argument("--expected-image-id")
    parser.add_argument(
        "--today", default=dt.date.today().isoformat(), help="override date for tests"
    )
    args = parser.parse_args(argv)
    if not args.report and not args.exceptions and not args.kev:
        parser.error("provide --report/--kev, --kev, or --exceptions")

    failures: list[str] = []
    exception_entries: list[tuple[str, dict[str, Any]]] = []
    if args.exceptions:
        try:
            today = dt.date.fromisoformat(args.today)
        except ValueError:
            parser.error("--today must be YYYY-MM-DD")
        exception_entries, exc_failures, exc_stats = parse_and_validate_exceptions(
            args.exceptions, today
        )
        failures.extend(exc_failures)
        print(
            "exceptions: "
            f"{exc_stats['vulnerability_entries']} vulnerability entries, "
            f"{exc_stats['misconfiguration_entries']} misconfiguration entries"
        )
    kev_ids: set[str] | None = None
    if args.kev:
        try:
            kev_ids = load_kev_ids(args.kev)
        except (OSError, ValueError, json.JSONDecodeError) as exc:
            print(f"KEV catalog error: {exc}", file=sys.stderr)
            return 2
        print(f"KEV catalog valid: {len(kev_ids)} unique CVEs")
    if args.report:
        if not args.kev or kev_ids is None:
            parser.error("--report requires --kev")
        try:
            report = load_json(args.report)
            report_failures, report_stats = evaluate_report(
                report,
                kev_ids,
                exception_entries,
                profile=args.profile,
                expected_platform=args.expected_platform,
                expected_artifact=args.expected_artifact,
                expected_image_id=args.expected_image_id,
            )
        except (OSError, ValueError, json.JSONDecodeError) as exc:
            print(f"policy check error: {exc}", file=sys.stderr)
            return 2
        failures.extend(report_failures)
        print(
            "report: "
            f"{report_stats['vulnerabilities']} vulnerabilities checked, "
            f"{report_stats['fixed_all']} fixable, "
            f"{report_stats['fixed_high_critical']} fixable HIGH/CRITICAL, "
            f"{report_stats['excepted_fixed']} path-scoped fixable exceptions, "
            f"{report_stats['unreviewed_high_critical']} unreviewed HIGH/CRITICAL, "
            f"{report_stats['kev']} KEV"
        )
    if failures:
        print("image security policy failed:", file=sys.stderr)
        for failure in failures:
            print(f"  - {failure}", file=sys.stderr)
        return 1
    print("image security policy passed")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
