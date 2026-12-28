"""What happens to a strategy beside its trade's own steps, for "What happened" and "All alerts" (owner 28 Dec 2026: "If any things
happens to the strategy … must appear in What happened, finally all alerts"). Two parts:

  the alert loop writes (record only: in the lists, no Telegram, no pop-up):
    stage_rows(...)    a builder rule was put on paper, moved to another stage or taken off
    trouble_rows(...)  a strategy can't be worked out for TROUBLE_MS, and that it runs again
  the pages read (nothing is written):
    order_steps(...)   what the two order programs decided and did, as steps of the setup's own card: auto/legs_run.py (builder
                       rules) and auto/run.py (crypto setups). Their own files stay the record.
"""
from __future__ import annotations

import json
from datetime import UTC, datetime
from pathlib import Path

from bots.tradegenome_sentinel.data import native

DAY_MS = 86_400_000
TROUBLE_MS = 5 * 60_000  # a short hiccup (a database restart, one slow answer) is not news
STAGE = {"paper": "on paper", "one_click": "on One-click", "auto": "on Auto"}
DRY = "Dry run, nothing sent"
AUTO_LOG, AUTO_OFFERS, LEGS = native.STORAGE / "auto" / "log.jsonl", native.STORAGE / "auto" / "offers.json", native.STORAGE / "legs"
_files: dict[str, tuple] = {}


def _iso(ms: int) -> str:
    return datetime.fromtimestamp(ms / 1000, UTC).isoformat(timespec="seconds")


def _ms(iso: str | None) -> int | None:
    try:
        return int(datetime.fromisoformat(str(iso).replace("Z", "+00:00")).timestamp() * 1000)
    except ValueError:
        return None


def _row(kind: str, event: str, key: str, at_ms: int, title: str, text: str, url: str | None) -> dict:
    return {"id": f"{kind}-{key}-{at_ms}", "kind": kind, "event": event, "at_utc": _iso(at_ms), "title": title, "text": text, "url": url, "notified": {"skipped": "list only"}}


# ---- the alert loop ----------------------------------------------------------------------------------------------------

def stage_rows(state: dict, rows: list[dict] | None, name_of, now_ms: int, url: str | None = None, ending=()) -> list[dict]:
    """ending: version ids whose open trade goes on. rows: this market's versions on paper or live now (strategy:stages), None = not known yet: then nothing is concluded.
    The first look keeps what is on, and tells only what changed in the last day."""
    if rows is None:
        return []
    old, now_on, out = state.get("stages"), {}, []
    for r in rows:
        vid, was = str(r["version_id"]), (old or {}).get(str(r["version_id"]))
        name = name_of(r) or (was or {}).get("name") or f"version id {vid}"
        now_on[vid] = {"stage": r["stage"], "name": name}
        at = _ms(r.get("since")) or now_ms
        if was and was["stage"] == r["stage"] or old is None and now_ms - at > DAY_MS:
            continue
        out.append(_row("stage", "on", f"v{vid}", at, name, f"Put {STAGE.get(r['stage'], str(r['stage']).replace('_', ' '))}. Sentinel runs it from here.", url))
    for vid, was in (old or {}).items():
        if vid not in now_on:
            out.append(_row("stage", "off", f"v{vid}", now_ms, was["name"], "Taken off. Sentinel starts no new trade with it." + (" Its open trade is followed to its own end." if vid in ending else ""), url))
    state["stages"] = now_on
    return out


def trouble_rows(state: dict, names: dict, now_ms: int, url: str | None = None) -> list[dict]:
    """The passes keep their last error in state[<engine>]["error"]; it is told once when it lasts, and once when it is over."""
    seen, out = state.setdefault("trouble", {}), []
    for eng in [e for e in seen if e not in names]:  # it no longer runs here
        del seen[eng]
    for eng, name in names.items():
        err, was = (state.get(eng) or {}).get("error"), seen.get(eng)
        if err and not was:
            seen[eng] = {"since_ms": now_ms, "said": False}
        elif err and was and not was["said"] and now_ms - was["since_ms"] >= TROUBLE_MS:
            was["said"] = True
            out.append(_row("trouble", "cant_run", eng, now_ms, name, f"Can't be worked out right now: its trades and alerts wait. {err}"[:300], url))
        elif not err and was:
            if was["said"]:
                out.append(_row("trouble", "runs_again", eng, now_ms, name, "Runs again.", url))
            del seen[eng]
    return out


