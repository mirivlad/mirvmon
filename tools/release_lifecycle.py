#!/usr/bin/env python3
"""Promote verified MirvMon images and stable branch using published releases.

The GitHub Releases API is the source of truth for confirmed public stable
releases. Only those releases participate in latest/stable/floating alias
decisions; unfailed/prerelease/unpublished tags are ignored. The lifecycle is
idempotent so a failed job can be re-run to finish remaining promotions.
"""
from __future__ import annotations

import argparse
import json
import os
import re
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path
from typing import Any

STABLE_TAG_RE = re.compile(r"^v(\d+)\.(\d+)\.(\d+)(?:\.(\d+))?$")
PRERELEASE_TAG_RE = re.compile(
    r"^v(\d+)\.(\d+)\.(\d+)(?:\.(\d+))?-[0-9A-Za-z.-]+$"
)
DIGEST_RE = re.compile(r"^sha256:[0-9a-f]{64}$")
MARKER_RE = re.compile(r"<!--\s*mirvmon-image-digest:\s*(sha256:[0-9a-f]{64})\s*-->")


class LifecycleError(Exception):
    pass


Version = tuple[int, int, int, int]


def parse_tag(tag: str) -> tuple[Version, bool]:
    stable = STABLE_TAG_RE.fullmatch(tag)
    if stable:
        major, minor, patch, hotfix = stable.groups()
        return (int(major), int(minor), int(patch), int(hotfix or 0)), False
    pre = PRERELEASE_TAG_RE.fullmatch(tag)
    if pre:
        major, minor, patch, hotfix = pre.groups()
        return (int(major), int(minor), int(patch), int(hotfix or 0)), True
    raise LifecycleError(f"invalid release tag: {tag!r}")


def stable_version(tag: str) -> Version | None:
    match = STABLE_TAG_RE.fullmatch(tag)
    if not match:
        return None
    major, minor, patch, hotfix = match.groups()
    return (int(major), int(minor), int(patch), int(hotfix or 0))


def digest_marker(body: str) -> str:
    matches = MARKER_RE.findall(body or "")
    if len(matches) != 1 or not DIGEST_RE.fullmatch(matches[0]):
        raise LifecycleError("published release is missing exactly one verified image digest marker")
    return matches[0]


def render_release_body(notes: str, digest: str) -> str:
    if not notes.strip():
        raise LifecycleError("release notes are empty")
    return (
        notes.rstrip()
        + "\n\nContainer image digest: `"
        + digest
        + "`\n\n<!-- mirvmon-image-digest: "
        + digest
        + " -->\n"
    )


