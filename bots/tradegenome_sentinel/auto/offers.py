"""One-click offers: a decision the dry run would send, shown as "▶ Place … (PIN)" on the strategy's own card.

Two writers, never the same file (two processes):
- the auto job owns offers.json (each offer and its state: offered → placing → placed / resting → filled; or refused,
  failed, expired, cancelled);
- the trade bot only drops an approval file approvals/<id>.json after your PIN was right. The auto job takes it, acts on
  it once (an id with any intent line is never sent again, auto/execute.py) and deletes it.
"""
from __future__ import annotations

import json
import os
import re
from pathlib import Path

from bots.tradegenome_sentinel.data import native

ROOT = native.STORAGE / "auto"
OFFERS = ROOT / "offers.json"
APPROVALS = ROOT / "approvals"
LATE_ASKS = ROOT / "late"  # doc 109: "↻ Take it late" or a reply "take" on the card asks the auto job to check a missed setup
MARKET_EXPIRE_MS = 5 * 60_000   # owner 8 Dec 2026 (was 2 min, doc 98 §2): two cards at once need time for two PINs; the chase check runs again at the PIN
LIMIT_EXPIRE_MS = 30 * 60_000   # a resting-limit offer: 30 min to approve; price is checked again at the PIN
OPEN = ("offered",)
LIVE_STATES = ("offered", "placing", "resting")


def load(path: Path = OFFERS) -> dict:
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return {}


def save(offers: dict, path: Path = OFFERS) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(".tmp")
    tmp.write_text(json.dumps(offers, indent=1, ensure_ascii=False), encoding="utf-8")
    os.replace(tmp, path)


def save_markup(new: dict, path: Path = ROOT / "markup.json") -> None:
    """The card buttons per offer, written only by the card worker (so it never rewrites offers.json)."""
    try:
        cur = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        cur = {}
    cur.update(new)
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(".tmp")
    tmp.write_text(json.dumps(cur, ensure_ascii=False), encoding="utf-8")
    os.replace(tmp, path)


def markup(oid: str, path: Path = ROOT / "markup.json") -> dict | None:
    try:
        return json.loads(path.read_text(encoding="utf-8")).get(oid)
    except (OSError, ValueError):
        return None


def approve(pid: str, at_ms: int, root: Path = APPROVALS) -> None:
    """The trade bot, after a right PIN: one file per approval (atomic)."""
    root.mkdir(parents=True, exist_ok=True)
    tmp = root / f"{pid}.tmp"
    tmp.write_text(json.dumps({"id": pid, "at_ms": at_ms}), encoding="utf-8")
    os.replace(tmp, root / f"{pid}.json")


def approvals(root: Path = APPROVALS) -> list[dict]:
    try:
        files = sorted(root.glob("*.json"))
    except OSError:
        return []
    out = []
    for f in files:
        try:
            out.append({**json.loads(f.read_text(encoding="utf-8")), "_file": str(f)})
        except (OSError, ValueError):
            out.append({"id": f.stem, "_file": str(f)})
    return out


def done(approval: dict) -> None:
    try:
        os.remove(approval["_file"])
    except OSError:
        pass


def ask_late(market: str, engine: str, key: str, at_ms: int, root: Path = LATE_ASKS) -> None:
    """The trade bot, for ↻ Take it late or a reply "take" (doc 109): one file per ask. It only asks: the auto job checks
    the setup is still live and offers ▶ Place, which still needs your PIN."""
    root.mkdir(parents=True, exist_ok=True)
    name = re.sub(r"[^A-Za-z0-9_.-]", "_", f"{market}-{engine}-{key}")
    tmp = root / f"{name}.tmp"
    tmp.write_text(json.dumps({"market": market, "engine": engine, "key": str(key), "at_ms": at_ms}), encoding="utf-8")
    os.replace(tmp, root / f"{name}.json")


def late_asks(root: Path = LATE_ASKS) -> list[dict]:
    return approvals(root)
