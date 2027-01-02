#!/usr/bin/env python3
"""Verify an exact multi-arch OCI layout, push it by digest, and verify remotely."""
from __future__ import annotations

import argparse
import json
import os
import subprocess
import sys
import tempfile
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
from oci_image import (  # noqa: E402
    OciError,
    analyze_layout,
    extract_platform_layout,
    parse_platforms,
    verify_remote_layout,
)


def run_scan(
    scan_script: str,
    image_ref: str,
    platforms: list[str],
    *,
    metadata_file: Path,
    profile: str,
    exceptions: str,
    layout: Path | None,
    remote: bool,
) -> None:
    env = os.environ.copy()
    env["IMAGE_PROFILE"] = profile
    env["EXCEPTIONS_FILE"] = exceptions
    env["EXPECTED_IMAGE_IDS_FILE"] = str(metadata_file)
    env.pop("EXPECTED_IMAGE_ID", None)
    if remote:
        env["TRIVY_IMAGE_SRC"] = "remote"
        env.pop("TRIVY_INPUT", None)
        env["EXPECTED_ARTIFACT"] = image_ref
    else:
        assert layout is not None
        env["TRIVY_INPUT"] = str(layout)
        env["EXPECTED_ARTIFACT"] = str(layout)
        env.pop("TRIVY_IMAGE_SRC", None)
    result = subprocess.run(
        ["bash", scan_script, image_ref, " ".join(platforms)],
        env=env,
        check=False,
    )
    if result.returncode != 0:
        phase = "remote" if remote else "local"
        raise OciError(f"{phase} image security gate failed for {image_ref}")


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--layout", required=True)
    parser.add_argument("--image", required=True)
    parser.add_argument("--platforms", required=True)
    parser.add_argument("--profile", default="app")
    parser.add_argument("--exceptions", default=".trivyignore.yaml")
    parser.add_argument(
        "--scan-script",
        default=os.environ.get("IMAGE_SCAN_SCRIPT", "tools/check_image_security.sh"),
    )
    parser.add_argument("--crane", default=os.environ.get("CRANE_BIN", "crane"))
    parser.add_argument("--digest-out", required=True)
    args = parser.parse_args(argv)

    try:
        platforms = parse_platforms(args.platforms)
        layout = Path(args.layout)
        metadata = analyze_layout(layout, platforms)
        top_digest = metadata["top_digest"]
        with tempfile.TemporaryDirectory() as tmp:
            metadata_file = Path(tmp) / "oci-metadata.json"
            metadata_file.write_text(
                json.dumps(metadata, indent=2) + "\n", encoding="utf-8"
            )
            for platform in platforms:
                platform_layout = Path(tmp) / "platforms" / platform.replace("/", "-")
                platform_metadata = extract_platform_layout(
                    layout, platform, platform_layout
                )
                if (
                    platform_metadata["platforms"][platform]
                    != metadata["platforms"][platform]
                ):
                    raise OciError(f"extracted OCI metadata mismatch for {platform}")
                run_scan(
                    args.scan_script,
                    str(platform_layout),
                    [platform],
                    metadata_file=metadata_file,
                    profile=args.profile,
                    exceptions=args.exceptions,
                    layout=platform_layout,
                    remote=False,
                )
            remote_ref = f"{args.image}@{top_digest}"
            print(f"==> Pushing verified OCI layout by digest: {remote_ref}")
            push = subprocess.run(
                [args.crane, "push", str(layout), remote_ref],
                check=False,
            )
            if push.returncode != 0:
                raise OciError(f"crane push failed for {remote_ref}")
            verify_remote_layout(layout, remote_ref, platforms, args.crane)
            run_scan(
                args.scan_script,
                remote_ref,
                platforms,
                metadata_file=metadata_file,
                profile=args.profile,
                exceptions=args.exceptions,
                layout=None,
                remote=True,
            )
        payload = {
            "image": args.image,
            "digest": top_digest,
            "platforms": metadata["platforms"],
        }
        output = Path(args.digest_out)
        output.parent.mkdir(parents=True, exist_ok=True)
        output.write_text(json.dumps(payload, indent=2) + "\n", encoding="utf-8")
        print(f"Verified and published digest {top_digest} for {args.image}")
    except (OciError, OSError, ValueError) as exc:
        print(f"publish image error: {exc}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