class GitHubClient:
    def __init__(self, base_url: str, repo: str, token: str) -> None:
        self.base_url = base_url.rstrip("/")
        self.repo = repo
        self.token = token
        if not token:
            raise LifecycleError("GITHUB_TOKEN is required")

    def request(
        self,
        method: str,
        path: str,
        payload: dict[str, Any] | None = None,
        *,
        allow_404: bool = False,
    ) -> Any:
        data = None
        headers = {
            "Accept": "application/vnd.github+json",
            "Authorization": f"Bearer {self.token}",
            "X-GitHub-Api-Version": "2022-11-28",
            "User-Agent": "mirvmon-release-lifecycle",
        }
        if payload is not None:
            data = json.dumps(payload).encode("utf-8")
            headers["Content-Type"] = "application/json"
        request = urllib.request.Request(
            self.base_url + path, data=data, headers=headers, method=method
        )
        try:
            with urllib.request.urlopen(request, timeout=30) as response:
                body = response.read()
        except urllib.error.HTTPError as exc:
            error_body = exc.read().decode("utf-8", "replace")
            if allow_404 and exc.code == 404:
                return None
            raise LifecycleError(
                f"GitHub API {method} {path} failed with HTTP {exc.code}: {error_body}"
            ) from exc
        except urllib.error.URLError as exc:
            raise LifecycleError(f"GitHub API {method} {path} failed: {exc}") from exc
        if not body:
            return None
        try:
            return json.loads(body.decode("utf-8"))
        except json.JSONDecodeError as exc:
            raise LifecycleError(f"GitHub API {method} {path} returned invalid JSON") from exc

    def list_releases(self) -> list[dict[str, Any]]:
        releases: list[dict[str, Any]] = []
        page = 1
        while True:
            data = self.request(
                "GET",
                f"/repos/{self.repo}/releases?per_page=100&page={page}",
            )
            if not isinstance(data, list):
                raise LifecycleError("GitHub releases response is not a list")
            releases.extend(item for item in data if isinstance(item, dict))
            if len(data) < 100:
                break
            page += 1
        return releases

    def get_release_by_tag(self, tag: str) -> dict[str, Any] | None:
        encoded = urllib.parse.quote(tag, safe="")
        result = self.request(
            "GET",
            f"/repos/{self.repo}/releases/tags/{encoded}",
            allow_404=True,
        )
        if result is not None and not isinstance(result, dict):
            raise LifecycleError("GitHub release response is not an object")
        return result

    def create_release(self, payload: dict[str, Any]) -> dict[str, Any]:
        result = self.request("POST", f"/repos/{self.repo}/releases", payload)
        if not isinstance(result, dict):
            raise LifecycleError("GitHub release creation returned invalid data")
        return result

    def update_release(self, release_id: int, payload: dict[str, Any]) -> dict[str, Any]:
        result = self.request(
            "PATCH", f"/repos/{self.repo}/releases/{release_id}", payload
        )
        if not isinstance(result, dict):
            raise LifecycleError("GitHub release update returned invalid data")
        return result


CONFIRMED_ABSENT_PATTERNS = (
    re.compile(r"\bMANIFEST_UNKNOWN\b", re.IGNORECASE),
    re.compile(r"unexpected status code 404\b", re.IGNORECASE),
    re.compile(r"\b404 Not Found\b", re.IGNORECASE),
    re.compile(r"\b404\b.*\bnot found\b", re.IGNORECASE),
)
TRANSIENT_ERROR_RE = re.compile(
    r"\b(401|403|429|500|502|503|504)\b|UNAUTHORIZED|DENIED|TOOMANYREQUESTS|"
    r"authentication required|timeout|timed out|connection refused|"
    r"no such host|TLS handshake|i/o timeout",
    re.IGNORECASE,
)


def confirmed_manifest_absent(stderr: str, stdout: str) -> bool:
    lines = [
        line.strip()
        for line in (stderr + "\n" + stdout).splitlines()
        if line.strip()
    ]
    if not lines:
        return False
    error_lines = [line for line in lines if line.startswith("Error:")]
    final_line = error_lines[-1] if error_lines else lines[-1]
    if TRANSIENT_ERROR_RE.search(final_line):
        return False
    return any(pattern.search(final_line) for pattern in CONFIRMED_ABSENT_PATTERNS)


