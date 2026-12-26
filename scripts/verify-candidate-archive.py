#!/usr/bin/env python3
"""Validate the exact configs and explicit tags in a CI-produced Docker archive.

Read only; never extract the archive or load untrusted layers.
"""
import gzip
import hashlib
import json
import re
import sys
import tarfile
import zlib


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
        wanted_layers = {}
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
            for layer, diff_id in zip(layers, diff_ids):
                require(isinstance(layer, str) and layer in members and members[layer].isfile(),
                        "missing or non-file layer")
                require(isinstance(diff_id, str) and re.fullmatch(r"sha256:[0-9a-f]{64}", diff_id),
                        "invalid layer diff ID")
                if layer in wanted_layers:
                    require(wanted_layers[layer] == diff_id, "shared layer has conflicting diff IDs")
                else:
                    wanted_layers[layer] = diff_id
        require(seen == set(expected), "missing candidate image")

        # Docker save may use raw tar members (classic format) or gzip blobs
        # (OCI layout). The config's rootfs.diff_ids are hashes of uncompressed
        # layer bytes. Hash each referenced member once in archive offset order
        # so shared layers do not repeat work or rewind the outer gzip stream.
        formats = {"raw": 0, "gzip": 0}
        for name in sorted(wanted_layers, key=lambda key: members[key].offset_data):
            with contents.extractfile(members[name]) as source:
                magic = source.peek(4)[:4]
                if magic[:2] == b"\x1f\x8b":
                    formats["gzip"] += 1
                    try:
                        with gzip.GzipFile(fileobj=source) as uncompressed:
                            digest = hashlib.file_digest(uncompressed, "sha256").hexdigest()
                    except (OSError, EOFError, zlib.error) as error:
                        raise ValueError("invalid gzip candidate layer") from error
                else:
                    require(magic != b"\x28\xb5\x2f\xfd" and
                            not (len(magic) == 4 and (magic[0] & 0xf0) == 0x50 and magic[1:] == b"\x2a\x4d\x18"),
                            "unsupported zstd candidate layer")
                    formats["raw"] += 1
                    digest = hashlib.file_digest(source, "sha256").hexdigest()
            require("sha256:" + digest == wanted_layers[name], "layer bytes do not match config diff ID")
        return formats


if __name__ == "__main__":
    if len(sys.argv) != 3:
        raise SystemExit("Usage: verify-candidate-archive.py ARCHIVE MANIFEST")
    with open(sys.argv[1], "rb") as archive, open(sys.argv[2], encoding="utf-8") as manifest_file:
        formats = verify(archive, json.load(manifest_file))
    print("Verified exactly three versioned supported image tags, config identities and uncompressed layer digests.")
    print(f"Distinct verified layers: {formats['raw']} raw, {formats['gzip']} gzip.")