# ---- the pages -----------------------------------------------------------------------------------------------------------

def _read(path: Path, lines: bool = False):
    """A file as JSON (or JSON lines), read again only when it changed: the pages ask every 20 s."""
    try:
        s = path.stat()
        hit = _files.get(str(path))
        if hit and hit[0] == (s.st_mtime_ns, s.st_size):
            return hit[1]
        raw = path.read_text(encoding="utf-8")
        if lines:
            got = []
            for x in raw.splitlines():
                try:
                    got.append(json.loads(x))
                except ValueError:  # the line being written now
                    continue
        else:
            got = json.loads(raw)
    except (OSError, ValueError):
        return None
    _files[str(path)] = ((s.st_mtime_ns, s.st_size), got)
    return got


def _legs(since_ms: int, root: Path) -> list[dict]:
    from bots.tradegenome_sentinel.alerts.irpaper import _inr
    out = []

    def add(key: str, market: str, at: int, step: str, line: str, real: bool) -> None:
        out.append({"market": market, "card": f"irpaper|{key}", "at_ms": at, "step": step, "line": line, "real": real})
    for r in _read(root / "decisions.jsonl", True) or []:
        if r["at_ms"] < since_ms:
            continue
        key, n = "|".join(r["key"].split("|")[:2]), len(r.get("legs") or [])
        if r["real"]:
            add(key, r["market"], r["at_ms"], "Real order", "Offered on your phone, open for 5 minutes." if r["outcome"] == "offered" else f"Not offered: {r['why']}", True)
        else:
            add(key, r["market"], r["at_ms"], DRY, f"All checks passed, {n} orders tried on the pretend exchange." if r["outcome"] == "dry" else f"Not tried: {r['why']}", False)
    for p in (root / "trades").glob("*.json") if (root / "trades").exists() else ():
        if p.stat().st_mtime * 1000 < since_ms:
            continue
        t = _read(p)
        if not t:
            continue
        step, m = "Real trade" if t["real"] else DRY, t.get("money") or {}
        if t["real"] and t["opened_ms"] >= since_ms:
            add(t["key"], t["market"], t["opened_ms"], step, "The orders were sent after your PIN.", True)
        if t.get("done_ms") and t["done_ms"] >= since_ms:
            add(t["key"], t["market"], t["done_ms"], step, ("Closed: " if t["state"] == "closed" else "Not taken, what had filled was closed again: ") + f"{_inr(m.get('net_inr', 0))} after {_inr(m.get('charges_inr', 0), False)} charges.", t["real"])
        elif t.get("stuck") and (t.get("looked_ms") or 0) >= since_ms:
            add(t["key"], t["market"], t["looked_ms"], step, f"Needs a look: {t['stuck']}", t["real"])
    return out


def _crypto(since_ms: int, log: Path, offers: Path) -> list[dict]:
    from bots.tradegenome_sentinel.auto import card
    book, out = _read(offers) or {}, []
    for r in _read(log, True) or []:
        sig = r.get("signal") or {}
        if r.get("at_ms", 0) < since_ms or not sig.get("engine"):
            continue
        full, half = book.get(card._oid(r)), book.get(card._oid(r) + "h")
        o = half if half and half.get("state") not in ("offered", "cancelled") else full
        acted = bool(o and o.get("placed_ms"))
        out.append({"market": r["market"], "trade": (sig["engine"], str(sig["key"])), "at_ms": int((o or {}).get("done_ms") or (o or {}).get("placed_ms") or r["at_ms"]) if acted else r["at_ms"],
                    "step": "Real order" if acted or r.get("master") == "live" else DRY, "line": card.line(r, o).split("\n")[0].lstrip("💰⛔🟢⏳⚪⌛✖↻ "), "real": acted})
    return out


def order_steps(since_ms: int, legs: Path | None = None, log: Path | None = None, offers: Path | None = None) -> list[dict]:
    """[{market, card or trade (engine, key), at_ms, step, line, real}]; one program's unreadable file never hides the other's."""
    out = []
    for f in (lambda: _legs(since_ms, legs or LEGS), lambda: _crypto(since_ms, log or AUTO_LOG, offers or AUTO_OFFERS)):
        try:
            out += f()
        except Exception as e:  # noqa: BLE001 - a record of another shape: the trade's own steps stay on the page
            print(f"order steps: {type(e).__name__}: {e}", flush=True)
    return out
