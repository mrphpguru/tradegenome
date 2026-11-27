"""The STOP file (owner 27 Nov 2026: "a way to kill auto execution with immediate effect, e.g. my mobile stolen").

A file on the T40 that the auto job checks before anything else, every pass. While it exists nothing is planned and
nothing can be sent, whatever the panel's settings say (even if Laravel or the database is wrong or unreachable).
- set: Telegram /stop (decisions job, no PIN: it can only stop), or `python -m bots.tradegenome_sentinel.auto stop`.
- cleared: ONLY on the machine, `python -m bots.tradegenome_sentinel.auto start`. A stolen phone can stop, never start.
"""
from __future__ import annotations

import json
import os
from datetime import UTC, datetime
from pathlib import Path

from bots.tradegenome_sentinel.data import native

PATH = native.STORAGE / "auto" / "STOP"


def stopped(path: Path = PATH) -> dict | None:
    """The stop record while the file exists ({by, at, why}), else None. An unreadable file still means stopped."""
    if not path.exists():
        return None
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return {"by": "unknown", "at": None, "why": "the STOP file exists"}


def stop(by: str, why: str = "", path: Path = PATH) -> dict:
    rec = stopped(path) or {"by": by, "at": datetime.now(UTC).isoformat(timespec="seconds"), "why": why}
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(".tmp")
    with open(tmp, "w", encoding="utf-8") as f:
        f.write(json.dumps(rec))
        f.flush()
        os.fsync(f.fileno())
    os.replace(tmp, path)
    return rec


def start(path: Path = PATH) -> bool:
    """Machine only. True when a STOP file was removed."""
    try:
        path.unlink()
        return True
    except FileNotFoundError:
        return False
