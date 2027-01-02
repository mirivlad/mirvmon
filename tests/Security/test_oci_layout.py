import json
import os
import stat
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "tools"))
import oci_image  # noqa: E402
from oci_fixture import build_layout  # noqa: E402


class OciLayoutTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)

    def test_inspect_verifies_platform_manifest_config_and_attestations(self):
        info = build_layout(self.root / "amd64", platform="linux/amd64")
        result = oci_image.analyze_layout(self.root / "amd64", ["linux/amd64"])
        self.assertEqual(result["top_digest"], info["top_digest"])
        platform = result["platforms"]["linux/amd64"]
        self.assertEqual(platform["manifest_digest"], info["manifest_digest"])
        self.assertEqual(platform["config_digest"], info["config_digest"])
        self.assertEqual(platform["attestation_digests"], [info["attestation_digest"]])

    def test_missing_attestation_or_corrupted_blob_fails(self):
        build_layout(
            self.root / "missing",
            platform="linux/amd64",
            include_attestation=False,
        )
        with self.assertRaises(oci_image.OciError):
            oci_image.analyze_layout(self.root / "missing", ["linux/amd64"])

        build_layout(
            self.root / "no-sbom",
            platform="linux/amd64",
            include_attestation_predicate=False,
        )
        with self.assertRaises(oci_image.OciError):
            oci_image.analyze_layout(self.root / "no-sbom", ["linux/amd64"])

        info = build_layout(self.root / "corrupt", platform="linux/amd64")
        manifest_path = (
            self.root
            / "corrupt"
            / "blobs"
            / "sha256"
            / info["manifest_digest"].split(":", 1)[1]
        )
        manifest_path.write_bytes(manifest_path.read_bytes() + b"x")
        with self.assertRaises(oci_image.OciError):
            oci_image.analyze_layout(self.root / "corrupt", ["linux/amd64"])

    def test_wrong_or_incomplete_platform_set_fails(self):
        build_layout(self.root / "amd64", platform="linux/amd64")
        with self.assertRaises(oci_image.OciError):
            oci_image.analyze_layout(self.root / "amd64", ["linux/arm64"])
        with self.assertRaises(oci_image.OciError):
            oci_image.analyze_layout(
                self.root / "amd64", ["linux/amd64", "linux/arm64"]
            )

    def test_combine_builds_multi_platform_layout_and_rejects_bad_inputs(self):
        amd = build_layout(self.root / "amd64", platform="linux/amd64")
        arm = build_layout(
            self.root / "arm64",
            platform="linux/arm64",
            layer_data=b"arm-layer",
        )
        output = self.root / "combined"
        result = oci_image.combine_layouts(
            [self.root / "amd64", self.root / "arm64"],
            ["linux/amd64", "linux/arm64"],
            output,
        )
        self.assertNotIn(result["top_digest"], (amd["top_digest"], arm["top_digest"]))
        self.assertEqual(
            result["platforms"]["linux/amd64"]["manifest_digest"],
            amd["manifest_digest"],
        )
        self.assertEqual(
            result["platforms"]["linux/arm64"]["manifest_digest"],
            arm["manifest_digest"],
        )
        inspected = oci_image.analyze_layout(
            output, ["linux/amd64", "linux/arm64"]
        )
        self.assertEqual(inspected["top_digest"], result["top_digest"])

        with self.assertRaises(oci_image.OciError):
            oci_image.combine_layouts(
                [self.root / "amd64", self.root / "amd64"],
                ["linux/amd64", "linux/arm64"],
                self.root / "dup",
            )
        with self.assertRaises(oci_image.OciError):
            oci_image.combine_layouts(
                [self.root / "amd64"],
                ["linux/amd64", "linux/arm64"],
                self.root / "short",
            )

    def test_extract_platform_layout_preserves_exact_platform_blobs_metadata(self):
        build_layout(self.root / "amd64", platform="linux/amd64")
        build_layout(
            self.root / "arm64",
            platform="linux/arm64",
            layer_data=b"arm-layer",
        )
        combined = oci_image.combine_layouts(
            [self.root / "amd64", self.root / "arm64"],
            ["linux/amd64", "linux/arm64"],
            self.root / "combined",
        )
        for platform in ("linux/amd64", "linux/arm64"):
            extracted = self.root / f"extract-{platform.replace('/', '-')}"
            result = oci_image.extract_platform_layout(
                self.root / "combined", platform, extracted
            )
            self.assertNotEqual(result["top_digest"], combined["top_digest"])
            self.assertEqual(
                result["platforms"][platform],
                combined["platforms"][platform],
            )
            inspected = oci_image.analyze_layout(extracted, [platform])
            self.assertEqual(inspected["top_digest"], result["top_digest"])
            index = json.loads((extracted / "index.json").read_text(encoding="utf-8"))
            top_digest = index["manifests"][0]["digest"].split(":", 1)[1]
            top = json.loads(
                (extracted / "blobs" / "sha256" / top_digest).read_text(
                    encoding="utf-8"
                )
            )
            found_platforms = [
                f"{item['platform']['os']}/{item['platform']['architecture']}"
                for item in top["manifests"]
            ]
            self.assertIn(platform, found_platforms)
            self.assertEqual(
                len([item for item in found_platforms if item == platform]), 1
            )
            other = "linux/arm64" if platform == "linux/amd64" else "linux/amd64"
            self.assertNotIn(other, found_platforms)
        with self.assertRaises(oci_image.OciError):
            oci_image.extract_platform_layout(
                self.root / "combined", "linux/s390x", self.root / "missing"
            )

    def _fake_crane(self, *, digest: str, manifest_path: Path, mode: int = 0o755) -> Path:
        script = self.root / "fake-crane"
        script.write_text(
            "#!/usr/bin/env python3\n"
            "import sys\n"
            f"digest = {digest!r}\n"
            f"manifest = open({str(manifest_path)!r}, encoding='utf-8').read()\n"
            "if sys.argv[1] == 'digest':\n"
            "    print(digest)\n"
            "elif sys.argv[1] == 'manifest':\n"
            "    print(manifest)\n"
            "else:\n"
            "    raise SystemExit(2)\n",
            encoding="utf-8",
        )
        script.chmod(mode)
        return script

    def test_verify_remote_checks_digest_and_descriptors(self):
        info = build_layout(self.root / "amd64", platform="linux/amd64")
        top_path = self.root / "top.json"
        top_path.write_bytes(info["top_data"])
        crane = self._fake_crane(digest=info["top_digest"], manifest_path=top_path)
        result = oci_image.verify_remote_layout(
            self.root / "amd64", "registry.test/image@sha256:" + "0" * 64,
            ["linux/amd64"], str(crane),
        )
        self.assertEqual(result["top_digest"], info["top_digest"])

        bad_crane = self._fake_crane(
            digest="sha256:" + "1" * 64, manifest_path=top_path
        )
        with self.assertRaises(oci_image.OciError):
            oci_image.verify_remote_layout(
                self.root / "amd64", "registry.test/image@sha256:" + "0" * 64,
                ["linux/amd64"], str(bad_crane),
            )


if __name__ == "__main__":
    unittest.main()
