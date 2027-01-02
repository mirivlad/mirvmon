#!/usr/bin/env python3
"""Inspect, combine and remotely verify OCI image layouts for MirvMon releases."""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path
from typing import Any

OCI_LAYOUT_MEDIA = "application/vnd.oci.image.layout.version.v1+json"
INDEX_MEDIA = "application/vnd.oci.image.index.v1+json"
MANIFEST_MEDIA = "application/vnd.oci.image.manifest.v1+json"
ATTESTATION_TYPE = "application/vnd.docker.attestation.manifest.v1+json"
REQUIRED_ATTESTATIONS = {
    "https://spdx.dev/Document",
    "https://slsa.dev/provenance/v1",
}


class OciError(Exception):
    pass


def parse_platform(value: str) -> tuple[str, str]:
    parts = value.strip().split("/")
    if len(parts) != 2 or not all(parts):
        raise OciError(f"invalid platform {value!r}; expected os/arch")
    return parts[0], parts[1]


def parse_platforms(values: list[str] | str) -> list[str]:
    if isinstance(values, str):
        values = [item for item in values.replace(",", " ").split() if item]
    result: list[str] = []
    for value in values:
        os_name, arch = parse_platform(value)
        normalized = f"{os_name}/{arch}"
        if normalized in result:
            raise OciError(f"duplicate platform {normalized}")
        result.append(normalized)
    if not result:
        raise OciError("at least one platform is required")
    return result


def _digest_hex(digest: str) -> str:
    if not isinstance(digest, str) or not digest.startswith("sha256:"):
        raise OciError(f"unsupported digest {digest!r}")
    value = digest.split(":", 1)[1]
    if len(value) != 64 or any(ch not in "0123456789abcdef" for ch in value):
        raise OciError(f"invalid sha256 digest {digest!r}")
    return value


def _sha256(data: bytes) -> str:
    return "sha256:" + hashlib.sha256(data).hexdigest()


def _blob_path(layout: Path, digest: str) -> Path:
    return layout / "blobs" / "sha256" / _digest_hex(digest)


def _read_blob(layout: Path, descriptor: dict[str, Any], *, verify_hash: bool = True) -> bytes:
    if not isinstance(descriptor, dict):
        raise OciError("OCI descriptor must be an object")
    digest = descriptor.get("digest")
    path = _blob_path(layout, digest)
    if not path.is_file():
        raise OciError(f"missing OCI blob {digest}")
    data = path.read_bytes()
    size = descriptor.get("size")
    if type(size) is not int or size < 0 or len(data) != size:
        raise OciError(f"OCI blob {digest} size mismatch: expected {size}, got {len(data)}")
    if verify_hash and _sha256(data) != digest:
        raise OciError(f"OCI blob {digest} content hash mismatch")
    return data


def _load_json_blob(layout: Path, descriptor: dict[str, Any]) -> Any:
    try:
        return json.loads(_read_blob(layout, descriptor).decode("utf-8"))
    except (UnicodeDecodeError, json.JSONDecodeError) as exc:
        raise OciError(f"invalid JSON in OCI blob {descriptor.get('digest')}: {exc}") from exc


def _verify_file_blob(layout: Path, descriptor: dict[str, Any], *, verify_hash: bool) -> None:
    if verify_hash:
        _read_blob(layout, descriptor, verify_hash=True)
        return
    digest = descriptor.get("digest")
    path = _blob_path(layout, digest)
    if not path.is_file():
        raise OciError(f"missing OCI blob {digest}")
    size = descriptor.get("size")
    if type(size) is not int or path.stat().st_size != size:
        raise OciError(f"OCI blob {digest} size mismatch")


def _platform_string(platform: Any) -> str | None:
    if not isinstance(platform, dict):
        return None
    os_name = platform.get("os")
    arch = platform.get("architecture")
    if not isinstance(os_name, str) or not isinstance(arch, str):
        return None
    return f"{os_name}/{arch}"


def _attestation_predicates(layout: Path, descriptor: dict[str, Any]) -> set[str]:
    manifest = _load_json_blob(layout, descriptor)
    if not isinstance(manifest, dict) or manifest.get("artifactType") != ATTESTATION_TYPE:
        raise OciError(f"invalid attestation manifest {descriptor.get('digest')}")
    predicates: set[str] = set()
    for layer in manifest.get("layers", []):
        if not isinstance(layer, dict):
            raise OciError("attestation layer must be an object")
        predicate = (layer.get("annotations") or {}).get("in-toto.io/predicate-type")
        if predicate:
            predicates.add(predicate)
        _verify_file_blob(layout, layer, verify_hash=True)
    return predicates