class Registry:
    def __init__(self, crane_bin: str, image: str) -> None:
        self.crane_bin = crane_bin
        self.image = image

    def _run(self, args: list[str]) -> subprocess.CompletedProcess[str]:
        try:
            return subprocess.run(
                [self.crane_bin, *args],
                check=False,
                capture_output=True,
                text=True,
                timeout=60,
            )
        except subprocess.TimeoutExpired as exc:
            raise LifecycleError(f"crane {' '.join(args)} timed out") from exc
        except OSError as exc:
            raise LifecycleError(f"crane {' '.join(args)} failed to start: {exc}") from exc

    def digest(self, reference: str) -> str | None:
        result = self._run(["digest", reference])
        if result.returncode == 0:
            digest = result.stdout.strip()
            if not DIGEST_RE.fullmatch(digest):
                raise LifecycleError(
                    f"crane digest returned invalid digest {digest!r} for {reference}"
                )
            return digest
        if confirmed_manifest_absent(result.stderr or "", result.stdout or ""):
            return None
        detail = (result.stderr or result.stdout or "").strip().replace("\n", " | ")
        raise LifecycleError(
            f"crane digest lookup failed for {reference} "
            f"(exit {result.returncode}): {detail[:500]}"
        )

    def ensure_digest_exists(self, digest: str) -> None:
        if self.digest(f"{self.image}@{digest}") != digest:
            raise LifecycleError(f"verified image digest is not present: {self.image}@{digest}")

    def ensure_tag(self, tag: str, digest: str, *, immutable: bool) -> None:
        current = self.digest(f"{self.image}:{tag}")
        if current == digest:
            print(f"tag {tag} already points to {digest}")
            return
        if current is not None and immutable:
            raise LifecycleError(
                f"immutable tag {tag} already points to {current}, refusing {digest}"
            )
        result = self._run(["tag", f"{self.image}@{digest}", tag])
        if result.returncode != 0:
            raise LifecycleError(
                f"crane tag {tag} failed: {result.stderr.strip() or result.stdout.strip()}"
            )
        after = self.digest(f"{self.image}:{tag}")
        if after != digest:
            raise LifecycleError(
                f"tag {tag} verification failed: expected {digest}, got {after}"
            )
        print(f"promoted tag {tag} -> {digest}")


class GitRepository:
    def __init__(self, git_bin: str, root: Path, remote: str) -> None:
        self.git_bin = git_bin
        self.root = root
        self.remote = remote

    def run(self, args: list[str], *, check: bool = True) -> subprocess.CompletedProcess[str]:
        result = subprocess.run(
            [self.git_bin, *args],
            cwd=self.root,
            check=False,
            capture_output=True,
            text=True,
        )
        if check and result.returncode != 0:
            raise LifecycleError(
                f"git {' '.join(args)} failed: {result.stderr.strip() or result.stdout.strip()}"
            )
        return result

    def tag_commit(self, tag: str) -> str:
        result = self.run(["rev-parse", f"refs/tags/{tag}^{{commit}}"])
        commit = result.stdout.strip()
        if not re.fullmatch(r"[0-9a-f]{40}", commit):
            raise LifecycleError(f"cannot resolve release tag commit for {tag}")
        return commit

    def remote_stable_commit(self) -> str | None:
        result = self.run(["ls-remote", self.remote, "refs/heads/stable"])
        line = result.stdout.strip()
        if not line:
            return None
        commit = line.split()[0]
        if not re.fullmatch(r"[0-9a-f]{40}", commit):
            raise LifecycleError(f"invalid remote stable commit {commit!r}")
        return commit

    def stable_versions_at(self, commit: str) -> list[Version]:
        result = self.run(["tag", "--points-at", commit])
        versions: list[Version] = []
        for tag in result.stdout.splitlines():
            version = stable_version(tag.strip())
            if version is not None:
                versions.append(version)
        return versions

    def update_stable_branch(
        self, tag: str, target_commit: str, current_version: Version
    ) -> None:
        observed = self.remote_stable_commit()
        if observed == target_commit:
            print(f"stable branch already points to {target_commit}")
            return
        if observed is not None:
            observed_versions = self.stable_versions_at(observed)
            if observed_versions and max(observed_versions) > current_version:
                raise LifecycleError(
                    "stable branch would roll back from "
                    f"{max(observed_versions)} to {current_version}"
                )
        lease = (
            f"--force-with-lease=refs/heads/stable:{observed or ''}"
        )
        self.run(["push", lease, self.remote, f"{target_commit}:refs/heads/stable"])
        if self.remote_stable_commit() != target_commit:
            raise LifecycleError("stable branch push verification failed")
        print(f"updated stable branch -> {target_commit} ({tag})")


