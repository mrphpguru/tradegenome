"""The schedule (62_NEWS_RISK.md §8): sources merged into one event per release, changes detected, FF checked against
the official date. Pure functions over a plain dict state, saved as storage/bot-sentinel/news/calendar.json.

Each merge returns `records`: what changed, for the database (versions, verifications). Nothing is ever edited there:
every change is a new row, the latest row is the current state.
"""
from __future__ import annotations

from bots.tradegenome_sentinel.news import catalog

OFFICIAL = ("fed", "eia_wpsr", "bls", "eia_rule")
MISSING_TO_CANCEL = 2


def empty() -> dict:
    return {"events": {}, "fetch": {}, "updated_ms": 0}


def _event(state: dict, row: dict, now_ms: int) -> dict:
    ev = state["events"].get(row["event_key"])
    if ev is None:
        t = catalog.BY_KEY[row["type"]]
        ev = state["events"][row["event_key"]] = {
            "type": t.key, "name": t.name, "first_seen_ms": now_ms, "ff": {}, "official": {}, "override": None,
            "missing": 0, "status": "scheduled", "scheduled_ms": None, "version": 0, "verdict": "", "changes": []}
    return ev


def _version(key: str, row: dict, status: str, now_ms: int) -> dict:
    return {"kind": "version", "event_key": key, "type": row["type"], "source": row["source"], "uid": row.get("uid", ""),
            "title": row["title"], "status": status, "utc_ms": row.get("utc_ms"), "local_time": row.get("local_time", ""),
            "tz_name": row.get("tz_name", "America/New_York"), "ff_impact": row.get("ff_impact", ""),
            "forecast": row.get("forecast", ""), "previous": row.get("previous", ""), "observed_ms": now_ms}


def merge_ff(state: dict, rows: list[dict], span: tuple[int, int] | None, now_ms: int) -> list[dict]:
    """One Forex Factory file. New or changed titles → version rows; an event of this week missing from the file
    counts up, and after MISSING_TO_CANCEL files in a row it is cancelled (a real cancellation or a feed glitch:
    both are shown, never hidden)."""
    recs, seen = [], set()
    for r in rows:
        ev = _event(state, r, now_ms)
        seen.add(r["event_key"])
        old = ev["ff"].get(r["title"])
        keep = {k: r[k] for k in ("utc_ms", "local_time", "uid", "ff_impact", "forecast", "previous")}
        if old != keep:
            status = "scheduled" if old is None or old["utc_ms"] == r["utc_ms"] else "moved"
            ev["ff"][r["title"]] = keep
            recs.append(_version(r["event_key"], r, status, now_ms))
        if ev["missing"]:
            ev["missing"] = 0
            if ev["status"] == "cancelled":
                ev["status"] = "scheduled"
                recs.append(_version(r["event_key"], r, "scheduled", now_ms))
    if span:
        lo, hi = span
        for key, ev in state["events"].items():
            ff = [v["utc_ms"] for v in ev["ff"].values()]
            if key in seen or not ff or not (lo <= min(ff) <= hi) or ev["status"] == "cancelled":
                continue
            ev["missing"] += 1
            status = "cancelled" if ev["missing"] >= MISSING_TO_CANCEL else "missing"
            if status == "cancelled":
                ev["status"] = "cancelled"
            title = next(iter(ev["ff"]))
            recs.append(_version(key, {"type": ev["type"], "source": "ff_json", "title": title, "utc_ms": min(ff)}, status, now_ms))
    return recs + settle(state, now_ms)


def merge_official(state: dict, rows: list[dict], now_ms: int) -> list[dict]:
    recs = []
    for r in rows:
        ev = _event(state, r, now_ms)
        old = ev["official"].get(r["source"])
        keep = {"utc_ms": r["utc_ms"], "local_time": r["local_time"], "title": r["title"]}
        if old != keep:
            ev["official"][r["source"]] = keep
            recs.append(_version(r["event_key"], r, "scheduled" if old is None else "moved", now_ms))
    return recs + settle(state, now_ms)


