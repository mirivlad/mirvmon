import json
import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "tools"))
import oci_image  # noqa: E402
from oci_fixture import build_layout  # noqa: E402


class PublishImageTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        build_layout(self.root / "amd64", platform="linux/amd64")
        build_layout(self.root / "arm64", platform="linux/arm64", layer_data=b"arm")
        self.layout = self.root / "combined"
        self.metadata = oci_image.combine_layouts(
            [self.root / "amd64", self.root / "arm64"],
            ["linux/amd64", "linux/arm64"],
            self.layout,
        )
        self.scan_log = self.root / "scan.log"
        self.crane_state = self.root / "crane-state.json"
        self.scan_script = self.root / "fake-scan.sh"
        self.scan_script.write_text(
            "#!/usr/bin/env bash\n"
            "if [ -n \"${TRIVY_INPUT:-}\" ]; then test -f \"$TRIVY_INPUT/index.json\" || exit 3; fi\n"
            "printf '%s|%s|%s|%s|%s\\n' \"$*\" \"${TRIVY_IMAGE_SRC:-}\" "
            "\"${TRIVY_INPUT:-}\" \"${EXPECTED_ARTIFACT:-}\" "
            "\"${EXPECTED_IMAGE_IDS_FILE:-}\" >> \"$FAKE_SCAN_LOG\"\n"
            "phase=local\n"
            "if [ \"${TRIVY_IMAGE_SRC:-}\" = \"remote\" ]; then phase=remote; fi\n"
            "if [ \"${FAKE_SCAN_FAIL:-}\" = \"$phase\" ]; then exit 1; fi\n"
            "if [ -n \"${FAKE_SCAN_FAIL_CONTAINS:-}\" ]; then\n"
            "  case \"$*\" in *\"$FAKE_SCAN_FAIL_CONTAINS\"*) exit 1;; esac\n"
            "fi\n"
            "exit 0\n",
            encoding="utf-8",
        )
        self.scan_script.chmod(0o755)
        self.crane = self.root / "fake-crane"
        self.crane.write_text(
            "#!/usr/bin/env python3\n"
            "import json, os, sys\n"
            "from pathlib import Path\n"
            "state_path = Path(os.environ['FAKE_CRANE_STATE'])\n"
            "def load():\n"
            "    return json.loads(state_path.read_text()) if state_path.exists() else {}\n"
            "def save(data):\n"
            "    state_path.write_text(json.dumps(data))\n"
            "cmd = sys.argv[1]\n"
            "if cmd == 'push':\n"
            "    state = load(); state.setdefault('pushes', []).append(sys.argv[3]); save(state)\n"
            "    if os.environ.get('FAKE_CRANE_FAIL') == 'push':\n"
            "        raise SystemExit(1)\n"
            "    state['layout'] = sys.argv[2]; state['ref'] = sys.argv[3]; save(state)\n"
            "elif cmd == 'digest':\n"
            "    state = load(); ref = sys.argv[2]\n"
            "    if ref != state.get('ref') or os.environ.get('FAKE_CRANE_BAD_DIGEST') == '1':\n"
            "        print('sha256:' + '0' * 64); raise SystemExit(0)\n"
            "    print(ref.split('@', 1)[1])\n"
            "elif cmd == 'manifest':\n"
            "    state = load(); layout = Path(state['layout'])\n"
            "    index = json.loads((layout / 'index.json').read_text())\n"
            "    digest = index['manifests'][0]['digest'].split(':', 1)[1]\n"
            "    print((layout / 'blobs' / 'sha256' / digest).read_text())\n"
            "else:\n"
            "    raise SystemExit(2)\n",
            encoding="utf-8",
        )
        self.crane.chmod(0o755)
        self.digest_out = self.root / "digest.json"

    def run_publish(self, extra_env=None):
        env = os.environ.copy()
        env.update(
            {
                "FAKE_SCAN_LOG": str(self.scan_log),
                "FAKE_CRANE_STATE": str(self.crane_state),
            }
        )
        if extra_env:
            env.update(extra_env)
        return subprocess.run(
            [
                sys.executable,
                str(ROOT / "tools/publish_image.py"),
                "--layout",
                str(self.layout),
                "--image",
                "ghcr.io/test/mirvmon",
                "--platforms",
                "linux/amd64,linux/arm64",
                "--profile",
                "app",
                "--exceptions",
                ".trivyignore.yaml",
                "--scan-script",
                str(self.scan_script),
                "--crane",
                str(self.crane),
                "--digest-out",
                str(self.digest_out),
            ],
            env=env,
            capture_output=True,
            text=True,
            check=False,
        )

    def test_success_scans_exact_layout_before_push_then_remote_scans(self):
        result = self.run_publish()
        self.assertEqual(result.returncode, 0, result.stderr + result.stdout)
        lines = self.scan_log.read_text().splitlines()
        self.assertEqual(len(lines), 3)
        local_fields = [lines[0].split("|"), lines[1].split("|")]
        remote_fields = lines[2].split("|")
        for fields, platform in zip(
            local_fields, ("linux/amd64", "linux/arm64")
        ):
            self.assertEqual(fields[0], f"{fields[2]} {platform}")
            self.assertEqual(fields[1], "")
            self.assertEqual(fields[2], fields[3])
            self.assertNotEqual(fields[2], str(self.layout))
            self.assertTrue(fields[2].endswith(platform.replace("/", "-")))
        self.assertNotEqual(local_fields[0][2], local_fields[1][2])
        self.assertEqual(remote_fields[1], "remote")
        self.assertEqual(remote_fields[2], "")
        self.assertEqual(
            remote_fields[3],
            f"ghcr.io/test/mirvmon@{self.metadata['top_digest']}",
        )
        pushed = json.loads(self.crane_state.read_text())["pushes"]
        self.assertEqual(
            pushed,
            [f"ghcr.io/test/mirvmon@{self.metadata['top_digest']}"],
        )
        digest_payload = json.loads(self.digest_out.read_text())
        self.assertEqual(digest_payload["digest"], self.metadata["top_digest"])
        self.assertEqual(
            set(digest_payload["platforms"]), {"linux/amd64", "linux/arm64"}
        )

    def test_local_scan_failure_prevents_public_push(self):
        result = self.run_publish({"FAKE_SCAN_FAIL": "local"})
        self.assertNotEqual(result.returncode, 0)
        self.assertFalse(self.crane_state.exists())
        self.assertFalse(self.digest_out.exists())

    def test_second_platform_local_scan_failure_prevents_public_push(self):
        result = self.run_publish({"FAKE_SCAN_FAIL_CONTAINS": "linux/arm64"})
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(len(self.scan_log.read_text().splitlines()), 2)
        self.assertFalse(self.crane_state.exists())
        self.assertFalse(self.digest_out.exists())

    def test_remote_scan_or_push_failure_prevents_verified_digest_output(self):
        result = self.run_publish({"FAKE_SCAN_FAIL": "remote"})
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(
            len(json.loads(self.crane_state.read_text())["pushes"]), 1
        )
        self.assertFalse(self.digest_out.exists())

        self.crane_state.unlink()
        result = self.run_publish({"FAKE_CRANE_FAIL": "push"})
        self.assertNotEqual(result.returncode, 0)
        self.assertFalse(self.digest_out.exists())

        self.crane_state.unlink()
        result = self.run_publish({"FAKE_CRANE_BAD_DIGEST": "1"})
        self.assertNotEqual(result.returncode, 0)
        self.assertFalse(self.digest_out.exists())


if __name__ == "__main__":
    unittest.main()
