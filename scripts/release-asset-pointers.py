#!/usr/bin/env python3
"""Keep >Git-blob-limit release artifacts as GitHub Release Assets.

GitHub rejects Git blobs over 100 MB (GH001). Release Factory publishes every
artifact to the immutable GitHub Release first; any file committed to a Git
distribution branch that exceeds the safe limit is replaced by a verifiable
`<file>.release-asset.json` pointer (name, bytes, sha256, tag, download URL).
A pointer is only written when the exact bytes are already published as a
release asset with a matching GitHub SHA-256 digest; otherwise this fails.
"""
from __future__ import annotations

import argparse
import hashlib
import json
from pathlib import Path

GIT_SAFE_LIMIT = 95 * 1024 * 1024
POINTER_SUFFIX = ".release-asset.json"
STORAGE = "github-release-asset"


def sha256(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def download_url(repo: str, tag: str, name: str) -> str:
    return "https:/" + "/github.com/" + repo + "/releases/download/" + tag + "/" + name


def load_asset_digests(path: Path) -> dict[str, str]:
    digests: dict[str, str] = {}
    for line in path.read_text(encoding="utf-8").splitlines():
        if not line.strip():
            continue
        name, digest = line.split("\t", 1)
        digests[name] = digest.strip()
    return digests


def externalize(root: Path, repo: str, tag: str, assets: dict[str, str], limit: int = GIT_SAFE_LIMIT) -> list[Path]:
    written: list[Path] = []
    for path in sorted(p for p in root.rglob("*") if p.is_file() and not p.name.endswith(POINTER_SUFFIX)):
        size = path.stat().st_size
        if size <= limit:
            continue
        digest = sha256(path)
        published = assets.get(path.name)
        if published != "sha256:" + digest:
            raise SystemExit(
                f"{path} is {size} bytes (over the Git limit) but is not published as release asset "
                f"{path.name} with digest sha256:{digest} (found {published!r})."
            )
        pointer = path.with_name(path.name + POINTER_SUFFIX)
        pointer.write_text(json.dumps({
            "schema": 1,
            "storage": STORAGE,
            "repository": repo,
            "tag": tag,
            "name": path.name,
            "bytes": size,
            "sha256": digest,
            "download_url": download_url(repo, tag, path.name),
        }, indent=2, sort_keys=True) + "\n", encoding="utf-8")
        path.unlink()
        written.append(pointer)
        print(f"Externalized {path} -> {pointer} ({size} bytes, sha256:{digest})")
    return written


def verify_pointer(pointer: Path, package: Path, tag: str) -> dict:
    data = json.loads(pointer.read_text(encoding="utf-8"))
    if data.get("schema") != 1 or data.get("storage") != STORAGE:
        raise SystemExit(f"{pointer}: invalid release-asset pointer")
    if data.get("name") != package.name or data.get("tag") != tag:
        raise SystemExit(f"{pointer}: name/tag mismatch")
    if not isinstance(data.get("bytes"), int) or data["bytes"] <= GIT_SAFE_LIMIT:
        raise SystemExit(f"{pointer}: pointer used for a Git-storable artifact")
    if len(str(data.get("sha256", ""))) != 64:
        raise SystemExit(f"{pointer}: invalid sha256")
    if package.exists():
        raise SystemExit(f"{pointer}: stale {package} must not coexist with its pointer")
    return data


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest="command", required=True)
    ext = sub.add_parser("externalize")
    ext.add_argument("root", type=Path)
    ext.add_argument("--repo", required=True)
    ext.add_argument("--tag", required=True)
    ext.add_argument("--assets", type=Path, required=True, help="TSV of published asset name and digest")
    args = parser.parse_args()
    externalize(args.root, args.repo, args.tag, load_asset_digests(args.assets))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