def _stable_releases(releases: list[dict[str, Any]]) -> list[tuple[Version, str]]:
    stable: list[tuple[Version, str]] = []
    for release in releases:
        if release.get("draft") or release.get("prerelease"):
            continue
        tag = str(release.get("tag_name", ""))
        version = stable_version(tag)
        if version is not None:
            stable.append((version, tag))
    return stable


def _ensure_release(
    client: GitHubClient,
    *,
    tag: str,
    digest: str,
    notes: str,
    commit: str,
    prerelease: bool,
    make_latest: bool,
) -> dict[str, Any]:
    existing = client.get_release_by_tag(tag)
    if existing is not None:
        marker = digest_marker(str(existing.get("body") or ""))
        if marker != digest:
            raise LifecycleError(
                f"existing release {tag} references {marker}, expected {digest}"
            )
        if bool(existing.get("prerelease")) != prerelease:
            raise LifecycleError(f"existing release {tag} has mismatched prerelease flag")
        if existing.get("draft"):
            print(f"publishing existing draft release {tag}")
            return client.update_release(
                int(existing["id"]), {"draft": False, "prerelease": prerelease}
            )
        print(f"release {tag} already published with verified digest {digest}")
        return existing
    payload: dict[str, Any] = {
        "tag_name": tag,
        "target_commitish": commit,
        "name": f"MirvMon {tag}",
        "body": render_release_body(notes, digest),
        "draft": False,
        "prerelease": prerelease,
    }
    if not prerelease:
        payload["make_latest"] = "true" if make_latest else "false"
    created = client.create_release(payload)
    if created.get("draft") or bool(created.get("prerelease")) != prerelease:
        raise LifecycleError(f"GitHub release {tag} was not published as requested")
    marker = digest_marker(str(created.get("body") or ""))
    if marker != digest:
        raise LifecycleError(f"created release {tag} has mismatched digest marker")
    print(f"published GitHub Release {tag} for {digest}")
    return created


def load_digest(path: str | None, explicit: str | None) -> str:
    digest = explicit
    if path:
        payload = json.loads(Path(path).read_text(encoding="utf-8"))
        file_digest = payload.get("digest") if isinstance(payload, dict) else None
        if not isinstance(file_digest, str):
            raise LifecycleError(f"digest file {path} has no digest field")
        if digest is not None and digest != file_digest:
            raise LifecycleError("digest file and --digest disagree")
        digest = file_digest
    if not digest or not DIGEST_RE.fullmatch(digest):
        raise LifecycleError("a valid verified image digest is required")
    return digest


