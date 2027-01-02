import json
import os
import subprocess
import sys
import tempfile
import threading
import unittest
import urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "tools"))
import release_lifecycle  # noqa: E402

SCRIPT = ROOT / "tools/release_lifecycle.py"


class MockGitHub:
    def __init__(self):
        self.releases: list[dict] = []
        self.next_id = 1
        self.fail_create = 0
        self.fail_patch = 0
        self.hide_created_in_next_list = False
        self.hidden_from_list: str | None = None
        self.requests: list[tuple[str, str]] = []
        self.lock = threading.Lock()
        mock = self

        class Handler(BaseHTTPRequestHandler):
            def log_message(self, *args):
                return

            def _json(self, status, payload):
                body = json.dumps(payload).encode()
                self.send_response(status)
                self.send_header("Content-Type", "application/json")
                self.send_header("Content-Length", str(len(body)))
                self.end_headers()
                self.wfile.write(body)

            def do_GET(self):
                parsed = urllib.parse.urlparse(self.path)
                with mock.lock:
                    mock.requests.append(("GET", parsed.path))
                    if parsed.path == "/repos/test/repo/releases":
                        releases = list(mock.releases)
                        if mock.hidden_from_list is not None:
                            releases = [
                                r for r in releases
                                if r["tag_name"] != mock.hidden_from_list
                            ]
                            mock.hidden_from_list = None
                        self._json(200, releases)
                        return
                    prefix = "/repos/test/repo/releases/tags/"
                    if parsed.path.startswith(prefix):
                        tag = urllib.parse.unquote(parsed.path[len(prefix):])
                        release = next(
                            (r for r in mock.releases if r["tag_name"] == tag), None
                        )
                        if release is None:
                            self._json(404, {"message": "Not Found"})
                        else:
                            self._json(200, release)
                        return
                self._json(404, {"message": "Not Found"})

            def do_POST(self):
                length = int(self.headers.get("Content-Length", "0"))
                payload = json.loads(self.rfile.read(length) or b"{}")
                with mock.lock:
                    mock.requests.append(("POST", self.path))
                    if mock.fail_create > 0:
                        mock.fail_create -= 1
                        self._json(500, {"message": "simulated release failure"})
                        return
                    if any(r["tag_name"] == payload.get("tag_name") for r in mock.releases):
                        self._json(422, {"message": "already_exists"})
                        return
                    release = {
                        "id": mock.next_id,
                        "tag_name": payload["tag_name"],
                        "target_commitish": payload.get("target_commitish"),
                        "name": payload.get("name"),
                        "body": payload.get("body", ""),
                        "draft": bool(payload.get("draft", False)),
                        "prerelease": bool(payload.get("prerelease", False)),
                        "make_latest": payload.get("make_latest"),
                    }
                    mock.next_id += 1
                    mock.releases.append(release)
                    if mock.hide_created_in_next_list:
                        mock.hidden_from_list = payload["tag_name"]
                        mock.hide_created_in_next_list = False
                self._json(201, release)

            def do_PATCH(self):
                length = int(self.headers.get("Content-Length", "0"))
                payload = json.loads(self.rfile.read(length) or b"{}")
                with mock.lock:
                    mock.requests.append(("PATCH", self.path))
                    if mock.fail_patch > 0:
                        mock.fail_patch -= 1
                        self._json(500, {"message": "simulated patch failure"})
                        return
                    release_id = int(self.path.rsplit("/", 1)[1])
                    release = next(
                        (r for r in mock.releases if r["id"] == release_id), None
                    )
                    if release is None:
                        self._json(404, {"message": "Not Found"})
                        return
                    release.update(payload)
                self._json(200, release)

        self.server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        self.thread = threading.Thread(target=self.server.serve_forever, daemon=True)
        self.thread.start()

    @property
    def url(self):
        return f"http://127.0.0.1:{self.server.server_address[1]}"

    def close(self):
        self.server.shutdown()
        self.server.server_close()
        self.thread.join(timeout=5)

    def add_existing_release(self, tag, *, prerelease=False, draft=False):
        self.releases.append(
            {
                "id": self.next_id,
                "tag_name": tag,
                "target_commitish": "fixture",
                "name": f"MirvMon {tag}",
                "body": f"Existing release {tag}",
                "draft": draft,
                "prerelease": prerelease,
            }
        )
        self.next_id += 1

    def add_release_for_tag(self, tag, digest):
        body = (
            "Fixture notes\n\nContainer image digest: `"
            + digest
            + "`\n\n<!-- mirvmon-image-digest: "
            + digest
            + " -->\n"
        )
        self.releases.append(
            {
                "id": self.next_id,
                "tag_name": tag,
                "target_commitish": "fixture",
                "name": f"MirvMon {tag}",
                "body": body,
                "draft": False,
                "prerelease": False,
            }
        )
        self.next_id += 1


class ReleaseLifecycleTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        self.repo = self.root / "repo"
        self.remote = self.root / "remote.git"
        self.repo.mkdir()
        self.notes = self.root / "notes.md"
        self.notes.write_text("Release notes body.\n", encoding="utf-8")
        self.github = MockGitHub()
        self.addCleanup(self.github.close)
        self.crane_state = self.root / "crane-state.json"
        self.crane = self.root / "fake-crane"
        self.crane.write_text(
            "#!/usr/bin/env python3\n"
            "import json, os, sys\n"
            "from pathlib import Path\n"
            "path = Path(os.environ['FAKE_CRANE_STATE'])\n"
            "state = json.loads(path.read_text())\n"
            "state.setdefault('events', []).append(sys.argv[1:])\n"
            "def save():\n"
            "    path.write_text(json.dumps(state))\n"
            "def fail(message):\n"
            "    save()\n"
            "    print(message, file=sys.stderr)\n"
            "    raise SystemExit(1)\n"
            "cmd = sys.argv[1]\n"
            "if cmd == 'digest':\n"
            "    ref = sys.argv[2]\n"
            "    errors = state.setdefault('digest_errors', {})\n"
            "    if ref in errors and errors[ref]:\n"
            "        mode = errors[ref].pop(0)\n"
            "        save()\n"
            "        if mode == '503':\n"
            "            fail('Error: GET https://registry.test/v2/manifests: unexpected status code 503 Service Unavailable')\n"
            "        elif mode == '429':\n"
            "            fail('Error: GET https://registry.test/v2/manifests: TOOMANYREQUESTS: too many requests')\n"
            "        elif mode == 'auth':\n"
            "            fail('Error: GET https://registry.test/v2/manifests: UNAUTHORIZED: authentication required')\n"
            "        elif mode == 'timeout':\n"
            "            fail('Error: Get \"https://registry.test/v2/manifests\": dial tcp: i/o timeout')\n"
            "        elif mode == 'head404auth':\n"
            "            fail('HEAD request failed: unexpected status code 404 Not Found\\nError: GET https://registry.test/v2/manifests: UNAUTHORIZED: authentication required')\n"
            "        elif mode == '404':\n"
            "            fail('Error: GET https://registry.test/v2/manifests: unexpected status code 404 Not Found')\n"
            "        elif mode == 'bad':\n"
            "            print('not-a-digest'); raise SystemExit(0)\n"
            "        else:\n"
            "            fail('Error: unexpected fake crane digest mode ' + mode)\n"
            "    if '@' in ref:\n"
            "        digest = ref.split('@', 1)[1]\n"
            "        if digest in state['digests']:\n"
            "            print(digest); raise SystemExit(0)\n"
            "        fail('Error: GET https://registry.test/v2/manifests: MANIFEST_UNKNOWN: manifest unknown')\n"
            "    digest = state['tags'].get(ref)\n"
            "    if digest is None:\n"
            "        fail('Error: GET https://registry.test/v2/manifests: MANIFEST_UNKNOWN: manifest unknown')\n"
            "    print(digest)\n"
            "elif cmd == 'tag':\n"
            "    image, tag_name = sys.argv[2], sys.argv[3]\n"
            "    if state.get('fail_next_tag') == tag_name:\n"
            "        state['fail_next_tag'] = None; save(); raise SystemExit(1)\n"
            "    repo, digest = image.split('@', 1)\n"
            "    if digest not in state['digests']:\n"
            "        fail('Error: tag digest missing')\n"
            "    state['tags'][repo + ':' + tag_name] = digest\n"
            "    save()\n"
            "else:\n"
            "    raise SystemExit(2)\n",
            encoding="utf-8",
        )
        self.crane.chmod(0o755)
        self._git("init", "-q", "-b", "master", cwd=self.repo)
        self._git("config", "user.name", "Test", cwd=self.repo)
        self._git("config", "user.email", "test@example.invalid", cwd=self.repo)
        (self.repo / "file.txt").write_text("base\n", encoding="utf-8")
        self._git("add", "file.txt", cwd=self.repo)
        self._git("commit", "-q", "-m", "base", cwd=self.repo)
        self.base_commit = self._git("rev-parse", "HEAD", cwd=self.repo).strip()
        self._git("init", "--bare", "-q", str(self.remote), cwd=self.root)
        self._git("remote", "add", "origin", str(self.remote), cwd=self.repo)
        self._git("push", "-q", "origin", "master", cwd=self.repo)
        self.image = "ghcr.io/test/mirvmon"
        self.digest = "sha256:" + "a" * 64
        self.old_digest = "sha256:" + "b" * 64
        self.github.add_existing_release("v0.10.2")

    def _git(self, *args, cwd):
        result = subprocess.run(
            ["git", *args], cwd=cwd, capture_output=True, text=True, check=True
        )
        return result.stdout

    def new_commit(self, text):
        (self.repo / "file.txt").write_text(text, encoding="utf-8")
        self._git("add", "file.txt", cwd=self.repo)
        self._git("commit", "-q", "-m", text, cwd=self.repo)
        return self._git("rev-parse", "HEAD", cwd=self.repo).strip()

    def tag(self, name, commit):
        self._git("tag", name, commit, cwd=self.repo)

    def set_stable(self, commit):
        self._git("push", "-q", "--force", "origin", f"{commit}:refs/heads/stable", cwd=self.repo)

    def stable_commit(self):
        result = subprocess.run(
            ["git", "ls-remote", str(self.remote), "refs/heads/stable"],
            capture_output=True,
            text=True,
            check=True,
        )
        return result.stdout.strip().split()[0] if result.stdout.strip() else None

    def init_registry(self, tags=None, digests=None, fail_next_tag=None):
        self.crane_state.write_text(
            json.dumps(
                {
                    "digests": list(digests or [self.digest, self.old_digest]),
                    "tags": dict(tags or {}),
                    "fail_next_tag": fail_next_tag,
                }
            ),
            encoding="utf-8",
        )

    def registry_state(self):
        return json.loads(self.crane_state.read_text())

    def run_lifecycle(self, tag, commit, *, digest=None, git_bin="git"):
        env = os.environ.copy()
        env.update(
            {
                "GITHUB_TOKEN": "test-token",
                "FAKE_CRANE_STATE": str(self.crane_state),
            }
        )
        args = [
            sys.executable,
            str(SCRIPT),
            "--repo",
            "test/repo",
            "--tag",
            tag,
            "--commit",
            commit,
            "--image",
            self.image,
            "--digest",
            digest or self.digest,
            "--notes-file",
            str(self.notes),
            "--git-root",
            str(self.repo),
            "--remote",
            "origin",
            "--crane",
            str(self.crane),
            "--git",
            git_bin,
            "--api-url",
            self.github.url,
        ]
        return subprocess.run(
            args, env=env, capture_output=True, text=True, check=False
        )

    def test_successful_stable_release_promotes_all_verified_aliases(self):
        self.init_registry(
            tags={
                f"{self.image}:latest": self.old_digest,
                f"{self.image}:0": self.old_digest,
                f"{self.image}:0.10": self.old_digest,
                f"{self.image}:0.10.2": self.old_digest,
            }
        )
        self.set_stable(self.base_commit)
        commit = self.new_commit("release v0.11.0")
        self.tag("v0.11.0", commit)
        result = self.run_lifecycle("v0.11.0", commit)
        self.assertEqual(result.returncode, 0, result.stderr + result.stdout)
        state = self.registry_state()
        tags = state["tags"]
        for alias in ("0.11.0", f"sha-{commit[:7]}", "0.11", "0", "latest"):
            self.assertEqual(tags[f"{self.image}:{alias}"], self.digest, alias)
        self.assertEqual(tags[f"{self.image}:0.10"], self.old_digest)
        self.assertEqual(self.stable_commit(), commit)
        self.assertEqual(len(self.github.releases), 2)
        release = next(r for r in self.github.releases if r["tag_name"] == "v0.11.0")
        self.assertFalse(release["prerelease"])
        self.assertEqual(release["make_latest"], "true")
        self.assertIn(f"mirvmon-image-digest: {self.digest}", release["body"])

    def test_eventually_consistent_release_list_still_promotes_created_release(self):
        self.init_registry(
            tags={
                f"{self.image}:latest": self.old_digest,
                f"{self.image}:0": self.old_digest,
                f"{self.image}:0.11": self.old_digest,
            }
        )
        self.set_stable(self.base_commit)
        self.github.hide_created_in_next_list = True
        commit = self.new_commit("release v0.11.3")
        self.tag("v0.11.3", commit)
        result = self.run_lifecycle("v0.11.3", commit)
        self.assertEqual(result.returncode, 0, result.stderr + result.stdout)
        tags = self.registry_state()["tags"]
        for alias in ("0.11.3", f"sha-{commit[:7]}", "0.11", "0", "latest"):
            self.assertEqual(tags[f"{self.image}:{alias}"], self.digest, alias)
        self.assertEqual(self.stable_commit(), commit)
        release = next(
            r for r in self.github.releases if r["tag_name"] == "v0.11.3"
        )
        self.assertIn(f"mirvmon-image-digest: {self.digest}", release["body"])

    def test_higher_unreleased_git_tag_does_not_block_latest(self):
        self.github.add_existing_release("v0.11.0")
        self.set_stable(self.base_commit)
        commit = self.new_commit("release v0.11.1 with failed v0.12.0 tag")
        self.tag("v0.11.0", self.base_commit)
        self.tag("v0.11.1", commit)
        self.tag("v0.12.0", commit)
        self.init_registry(
            tags={f"{self.image}:latest": self.old_digest, f"{self.image}:0": self.old_digest}
        )
        result = self.run_lifecycle("v0.11.1", commit)
        self.assertEqual(result.returncode, 0, result.stderr + result.stdout)
        tags = self.registry_state()["tags"]
        self.assertEqual(tags[f"{self.image}:latest"], self.digest)
        self.assertEqual(tags[f"{self.image}:0"], self.digest)
        self.assertEqual(tags[f"{self.image}:0.11"], self.digest)
        self.assertEqual(self.stable_commit(), commit)

    def test_late_backport_is_published_without_moving_latest_major_or_stable(self):
        self.github.add_existing_release("v0.11.0")
        new_commit = self.new_commit("current stable v0.11.0")
        self.tag("v0.11.0", new_commit)
        self.set_stable(new_commit)
        backport_commit = self.new_commit("late backport v0.10.5")
        self.tag("v0.10.5", backport_commit)
        self.init_registry(
            tags={
                f"{self.image}:latest": self.old_digest,
                f"{self.image}:0": self.old_digest,
                f"{self.image}:0.10": self.old_digest,
            }
        )
        result = self.run_lifecycle("v0.10.5", backport_commit)
        self.assertEqual(result.returncode, 0, result.stderr + result.stdout)
        tags = self.registry_state()["tags"]
        self.assertEqual(tags[f"{self.image}:0.10.5"], self.digest)
        self.assertEqual(tags[f"{self.image}:0.10"], self.digest)
        self.assertEqual(tags[f"{self.image}:latest"], self.old_digest)
        self.assertEqual(tags[f"{self.image}:0"], self.old_digest)
        self.assertEqual(self.stable_commit(), new_commit)
        release = next(r for r in self.github.releases if r["tag_name"] == "v0.10.5")
        self.assertEqual(release["make_latest"], "false")

    def test_prerelease_does_not_touch_latest_stable_or_floating_aliases(self):
        self.github.add_existing_release("v0.11.0")
        self.set_stable(self.base_commit)
        commit = self.new_commit("prerelease v0.12.0-rc.1")
        self.tag("v0.12.0-rc.1", commit)
        self.init_registry(tags={f"{self.image}:latest": self.old_digest})
        result = self.run_lifecycle("v0.12.0-rc.1", commit)
        self.assertEqual(result.returncode, 0, result.stderr + result.stdout)
        tags = self.registry_state()["tags"]
        self.assertEqual(tags[f"{self.image}:0.12.0-rc.1"], self.digest)
        self.assertEqual(tags[f"{self.image}:sha-{commit[:7]}"], self.digest)
        self.assertEqual(tags[f"{self.image}:latest"], self.old_digest)
        self.assertNotIn(f"{self.image}:0.12", tags)
        self.assertNotIn(f"{self.image}:0", tags)
        self.assertEqual(self.stable_commit(), self.base_commit)
        release = next(
            r for r in self.github.releases if r["tag_name"] == "v0.12.0-rc.1"
        )
        self.assertTrue(release["prerelease"])

    def test_release_api_failure_publishes_nothing_and_resumes_cleanly(self):
        self.set_stable(self.base_commit)
        commit = self.new_commit("release v0.11.0")
        self.tag("v0.11.0", commit)
        self.init_registry(tags={f"{self.image}:latest": self.old_digest})
        self.github.fail_create = 1
        first = self.run_lifecycle("v0.11.0", commit)
        self.assertNotEqual(first.returncode, 0)
        self.assertEqual(self.registry_state()["tags"], {f"{self.image}:latest": self.old_digest})
        self.assertEqual(self.stable_commit(), self.base_commit)
        self.assertFalse(any(r["tag_name"] == "v0.11.0" for r in self.github.releases))
        second = self.run_lifecycle("v0.11.0", commit)
        self.assertEqual(second.returncode, 0, second.stderr + second.stdout)
        tags = self.registry_state()["tags"]
        self.assertEqual(tags[f"{self.image}:latest"], self.digest)
        self.assertEqual(tags[f"{self.image}:0.11.0"], self.digest)
        self.assertEqual(self.stable_commit(), commit)

    def test_partial_tag_failure_leaves_latest_old_and_resumes(self):
        self.set_stable(self.base_commit)
        commit = self.new_commit("release v0.11.0")
        self.tag("v0.11.0", commit)
        self.init_registry(
            tags={f"{self.image}:latest": self.old_digest},
            fail_next_tag="latest",
        )
        first = self.run_lifecycle("v0.11.0", commit)
        self.assertNotEqual(first.returncode, 0)
        tags = self.registry_state()["tags"]
        self.assertEqual(tags[f"{self.image}:latest"], self.old_digest)
        self.assertEqual(tags[f"{self.image}:0.11.0"], self.digest)
        self.assertEqual(tags[f"{self.image}:0"], self.digest)
        self.assertEqual(self.stable_commit(), commit)
        self.assertEqual(
            len([r for r in self.github.releases if r["tag_name"] == "v0.11.0"]), 1
        )
        second = self.run_lifecycle("v0.11.0", commit)
        self.assertEqual(second.returncode, 0, second.stderr + second.stdout)
        tags = self.registry_state()["tags"]
        self.assertEqual(tags[f"{self.image}:latest"], self.digest)
        self.assertEqual(
            len([r for r in self.github.releases if r["tag_name"] == "v0.11.0"]), 1
        )

    def test_stable_push_failure_blocks_latest_and_resumes(self):
        self.set_stable(self.base_commit)
        commit = self.new_commit("release v0.11.0")
        self.tag("v0.11.0", commit)
        self.init_registry(
            tags={
                f"{self.image}:latest": self.old_digest,
                f"{self.image}:0": self.old_digest,
                f"{self.image}:0.11": self.old_digest,
            }
        )
        fail_file = self.root / "fail-git-push"
        fail_file.write_text("1", encoding="utf-8")
        real_git = subprocess.run(
            ["which", "git"], capture_output=True, text=True, check=True
        ).stdout.strip()
        git_wrapper = self.root / "fake-git"
        git_wrapper.write_text(
            "#!/usr/bin/env bash\n"
            "if [ \"$1\" = \"push\" ] && [ -f \"$FAKE_GIT_FAIL_FILE\" ]; then\n"
            "  rm -f \"$FAKE_GIT_FAIL_FILE\"; exit 1\n"
            "fi\n"
            f"exec {real_git!r} \"$@\"\n",
            encoding="utf-8",
        )
        git_wrapper.chmod(0o755)
        os.environ["FAKE_GIT_FAIL_FILE"] = str(fail_file)
        self.addCleanup(lambda: os.environ.pop("FAKE_GIT_FAIL_FILE", None))
        first = self.run_lifecycle("v0.11.0", commit, git_bin=str(git_wrapper))
        self.assertNotEqual(first.returncode, 0)
        tags = self.registry_state()["tags"]
        self.assertEqual(tags[f"{self.image}:0.11.0"], self.digest)
        self.assertEqual(tags[f"{self.image}:latest"], self.old_digest)
        self.assertEqual(tags[f"{self.image}:0.11"], self.old_digest)
        self.assertEqual(self.stable_commit(), self.base_commit)
        second = self.run_lifecycle("v0.11.0", commit, git_bin=str(git_wrapper))
        self.assertEqual(second.returncode, 0, second.stderr + second.stdout)
        tags = self.registry_state()["tags"]
        self.assertEqual(tags[f"{self.image}:latest"], self.digest)
        self.assertEqual(tags[f"{self.image}:0.11"], self.digest)
        self.assertEqual(self.stable_commit(), commit)

    def test_four_component_hotfix_promotes_documented_aliases(self):
        self.github.releases = []
        self.github.add_existing_release("v0.4.15")
        self.set_stable(self.base_commit)
        commit = self.new_commit("hotfix v0.4.15.2")
        self.tag("v0.4.15", self.base_commit)
        self.tag("v0.4.15.2", commit)
        self.init_registry(tags={f"{self.image}:latest": self.old_digest})
        result = self.run_lifecycle("v0.4.15.2", commit)
        self.assertEqual(result.returncode, 0, result.stderr + result.stdout)
        tags = self.registry_state()["tags"]
        for alias in (
            "0.4.15.2",
            f"sha-{commit[:7]}",
            "0.4.15",
            "0.4",
            "0",
            "latest",
        ):
            self.assertEqual(tags[f"{self.image}:{alias}"], self.digest, alias)
        self.assertEqual(self.stable_commit(), commit)

    def test_existing_release_with_different_digest_fails_before_tags(self):
        self.github.add_release_for_tag("v0.11.0", self.old_digest)
        self.set_stable(self.base_commit)
        commit = self.new_commit("release v0.11.0")
        self.tag("v0.11.0", commit)
        self.init_registry(tags={f"{self.image}:latest": self.old_digest})
        result = self.run_lifecycle("v0.11.0", commit)
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(
            self.registry_state()["tags"], {f"{self.image}:latest": self.old_digest}
        )

    def test_uncertain_immutable_tag_lookup_never_creates_marker_or_retags(self):
        commit = self.new_commit("release v0.11.1")
        self.tag("v0.11.1", commit)
        old_immutable = "sha256:" + "1" * 64
        new_immutable = "sha256:" + "2" * 64
        self.digest = new_immutable
        sha_tag = f"sha-{commit[:7]}"
        modes = ("503", "429", "auth", "timeout", "head404auth", "bad")
        for target in ("version", "sha"):
            for mode in modes:
                with self.subTest(target=target, mode=mode):
                    self.github.releases = []
                    self.github.add_existing_release("v0.10.2")
                    self.github.requests = []
                    tags = {f"{self.image}:latest": self.old_digest}
                    if target == "version":
                        tags[f"{self.image}:0.11.1"] = old_immutable
                        tags[f"{self.image}:{sha_tag}"] = old_immutable
                        errors = {f"{self.image}:0.11.1": [mode]}
                    else:
                        tags[f"{self.image}:{sha_tag}"] = old_immutable
                        errors = {f"{self.image}:{sha_tag}": [mode]}
                    self.crane_state.write_text(
                        json.dumps(
                            {
                                "digests": [new_immutable, self.old_digest],
                                "tags": tags,
                                "fail_next_tag": None,
                                "digest_errors": errors,
                            }
                        ),
                        encoding="utf-8",
                    )
                    result = self.run_lifecycle(
                        "v0.11.1", commit, digest=new_immutable
                    )
                    self.assertNotEqual(result.returncode, 0)
                    state = self.registry_state()
                    self.assertEqual(state["tags"], tags)
                    self.assertFalse(
                        any(event and event[0] == "tag" for event in state["events"])
                    )
                    self.assertFalse(
                        any(r["tag_name"] == "v0.11.1" for r in self.github.releases)
                    )
                    self.assertFalse(
                        any(method == "POST" for method, _ in self.github.requests)
                    )

    def test_uncertain_verified_digest_lookup_aborts_before_release_marker(self):
        commit = self.new_commit("release v0.11.2")
        self.tag("v0.11.2", commit)
        new_immutable = "sha256:" + "3" * 64
        self.digest = new_immutable
        self.crane_state.write_text(
            json.dumps(
                {
                    "digests": [new_immutable, self.old_digest],
                    "tags": {},
                    "fail_next_tag": None,
                    "digest_errors": {f"{self.image}@{new_immutable}": ["503"]},
                }
            ),
            encoding="utf-8",
        )
        result = self.run_lifecycle("v0.11.2", commit, digest=new_immutable)
        self.assertNotEqual(result.returncode, 0)
        state = self.registry_state()
        self.assertFalse(
            any(event and event[0] == "tag" for event in state["events"])
        )
        self.assertFalse(
            any(r["tag_name"] == "v0.11.2" for r in self.github.releases)
        )
        self.assertFalse(
            any(method == "POST" for method, _ in self.github.requests)
        )

    def test_confirmed_404_absent_tags_allow_normal_promotion(self):
        commit = self.new_commit("release v0.11.3")
        self.tag("v0.11.3", commit)
        self.init_registry()
        sha_tag = f"sha-{commit[:7]}"
        self.crane_state.write_text(
            json.dumps(
                {
                    "digests": [self.digest, self.old_digest],
                    "tags": {f"{self.image}:latest": self.old_digest},
                    "fail_next_tag": None,
                    "digest_errors": {
                        f"{self.image}:0.11.3": ["404"],
                        f"{self.image}:{sha_tag}": ["404"],
                    },
                }
            ),
            encoding="utf-8",
        )
        result = self.run_lifecycle("v0.11.3", commit)
        self.assertEqual(result.returncode, 0, result.stderr + result.stdout)
        tags = self.registry_state()["tags"]
        self.assertEqual(tags[f"{self.image}:0.11.3"], self.digest)
        self.assertEqual(tags[f"{self.image}:{sha_tag}"], self.digest)
        self.assertEqual(tags[f"{self.image}:latest"], self.digest)


class RegistryDigestTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        self.out_file = self.root / "stdout"
        self.err_file = self.root / "stderr"
        self.rc_file = self.root / "rc"
        self.script = self.root / "crane"
        self.script.write_text(
            "#!/usr/bin/env python3\n"
            "import sys\n"
            "from pathlib import Path\n"
            f"base = Path({str(self.root)!r})\n"
            "sys.stdout.write((base / 'stdout').read_text())\n"
            "sys.stderr.write((base / 'stderr').read_text())\n"
            "raise SystemExit(int((base / 'rc').read_text()))\n",
            encoding="utf-8",
        )
        self.script.chmod(0o755)
        self.registry = release_lifecycle.Registry(str(self.script), "registry.test/image")

    def call(self, rc, stdout="", stderr=""):
        self.out_file.write_text(stdout, encoding="utf-8")
        self.err_file.write_text(stderr, encoding="utf-8")
        self.rc_file.write_text(str(rc), encoding="utf-8")
        return self.registry.digest("registry.test/image:tag")

    def test_success_and_invalid_success_response(self):
        digest = "sha256:" + "a" * 64
        self.assertEqual(self.call(0, stdout=digest + "\n"), digest)
        for bad in ("", "not-a-digest", digest + "\nextra"):
            with self.subTest(stdout=bad):
                with self.assertRaises(release_lifecycle.LifecycleError):
                    self.call(0, stdout=bad)

    def test_only_confirmed_manifest_unknown_or_404_is_absent(self):
        for stderr in (
            "Error: GET https://registry.test/v2/image/manifests/tag: MANIFEST_UNKNOWN: manifest unknown",
            "Error: GET https://registry.test/v2/image/manifests/tag: MANIFEST_UNKNOWN",
            "Error: GET https://registry.test/v2/image/manifests/tag: unexpected status code 404 Not Found",
            "Error: GET https://registry.test/v2/image/manifests/tag: 404 page not found",
        ):
            with self.subTest(stderr=stderr):
                self.assertIsNone(self.call(1, stderr=stderr))

    def test_all_other_lookup_failures_raise(self):
        failures = {
            "503": "Error: GET https://registry.test/v2/image/manifests/tag: unexpected status code 503 Service Unavailable",
            "429": "Error: GET https://registry.test/v2/image/manifests/tag: TOOMANYREQUESTS: too many requests",
            "auth": "Error: GET https://registry.test/v2/image/manifests/tag: UNAUTHORIZED: authentication required",
            "403": "Error: GET https://registry.test/v2/image/manifests/tag: DENIED: denied",
            "timeout": 'Error: Get "https://registry.test/v2/image/manifests/tag": dial tcp: i/o timeout',
            "head404-auth": "HEAD request failed: unexpected status code 404 Not Found\n"
            "Error: GET https://registry.test/v2/image/manifests/tag: UNAUTHORIZED: authentication required",
            "unknown": "Error: something unexpected happened",
        }
        for name, stderr in failures.items():
            with self.subTest(name=name):
                with self.assertRaises(release_lifecycle.LifecycleError):
                    self.call(1, stderr=stderr)


if __name__ == "__main__":
    unittest.main()