def analyze_layout(layout: Path, expected_platforms: list[str]) -> dict[str, Any]:
    layout = Path(layout)
    if not layout.is_dir():
        raise OciError(f"OCI layout directory not found: {layout}")
    try:
        layout_marker = json.loads((layout / "oci-layout").read_text(encoding="utf-8"))
        index = json.loads((layout / "index.json").read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError) as exc:
        raise OciError(f"invalid OCI layout {layout}: {exc}") from exc
    if layout_marker != {"imageLayoutVersion": "1.0.0"}:
        raise OciError("unsupported oci-layout marker")
    top_descriptors = index.get("manifests")
    if not isinstance(top_descriptors, list) or len(top_descriptors) != 1:
        raise OciError("OCI layout index.json must contain exactly one top-level manifest")
    top_descriptor = top_descriptors[0]
    if top_descriptor.get("mediaType") != INDEX_MEDIA:
        raise OciError("OCI layout top-level manifest must be an image index")
    top_digest = top_descriptor.get("digest")
    top_index = _load_json_blob(layout, top_descriptor)
    if not isinstance(top_index, dict) or top_index.get("schemaVersion") != 2:
        raise OciError("invalid OCI image index")
    manifests = top_index.get("manifests")
    if not isinstance(manifests, list) or not manifests:
        raise OciError("OCI image index contains no manifests")

    expected = set(expected_platforms)
    platforms: dict[str, dict[str, Any]] = {}
    attestations: dict[str, list[dict[str, Any]]] = {}
    attestation_predicates: dict[str, set[str]] = {}
    for descriptor in manifests:
        if not isinstance(descriptor, dict) or descriptor.get("mediaType") != MANIFEST_MEDIA:
            raise OciError("OCI index contains unsupported manifest media type")
        annotations = descriptor.get("annotations") or {}
        platform = _platform_string(descriptor.get("platform"))
        is_attestation = annotations.get("vnd.docker.reference.type") == "attestation-manifest"
        manifest = _load_json_blob(layout, descriptor)
        if not isinstance(manifest, dict) or manifest.get("schemaVersion") != 2:
            raise OciError(f"invalid OCI manifest {descriptor.get('digest')}")
        if is_attestation:
            if platform != "unknown/unknown":
                raise OciError("attestation manifest must use unknown/unknown platform")
            reference = annotations.get("vnd.docker.reference.digest")
            if not isinstance(reference, str):
                raise OciError("attestation manifest lacks referenced digest")
            predicates = _attestation_predicates(layout, descriptor)
            attestation_predicates.setdefault(reference, set()).update(predicates)
            attestations.setdefault(reference, []).append(descriptor)
            continue
        if platform is None:
            raise OciError("image manifest descriptor lacks platform")
        if platform in platforms:
            raise OciError(f"duplicate image manifest for platform {platform}")
        config_descriptor = manifest.get("config")
        if not isinstance(config_descriptor, dict):
            raise OciError("image manifest lacks config")
        config = _load_json_blob(layout, config_descriptor)
        if not isinstance(config, dict):
            raise OciError("image config must be an object")
        config_platform = f"{config.get('os')}/{config.get('architecture')}"
        if config_platform != platform:
            raise OciError(
                f"manifest platform {platform} does not match config {config_platform}"
            )
        layers = manifest.get("layers")
        if not isinstance(layers, list):
            raise OciError("image manifest layers must be a list")
        for layer in layers:
            _verify_file_blob(layout, layer, verify_hash=True)
        platforms[platform] = {
            "manifest_digest": descriptor.get("digest"),
            "config_digest": config_descriptor.get("digest"),
            "attestation_digests": [],
        }
    for platform, info in platforms.items():
        manifests_for_platform = attestations.get(info["manifest_digest"], [])
        predicates = attestation_predicates.get(info["manifest_digest"], set())
        if not manifests_for_platform or not REQUIRED_ATTESTATIONS.issubset(predicates):
            raise OciError(
                f"missing SBOM/provenance attestation for {platform}: "
                f"predicates={sorted(predicates)}"
            )
        info["attestation_digests"] = sorted(
            str(item.get("digest")) for item in manifests_for_platform
        )
    found = set(platforms)
    if expected and found != expected:
        missing = sorted(expected - found)
        extra = sorted(found - expected)
        raise OciError(f"platform mismatch: missing={missing}, extra={extra}")
    ordered = expected_platforms or [p for p in platforms if p in found]
    return {
        "top_digest": top_digest,
        "platforms": {platform: platforms[platform] for platform in ordered},
    }


