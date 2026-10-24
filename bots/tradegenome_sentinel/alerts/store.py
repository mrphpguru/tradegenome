"""Alert storage per market (34_ALERTS.md), under storage/bot-sentinel/alerts/<market>/ (in git, daily backup):

  alerts.json   settings + the trader's price / zone alerts      written ONLY by the viewer server (the page)
  fired.jsonl   every alert that fired, append-only             written ONLY by the alert loop (alerts/__main__.py)
  state.json    the loop's bookkeeping (setups seen, arming)     written ONLY by the alert loop

One writer per file, so the page and the loop never overwrite each other: a one-time alert is "done" when its id is
in fired.jsonl, never by editing alerts.json. Writes go to a temporary file and are renamed into place.
"""
from __future__ import annotations

import json
import os
import secrets
import threading
from dataclasses import dataclass
from datetime import UTC, datetime
from decimal import Decimal, InvalidOperation
from pathlib import Path

from bots.tradegenome_sentinel.data import native

ROOT = native.STORAGE / "alerts"
SETUP_TFS = ("1M", "3M", "5M", "15M")


@dataclass(frozen=True)
class Market:
    key: str
    label: str
    pair: str
    port: int
    dp: int
    tracker: Path  # the Stage A forward tracker's folder (research/stagea_forward.mjs)
    setup_tfs: tuple[str, ...]  # default setup alerts (owner decision 2026-10-24)


MARKETS = {
    "xau": Market("xau", "GOLD", "B-XAU_USDT", 8766, 2, native.STORAGE / "stagea_forward", ("5M",)),
    "natgas": Market("natgas", "NATGAS", "B-NATGAS_USDT", 8768, 3,
                     native.STORAGE / "instruments" / "natgas" / "stagea_forward", ("15M",)),
}
_lock = threading.Lock()


def folder(m: Market, root: Path = ROOT) -> Path:
    return root / m.key


def now_iso() -> str:
    return datetime.now(UTC).isoformat(timespec="seconds")


def _write(path: Path, obj) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(path.suffix + ".tmp")
    tmp.write_text(json.dumps(obj, indent=1, default=str), encoding="utf-8", newline="\n")
    os.replace(tmp, path)


def _read(path: Path, default):
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return default


def default_settings(m: Market) -> dict:
    return {"setup_tfs": list(m.setup_tfs), "sound": True, "session_only": True}


def load(m: Market, root: Path = ROOT) -> dict:
    """{"settings": {...}, "alerts": [...]}, with defaults for anything missing."""
    d = _read(folder(m, root) / "alerts.json", {})
    s = {**default_settings(m), **(d.get("settings") or {})}
    s["setup_tfs"] = [t for t in s["setup_tfs"] if t in SETUP_TFS]
    return {"settings": s, "alerts": [a for a in d.get("alerts") or [] if isinstance(a, dict) and a.get("id")]}


# ---- the viewer's writes (page actions) ---------------------------------------------------------------------------

def _price(v) -> Decimal:
    try:
        p = Decimal(str(v))
    except (InvalidOperation, ValueError):
        raise ValueError("price must be a number") from None
    if not p.is_finite() or p <= 0:
        raise ValueError("price must be positive")
    return p


def add(m: Market, body: dict, last_price, root: Path = ROOT) -> dict:
    """A price alert ({kind: price, level}) or a zone alert ({kind: zone, zone: {key, tf, kind, side, top, bottom}}).
    The direction of a price alert is set from the last price: a level above it fires on the way up, below it on the
    way down. `repeat` False (default) = once."""
    kind = body.get("kind")
    a = {"id": secrets.token_hex(6), "kind": kind, "created_utc": now_iso(), "repeat": bool(body.get("repeat")),
         "note": str(body.get("note") or "")[:120]}
    last = _price(last_price) if last_price not in (None, "") else None
    if kind == "price":
        level = _price(body.get("level"))
        if last is None:
            raise ValueError("no live price yet; try again in a moment")
        if level == last:
            raise ValueError("the level equals the last price")
        a.update(level=str(level), direction="above" if level > last else "below", price_at_create=str(last))
    elif kind == "zone":
        z = body.get("zone") or {}
        top, bottom = _price(z.get("top")), _price(z.get("bottom"))
        if bottom > top:
            top, bottom = bottom, top
        a.update(zone={"key": str(z.get("key") or ""), "tf": str(z.get("tf") or ""), "kind": str(z.get("kind") or "zone"),
                       "side": str(z.get("side") or ""), "top": str(top), "bottom": str(bottom)},
                 price_at_create=None if last is None else str(last))
    else:
        raise ValueError("kind must be price or zone")
    with _lock:
        d = load(m, root)
        d["alerts"].append(a)
        _write(folder(m, root) / "alerts.json", d)
    return a


def delete(m: Market, alert_id: str, root: Path = ROOT) -> bool:
    with _lock:
        d = load(m, root)
        keep = [a for a in d["alerts"] if a["id"] != alert_id]
        if len(keep) == len(d["alerts"]):
            return False
        d["alerts"] = keep
        _write(folder(m, root) / "alerts.json", d)
        return True


def set_settings(m: Market, patch: dict, root: Path = ROOT) -> dict:
    with _lock:
        d = load(m, root)
        s = d["settings"]
        if "setup_tfs" in patch:
            s["setup_tfs"] = [t for t in SETUP_TFS if t in (patch["setup_tfs"] or [])]
        for k in ("sound", "session_only"):
            if k in patch:
                s[k] = bool(patch[k])
        _write(folder(m, root) / "alerts.json", d)
        return s


# ---- the loop's writes --------------------------------------------------------------------------------------------

def fired(m: Market, root: Path = ROOT, limit: int | None = None) -> list[dict]:
    p = folder(m, root) / "fired.jsonl"
    try:
        rows = [json.loads(x) for x in p.read_text(encoding="utf-8").splitlines() if x.strip()]
    except (OSError, ValueError):
        return []
    return rows[-limit:] if limit else rows


def record(m: Market, row: dict, root: Path = ROOT) -> None:
    p = folder(m, root) / "fired.jsonl"
    p.parent.mkdir(parents=True, exist_ok=True)
    with open(p, "a", encoding="utf-8", newline="\n") as f:
        f.write(json.dumps(row, default=str) + "\n")


def load_state(m: Market, root: Path = ROOT) -> dict | None:
    return _read(folder(m, root) / "state.json", None)


def save_state(m: Market, state: dict, root: Path = ROOT) -> None:
    _write(folder(m, root) / "state.json", state)


def view(m: Market, root: Path = ROOT, limit: int = 30) -> dict:
    """What the page shows: settings, alerts still active (one-time alerts that fired are listed as done), history."""
    d = load(m, root)
    hist = fired(m, root)
    done = {r.get("alert_id") for r in hist if r.get("alert_id")}
    for a in d["alerts"]:
        a["active"] = a["repeat"] or a["id"] not in done
    return {"market": m.key, "label": m.label, **d, "fired": hist[-limit:][::-1]}
