#!/usr/bin/env python3
"""Synthetic Docker archive validation regressions (no Docker daemon required)."""
import gzip
import hashlib
import io
import json
import runpy
import tarfile
import unittest
from pathlib import Path

verify = runpy.run_path(str(Path(__file__).resolve().parents[1] / "scripts" / "verify-candidate-archive.py"))["verify"]


def layer_bytes(payload):
    layer = io.BytesIO()
    with tarfile.open(fileobj=layer, mode="w") as writer:
        member = tarfile.TarInfo("fixture.txt")
        member.size = len(payload)
        writer.addfile(member, io.BytesIO(payload))
    return layer.getvalue()


def create_fixture(case="valid"):
    revision = "a" * 40
    version = "0.1.0-dev.10"
    platform = "linux/amd64"
    manifest = {
        "format": 1, "kind": "development-preview", "source_revision": revision,
        "version": version, "platform": platform, "images": {},
    }
    entries = []
    raw = layer_bytes(b"synthetic raw layer")
    uncompressed_gzip = layer_bytes(b"synthetic gzip layer")
    layer_paths = ["shared/raw.tar", "shared/gzip.blob"]
    diff_ids = ["sha256:" + hashlib.sha256(data).hexdigest() for data in (raw, uncompressed_gzip)]
    files = {layer_paths[0]: raw, layer_paths[1]: gzip.compress(uncompressed_gzip)}
    if case == "corrupt_raw":
        files[layer_paths[0]] = layer_bytes(b"different raw layer")
    if case == "corrupt_gzip":
        files[layer_paths[1]] = gzip.compress(layer_bytes(b"different gzip layer"))
    if case == "invalid_gzip":
        files[layer_paths[1]] = b"\x1f\x8bnot a gzip layer"
    if case == "unsupported_zstd":
        files[layer_paths[1]] = b"\x28\xb5\x2f\xfdnot supported"
    if case == "missing_layer":
        del files[layer_paths[0]]
    for kind in ("app", "web", "db"):
        config = json.dumps({
            "architecture": "arm64" if case == "wrong_arch" and kind == "app" else "amd64",
            "os": "linux", "config": {"Labels": {"org.opencontainers.image.revision": revision}},
            "rootfs": {"diff_ids": ["sha256:" + "b" * 64, diff_ids[1]]
                       if case == "conflicting_shared_id" and kind == "app" else diff_ids},
            "demo": kind,
        }).encode()
        image_hash = hashlib.sha256(config).hexdigest()
        tag = f"phurl-offline-{kind}:{version}-{revision}-amd64"
        config_name = "blobs/sha256/" + image_hash if kind != "db" else image_hash + ".json"
        manifest["images"][kind] = {"image_id": "sha256:" + image_hash, "tag": tag}
        files[config_name] = config + (b" " if case == "tampered" and kind == "app" else b"")
        entries.append({"Config": config_name, "RepoTags": [tag], "Layers": layer_paths})
    if case == "duplicate_tag":
        entries[1]["RepoTags"] = entries[0]["RepoTags"]
    if case == "extra_tag":
        entries[0]["RepoTags"].append("phurl-experimental-baseline:local")
    if case == "wrong_config_path":
        entries[0]["Config"] = "../etc/config.json"
    if case == "extra_image":
        entries.append(entries[0])
    if case == "unsupported_component":
        manifest["images"]["baseline"] = manifest["images"]["app"]
    files["manifest.json"] = json.dumps(entries).encode()
    archive = io.BytesIO()
    with tarfile.open(fileobj=archive, mode="w:gz") as writer:
        for name, data in files.items():
            member = tarfile.TarInfo(name)
            member.size = len(data)
            writer.addfile(member, io.BytesIO(data))
        if case == "duplicate_member":
            member = tarfile.TarInfo("manifest.json")
            member.size = len(files["manifest.json"])
            writer.addfile(member, io.BytesIO(files["manifest.json"]))
    archive.seek(0)
    return archive, manifest


class VerifyArchiveTests(unittest.TestCase):
    def test_valid(self):
        self.assertEqual(verify(*create_fixture()), {"raw": 1, "gzip": 1})

    def test_refuses_unqualified_or_malformed_images(self):
        for case in ("wrong_arch", "tampered", "missing_layer", "duplicate_tag",
                     "extra_tag", "wrong_config_path", "extra_image",
                     "unsupported_component", "duplicate_member", "corrupt_raw",
                     "corrupt_gzip", "invalid_gzip", "unsupported_zstd",
                     "conflicting_shared_id"):
            with self.subTest(case=case), self.assertRaises(ValueError):
                verify(*create_fixture(case))


if __name__ == "__main__":
    unittest.main()
