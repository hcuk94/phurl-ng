#!/usr/bin/env python3
"""Validate the exact configs and explicit tags in a CI-produced Docker archive.

Read only; never extract the archive or load untrusted layers.
"""
import hashlib
import json
import re
import sys
import tarfile


def require(condition, message):
    if not condition:
        raise ValueError(message)


def verify(archive, manifest):
    require(manifest.get("format") == 1 and manifest.get("kind") == "development-preview",
            "invalid candidate manifest")
    revision = manifest.get("source_revision", "")
    require(re.fullmatch(r"[0-9a-f]{40}", revision), "invalid source revision")
    platform = manifest.get("platform")
    require(platform in {"linux/amd64", "linux/arm64"}, "unsupported platform")
    arch = platform.split("/")[1]
    version = manifest.get("version", "")
    require(re.fullmatch(r"(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:-[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?", version)
            and len(version) <= 70, "invalid version tag")
    images = manifest.get("images")
    require(isinstance(images, dict) and set(images) == {"app", "web", "db"}, "unsupported image set")
    expected = {}
    for kind, image in images.items():
        tag = f"phurl-offline-{kind}:{version}-{revision}-{arch}"
        require(image.get("tag") == tag, "unexpected candidate tag")
        identity = image.get("image_id", "")
        require(re.fullmatch(r"sha256:[0-9a-f]{64}", identity), "invalid image ID")
        expected[tag] = identity

    with tarfile.open(fileobj=archive, mode="r:gz") as contents:
        members = {}
        for member in contents:
            require(member.name not in members, "duplicate archive member")
            members[member.name] = member

        def read_small_json(name):
            member = members.get(name)
            require(member is not None and member.isfile() and 0 < member.size <= 1024 * 1024,
                    "missing or oversized JSON archive member")
            with contents.extractfile(member) as source:
                data = source.read()
            return data, json.loads(data)

        _, entries = read_small_json("manifest.json")
        require(isinstance(entries, list) and len(entries) == 3, "unexpected Docker manifest image set")
        seen = set()
        for entry in entries:
            tags = entry.get("RepoTags")
            require(isinstance(tags, list) and len(tags) == 1 and tags[0] in expected and tags[0] not in seen,
                    "unexpected or duplicate Docker archive tag")
            tag = tags[0]
            seen.add(tag)
            image_hash = expected[tag].removeprefix("sha256:")
            config_name = entry.get("Config")
            require(config_name in {image_hash + ".json", "blobs/sha256/" + image_hash},
                    "unexpected image config path")
            data, config = read_small_json(config_name)
            require(hashlib.sha256(data).hexdigest() == image_hash, "config digest does not match tested image")
            require(config.get("os") == "linux" and config.get("architecture") == arch,
                    "image platform mismatch")
            require(config.get("config", {}).get("Labels", {}).get("org.opencontainers.image.revision") == revision,
                    "image source-revision label mismatch")
            layers = entry.get("Layers")
            diff_ids = config.get("rootfs", {}).get("diff_ids")
            require(isinstance(layers, list) and isinstance(diff_ids, list) and len(layers) == len(diff_ids) > 0,
                    "image layer count mismatch")
            require(all(isinstance(layer, str) and layer in members and members[layer].isfile() for layer in layers),
                    "missing or non-file layer")
        require(seen == set(expected), "missing candidate image")


if __name__ == "__main__":
    if len(sys.argv) != 3:
        raise SystemExit("Usage: verify-candidate-archive.py ARCHIVE MANIFEST")
    with open(sys.argv[1], "rb") as archive, open(sys.argv[2], encoding="utf-8") as manifest_file:
        verify(archive, json.load(manifest_file))
    print("Verified exactly three versioned supported image tags, config identities and layer references.")