def extract_platform_layout(layout: Path, platform: str, output: Path) -> dict[str, Any]:
    """Derive an exact single-platform OCI layout from a combined layout.

    Trivy ignores ``--platform`` for multi-platform OCI layout directories and
    scans the first manifest. Scanning per-platform sub-layouts built from the
    same verified blobs avoids that ambiguity without rebuilding the image.
    """
    layout = Path(layout)
    output = Path(output)
    normalized = parse_platforms([platform])[0]
    source_info = analyze_layout(layout, [])
    if normalized not in source_info["platforms"]:
        raise OciError(f"platform {normalized} not found in {layout}")
    target_manifest = source_info["platforms"][normalized]["manifest_digest"]
    index = json.loads((layout / "index.json").read_text(encoding="utf-8"))
    top = _load_json_blob(layout, index["manifests"][0])
    selected: list[dict[str, Any]] = []
    platform_manifests = 0
    for descriptor in top.get("manifests", []):
        if not isinstance(descriptor, dict):
            raise OciError("OCI index manifest descriptor must be an object")
        descriptor_platform = _platform_string(descriptor.get("platform"))
        annotations = descriptor.get("annotations") or {}
        if descriptor_platform == normalized:
            selected.append(descriptor)
            platform_manifests += 1
            continue
        if (
            annotations.get("vnd.docker.reference.type") == "attestation-manifest"
            and annotations.get("vnd.docker.reference.digest") == target_manifest
        ):
            selected.append(descriptor)
    if platform_manifests != 1:
        raise OciError(
            f"expected one image manifest for {normalized} in {layout}, "
            f"found {platform_manifests}"
        )

    if output.exists():
        shutil.rmtree(output)
    (output / "blobs" / "sha256").mkdir(parents=True)
    (output / "oci-layout").write_text(
        '{"imageLayoutVersion":"1.0.0"}', encoding="utf-8"
    )
    for blob in (layout / "blobs" / "sha256").iterdir():
        if not blob.is_file():
            continue
        _digest_hex("sha256:" + blob.name)
        destination = output / "blobs" / "sha256" / blob.name
        try:
            os.link(blob, destination)
        except OSError:
            shutil.copyfile(blob, destination)
    top_index = {
        "schemaVersion": 2,
        "mediaType": INDEX_MEDIA,
        "manifests": selected,
    }
    top_bytes = json.dumps(top_index, separators=(",", ":"), sort_keys=True).encode("utf-8")
    top_digest = _sha256(top_bytes)
    (output / "blobs" / "sha256" / _digest_hex(top_digest)).write_bytes(top_bytes)
    index_payload = {
        "schemaVersion": 2,
        "mediaType": INDEX_MEDIA,
        "manifests": [
            {
                "mediaType": INDEX_MEDIA,
                "digest": top_digest,
                "size": len(top_bytes),
            }
        ],
    }
    (output / "index.json").write_text(
        json.dumps(index_payload, indent=2) + "\n", encoding="utf-8"
    )
    result = analyze_layout(output, [normalized])
    if result["platforms"][normalized] != source_info["platforms"][normalized]:
        raise OciError(f"extracted platform metadata mismatch for {normalized}")
    return result


def combine_layouts(layouts: list[Path], platforms: list[str], output: Path) -> dict[str, Any]:
    expected = parse_platforms(platforms)
    if len(layouts) != len(expected):
        raise OciError(
            f"expected {len(expected)} layouts for {expected}, got {len(layouts)}"
        )
    output = Path(output)
    if output.exists():
        shutil.rmtree(output)
    (output / "blobs" / "sha256").mkdir(parents=True)
    (output / "oci-layout").write_text('{"imageLayoutVersion":"1.0.0"}', encoding="utf-8")
    selected: dict[str, Path] = {}
    for layout in layouts:
        layout = Path(layout)
        info = analyze_layout(layout, [])
        if len(info["platforms"]) != 1:
            raise OciError(f"single-platform layout expected: {layout}")
        platform = next(iter(info["platforms"]))
        if platform not in expected:
            raise OciError(f"unexpected platform {platform} in {layout}")
        if platform in selected:
            raise OciError(f"duplicate layout for {platform}")
        selected[platform] = layout
        for blob in (layout / "blobs" / "sha256").iterdir():
            if not blob.is_file():
                continue
            _digest_hex("sha256:" + blob.name)
            destination = output / "blobs" / "sha256" / blob.name
            if destination.exists():
                if _sha256(destination.read_bytes()) != _sha256(blob.read_bytes()):
                    raise OciError(f"conflicting OCI blob {blob.name}")
                continue
            shutil.copyfile(blob, destination)
    if set(selected) != set(expected):
        raise OciError("missing input layouts for required platforms")
    combined_manifests: list[dict[str, Any]] = []
    for platform in expected:
        info = analyze_layout(selected[platform], [platform])
        layout = selected[platform]
        index = json.loads((layout / "index.json").read_text(encoding="utf-8"))
        top = _load_json_blob(layout, index["manifests"][0])
        platform_manifest_digest = info["platforms"][platform]["manifest_digest"]
        for descriptor in top.get("manifests", []):
            if _platform_string(descriptor.get("platform")) == platform:
                combined_manifests.append(descriptor)
                continue
            annotations = descriptor.get("annotations") or {}
            if (
                annotations.get("vnd.docker.reference.type")
                == "attestation-manifest"
                and annotations.get("vnd.docker.reference.digest")
                == platform_manifest_digest
            ):
                combined_manifests.append(descriptor)
        if info["top_digest"] != index["manifests"][0]["digest"]:
            raise OciError("unexpected top digest")
    top_index = {
        "schemaVersion": 2,
        "mediaType": INDEX_MEDIA,
        "manifests": combined_manifests,
    }
    top_bytes = json.dumps(top_index, separators=(",", ":"), sort_keys=True).encode("utf-8")
    top_digest = _sha256(top_bytes)
    top_path = output / "blobs" / "sha256" / _digest_hex(top_digest)
    top_path.write_bytes(top_bytes)
    index_payload = {
        "schemaVersion": 2,
        "mediaType": INDEX_MEDIA,
        "manifests": [
            {
                "mediaType": INDEX_MEDIA,
                "digest": top_digest,
                "size": len(top_bytes),
            }
        ],
    }
    (output / "index.json").write_text(
        json.dumps(index_payload, indent=2) + "\n", encoding="utf-8"
    )
    result = analyze_layout(output, expected)
    result["output"] = str(output)
    return result


