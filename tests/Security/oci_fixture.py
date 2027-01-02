"""Small valid OCI layout fixture builder for security policy tests."""
from __future__ import annotations

import hashlib
import json
from pathlib import Path

INDEX_MEDIA = "application/vnd.oci.image.index.v1+json"
MANIFEST_MEDIA = "application/vnd.oci.image.manifest.v1+json"
ATTESTATION_TYPE = "application/vnd.docker.attestation.manifest.v1+json"


def _write_blob(layout: Path, data: bytes) -> str:
    digest = "sha256:" + hashlib.sha256(data).hexdigest()
    path = layout / "blobs" / "sha256" / digest.split(":", 1)[1]
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_bytes(data)
    return digest


def _descriptor(digest: str, data: bytes, media_type: str, **extra):
    result = {"mediaType": media_type, "digest": digest, "size": len(data)}
    result.update(extra)
    return result


def build_layout(
    layout: Path,
    *,
    platform: str = "linux/amd64",
    include_attestation: bool = True,
    include_attestation_predicate: bool = True,
    layer_data: bytes = b"layer-data",
    config_extra: dict | None = None,
) -> dict:
    os_name, arch = platform.split("/")
    layout = Path(layout)
    (layout / "blobs" / "sha256").mkdir(parents=True, exist_ok=True)
    (layout / "oci-layout").write_text(
        '{"imageLayoutVersion":"1.0.0"}', encoding="utf-8"
    )
    layer = layer_data
    layer_digest = _write_blob(layout, layer)
    config_payload = {
        "architecture": arch,
        "os": os_name,
        "config": {},
        "rootfs": {"type": "layers", "diff_ids": []},
    }
    if config_extra:
        config_payload.update(config_extra)
    config_data = json.dumps(config_payload, separators=(",", ":")).encode()
    config_digest = _write_blob(layout, config_data)
    manifest_payload = {
        "schemaVersion": 2,
        "mediaType": MANIFEST_MEDIA,
        "config": _descriptor(
            config_digest,
            config_data,
            "application/vnd.oci.image.config.v1+json",
        ),
        "layers": [
            _descriptor(
                layer_digest,
                layer,
                "application/vnd.oci.image.layer.v1.tar+gzip",
            )
        ],
    }
    manifest_data = json.dumps(manifest_payload, separators=(",", ":")).encode()
    manifest_digest = _write_blob(layout, manifest_data)
    manifests = [
        _descriptor(
            manifest_digest,
            manifest_data,
            MANIFEST_MEDIA,
            platform={"architecture": arch, "os": os_name},
        )
    ]
    attestation_digest = None
    if include_attestation:
        empty_config = b"{}"
        empty_digest = _write_blob(layout, empty_config)
        predicates = ["https://slsa.dev/provenance/v1"]
        if include_attestation_predicate:
            predicates.insert(0, "https://spdx.dev/Document")
        layers = []
        for index, predicate in enumerate(predicates):
            payload = json.dumps({"_type": predicate, "index": index}).encode()
            digest = _write_blob(layout, payload)
            layers.append(
                _descriptor(
                    digest,
                    payload,
                    "application/vnd.in-toto+json",
                    annotations={"in-toto.io/predicate-type": predicate},
                )
            )
        attestation_payload = {
            "schemaVersion": 2,
            "mediaType": MANIFEST_MEDIA,
            "artifactType": ATTESTATION_TYPE,
            "config": _descriptor(
                empty_digest,
                empty_config,
                "application/vnd.oci.empty.v1+json",
            ),
            "layers": layers,
            "subject": {
                "mediaType": MANIFEST_MEDIA,
                "digest": manifest_digest,
                "size": len(manifest_data),
            },
        }
        attestation_data = json.dumps(
            attestation_payload, separators=(",", ":")
        ).encode()
        attestation_digest = _write_blob(layout, attestation_data)
        manifests.append(
            _descriptor(
                attestation_digest,
                attestation_data,
                MANIFEST_MEDIA,
                platform={"architecture": "unknown", "os": "unknown"},
                annotations={
                    "vnd.docker.reference.type": "attestation-manifest",
                    "vnd.docker.reference.digest": manifest_digest,
                },
            )
        )
    top_index = {
        "schemaVersion": 2,
        "mediaType": INDEX_MEDIA,
        "manifests": manifests,
    }
    top_data = json.dumps(top_index, separators=(",", ":"), sort_keys=True).encode()
    top_digest = _write_blob(layout, top_data)
    index_json = {
        "schemaVersion": 2,
        "mediaType": INDEX_MEDIA,
        "manifests": [
            _descriptor(top_digest, top_data, INDEX_MEDIA),
        ],
    }
    (layout / "index.json").write_text(
        json.dumps(index_json, indent=2) + "\n", encoding="utf-8"
    )
    return {
        "top_digest": top_digest,
        "platform": platform,
        "manifest_digest": manifest_digest,
        "config_digest": config_digest,
        "attestation_digest": attestation_digest,
        "manifest_data": manifest_data,
        "top_data": top_data,
    }
