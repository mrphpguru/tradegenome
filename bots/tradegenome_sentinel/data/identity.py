"""Dataset identity: a run names the exact bytes it read.

`dataset_id` = first 12 hex of SHA-256 over the files' bytes in file-name order — the same construction as the
coach's experiment dataset id, so the same two cache files give the same id in both projects.
"""
from __future__ import annotations

import hashlib
from collections.abc import Sequence
from dataclasses import dataclass
from pathlib import Path


@dataclass(frozen=True)
class FileIdentity:
    name: str
    size: int
    sha256: str


def file_identity(path: Path) -> FileIdentity:
    data = path.read_bytes()
    return FileIdentity(path.name, len(data), hashlib.sha256(data).hexdigest())


def dataset_id(paths: Sequence[Path]) -> str:
    h = hashlib.sha256()
    for path in sorted(paths, key=lambda p: p.name):
        h.update(path.read_bytes())
    return h.hexdigest()[:12]