def verify_remote_layout(
    layout: Path, reference: str, platforms: list[str], crane_bin: str
) -> dict[str, Any]:
    expected = parse_platforms(platforms)
    local = analyze_layout(layout, expected)
    digest_proc = subprocess.run(
        [crane_bin, "digest", reference],
        check=False,
        capture_output=True,
        text=True,
    )
    if digest_proc.returncode != 0:
        raise OciError(
            f"crane digest failed for {reference}: {digest_proc.stderr.strip()}"
        )
    remote_digest = digest_proc.stdout.strip()
    if remote_digest != local["top_digest"]:
        raise OciError(
            f"remote digest {remote_digest} does not match local {local['top_digest']}"
        )
    manifest_proc = subprocess.run(
        [crane_bin, "manifest", reference],
        check=False,
        capture_output=True,
        text=True,
    )
    if manifest_proc.returncode != 0:
        raise OciError(
            f"crane manifest failed for {reference}: {manifest_proc.stderr.strip()}"
        )
    try:
        remote_index = json.loads(manifest_proc.stdout)
    except json.JSONDecodeError as exc:
        raise OciError(f"invalid remote manifest JSON: {exc}") from exc
    index = json.loads((Path(layout) / "index.json").read_text(encoding="utf-8"))
    local_index = _load_json_blob(Path(layout), index["manifests"][0])
    if remote_index.get("manifests") != local_index.get("manifests"):
        raise OciError("remote manifest descriptors do not match local OCI layout")
    return local


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest="command", required=True)
    inspect_parser = sub.add_parser("inspect")
    inspect_parser.add_argument("--layout", required=True)
    inspect_parser.add_argument("--platforms", default="")
    inspect_parser.add_argument("--output-json")
    combine_parser = sub.add_parser("combine")
    combine_parser.add_argument("--output", required=True)
    combine_parser.add_argument("--platforms", required=True)
    combine_parser.add_argument("layouts", nargs="+")
    remote_parser = sub.add_parser("verify-remote")
    remote_parser.add_argument("--layout", required=True)
    remote_parser.add_argument("--reference", required=True)
    remote_parser.add_argument("--platforms", required=True)
    remote_parser.add_argument(
        "--crane", default=os.environ.get("CRANE_BIN", "crane")
    )
    args = parser.parse_args(argv)
    try:
        if args.command == "inspect":
            expected = parse_platforms(args.platforms) if args.platforms else []
            result = analyze_layout(Path(args.layout), expected)
            if args.output_json:
                Path(args.output_json).write_text(
                    json.dumps(result, indent=2) + "\n", encoding="utf-8"
                )
            print(json.dumps(result, indent=2))
        elif args.command == "combine":
            result = combine_layouts(
                [Path(item) for item in args.layouts],
                parse_platforms(args.platforms),
                Path(args.output),
            )
            print(json.dumps(result, indent=2))
        else:
            result = verify_remote_layout(
                Path(args.layout), args.reference, parse_platforms(args.platforms), args.crane
            )
            print(json.dumps(result, indent=2))
    except (OciError, OSError, ValueError) as exc:
        print(f"oci image error: {exc}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