def apply_override(state: dict, ov: dict, now_ms: int) -> list[dict]:
    """A manual add / move / cancel / mute / unmute, entered on the machine. The latest one per event wins."""
    t = catalog.BY_KEY.get(ov.get("event_type") or ov["event_key"].split(":", 1)[0])
    if t is None:
        raise ValueError(f"unknown event type for {ov['event_key']}")
    row = {"event_key": ov["event_key"], "type": t.key, "source": "manual", "title": ov.get("title") or t.name,
           "utc_ms": ov.get("scheduled_utc_ms"), "local_time": "", "tz_name": "America/New_York"}
    ev = _event(state, row, now_ms)
    ev["override"] = {k: ov.get(k) for k in ("action", "scheduled_utc_ms", "markets", "tier", "reason", "entered_ms")}
    status = {"cancel": "cancelled", "move": "moved"}.get(ov["action"], "scheduled")
    return [_version(ov["event_key"], row, status, now_ms)] + settle(state, now_ms)


def settle(state: dict, now_ms: int) -> list[dict]:
    """Recompute each event's effective time and FF-vs-official verdict. Disagreement is a CONFLICT: both times are
    kept and the warning goes at the EARLIER one; one is never silently chosen."""
    recs = []
    for key, ev in state["events"].items():
        ff = sorted({v["utc_ms"] for v in ev["ff"].values()})
        off = {s: v["utc_ms"] for s, v in ev["official"].items()}
        ff_ms = ff[0] if ff else None
        if ff_ms is not None and off:
            verdict = "verified" if all(v == ff_ms for v in off.values()) and len(ff) == 1 else "conflict"
        elif ff_ms is not None:
            verdict = "ff_only"
        elif off:
            verdict = "official_only"
        else:
            verdict = "manual"
        ov = ev.get("override") or {}
        if ov.get("action") in ("add", "move") and ov.get("scheduled_utc_ms"):
            when = int(ov["scheduled_utc_ms"])
        else:
            cands = ([ff_ms] if ff_ms is not None and ev["status"] != "cancelled" else []) + list(off.values())
            when = min(cands) if cands else None
        if ov.get("action") == "cancel":
            ev["status"] = "cancelled"
        if when != ev["scheduled_ms"]:
            if ev["scheduled_ms"] is not None:
                ev["changes"] = (ev["changes"] + [{"from_ms": ev["scheduled_ms"], "to_ms": when, "at_ms": now_ms}])[-10:]
            ev["scheduled_ms"] = when
            ev["version"] += 1
        if verdict != ev["verdict"] or (verdict == "conflict" and ev.get("verdict_detail") != [ff_ms, off]):
            ev["verdict"], ev["verdict_detail"] = verdict, [ff_ms, off]
            src = next(iter(off), "")
            recs.append({"kind": "verification", "event_key": key, "verdict": verdict, "ff_utc_ms": ff_ms,
                         "official_utc_ms": off.get(src), "official_source": src,
                         "detail": "; ".join(f"{s} {catalog.ny(v, '%Y-%m-%d %H:%M')} NY" for s, v in off.items())[:255],
                         "checked_ms": now_ms})
    return recs


def muted(ev: dict) -> bool:
    return (ev.get("override") or {}).get("action") == "mute"


def upcoming(state: dict, now_ms: int, horizon_ms: int, before_ms: int = 0) -> list[tuple[str, dict]]:
    out = [(k, e) for k, e in state["events"].items()
           if e["scheduled_ms"] is not None and e["status"] != "cancelled" and not muted(e)
           and now_ms - before_ms <= e["scheduled_ms"] <= now_ms + horizon_ms]
    return sorted(out, key=lambda x: x[1]["scheduled_ms"])


def nearest_tier1(state: dict, market: str, now_ms: int, horizon_ms: int, before_ms: int = 0) -> dict | None:
    """The tier-1 event for this market nearest to now, within [now - before, now + horizon], or None (coach, auto)."""
    evs = [e for _, e in upcoming(state, now_ms, horizon_ms, before_ms) if catalog.tier(e["type"], market) == 1]
    if not evs:
        return None
    e = min(evs, key=lambda e: abs(e["scheduled_ms"] - now_ms))
    return {"name": e["name"], "at_ms": e["scheduled_ms"]}


def forecasts(ev: dict) -> list[tuple[str, str, str]]:
    return [(t, v.get("forecast", ""), v.get("previous", "")) for t, v in ev["ff"].items()]