def run_lifecycle(args: argparse.Namespace) -> None:
    tag = args.tag
    version, prerelease = parse_tag(tag)
    digest = load_digest(args.digest_file, args.digest)
    notes = Path(args.notes_file).read_text(encoding="utf-8")
    repo_root = Path(args.git_root)
    git = GitRepository(args.git, repo_root, args.remote)
    commit = git.tag_commit(tag)
    if args.commit:
        expected_commit = args.commit.strip().lower()
        if commit.lower() != expected_commit:
            raise LifecycleError(
                f"tag {tag} points to {commit}, expected commit {expected_commit}"
            )
    client = GitHubClient(args.api_url, args.repo, args.token)
    registry = Registry(args.crane, args.image)
    registry.ensure_digest_exists(digest)

    version_tag = tag[1:]
    sha_tag = f"sha-{commit[:7]}"
    existing_release = client.get_release_by_tag(tag)
    if existing_release is not None:
        marker = digest_marker(str(existing_release.get("body") or ""))
        if marker != digest:
            raise LifecycleError(
                f"existing release {tag} references {marker}, expected {digest}"
            )
        if bool(existing_release.get("prerelease")) != prerelease:
            raise LifecycleError(f"existing release {tag} has mismatched prerelease flag")
    for immutable_tag in (version_tag, sha_tag):
        current = registry.digest(f"{args.image}:{immutable_tag}")
        if current is not None and current != digest:
            raise LifecycleError(
                f"immutable tag {immutable_tag} already points to {current}, refusing {digest}"
            )

    existing_stable = _stable_releases(client.list_releases())
    candidate_highest = not prerelease and (
        not existing_stable or version > max(v for v, _ in existing_stable)
    )
    if candidate_highest:
        observed = git.remote_stable_commit()
        if observed is not None:
            observed_versions = git.stable_versions_at(observed)
            if observed_versions and max(observed_versions) > version:
                raise LifecycleError(
                    "stable branch would roll back from "
                    f"{max(observed_versions)} to {version}"
                )

    published_release = _ensure_release(
        client,
        tag=tag,
        digest=digest,
        notes=notes,
        commit=commit,
        prerelease=prerelease,
        make_latest=candidate_highest,
    )

    releases = client.list_releases()
    current_stable_release = next(
        (
            rel
            for rel in releases
            if rel.get("tag_name") == tag and not rel.get("draft")
        ),
        None,
    )
    if current_stable_release is None:
        # The list endpoint can briefly omit a just-created published release.
        current_stable_release = published_release
        releases = [
            published_release,
            *[rel for rel in releases if rel.get("tag_name") != tag],
        ]
    if current_stable_release.get("draft"):
        raise LifecycleError(f"published release {tag} is still a draft")
    if digest_marker(str(current_stable_release.get("body") or "")) != digest:
        raise LifecycleError(f"published release {tag} digest marker changed")
    stable = _stable_releases(releases)
    if stable_version(tag) is not None and not any(t == tag for _, t in stable):
        stable.append((version, tag))

    registry.ensure_tag(version_tag, digest, immutable=True)
    registry.ensure_tag(sha_tag, digest, immutable=True)
    if prerelease:
        print(f"Prerelease {tag} published; stable/latest/floating aliases untouched.")
        return

    stable_versions = [v for v, _ in stable]
    highest_overall = max(stable_versions)
    highest_major = max(v for v in stable_versions if v[0] == version[0])
    highest_minor = max(v for v in stable_versions if v[:2] == version[:2])
    highest_patch = max(v for v in stable_versions if v[:3] == version[:3])

    if version == highest_overall:
        git.update_stable_branch(tag, commit, version)

    if len(tag.split("-")[0].split(".")) == 4 and version == highest_patch:
        registry.ensure_tag(
            f"{version[0]}.{version[1]}.{version[2]}", digest, immutable=False
        )
    if version == highest_minor:
        registry.ensure_tag(f"{version[0]}.{version[1]}", digest, immutable=False)
    if version == highest_major:
        registry.ensure_tag(str(version[0]), digest, immutable=False)
    if version == highest_overall:
        registry.ensure_tag("latest", digest, immutable=False)
    else:
        print(f"Release {tag} is older than published stable {highest_overall}; latest/stable kept.")


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", required=True, help="owner/repository")
    parser.add_argument("--tag", required=True)
    parser.add_argument("--commit")
    parser.add_argument("--image", required=True)
    parser.add_argument("--digest")
    parser.add_argument("--digest-file")
    parser.add_argument("--notes-file", required=True)
    parser.add_argument("--git-root", default=".")
    parser.add_argument("--remote", default="origin")
    parser.add_argument("--git", default=os.environ.get("GIT_BIN", "git"))
    parser.add_argument("--crane", default=os.environ.get("CRANE_BIN", "crane"))
    parser.add_argument(
        "--api-url",
        default=os.environ.get("GITHUB_API_URL", "https://api.github.com"),
    )
    parser.add_argument("--token", default=os.environ.get("GITHUB_TOKEN") or os.environ.get("GH_TOKEN", ""))
    args = parser.parse_args(argv)
    try:
        run_lifecycle(args)
    except (LifecycleError, OSError, ValueError, json.JSONDecodeError) as exc:
        print(f"release lifecycle error: {exc}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
