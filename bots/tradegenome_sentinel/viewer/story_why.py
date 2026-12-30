"""Why a story ended at its TP or SL, in plain words on the story's last step (owner 10 Dec 2026: "I want forming to TP /
SL … I am looking for why TP or SL happen"; no new marks on the chart, the step list carries it; doc 102 §7).

Display only, worked out from what already exists, never typed in:
  · the price path between the entry and the exit (the viewer's 1M minutes): how far it went for / against the trade
    first, when it turned, how long it took;
  · scheduled news (alerts/newsbr.events: Fed / CPI / jobs) inside the trade or in the hour before the entry;
  · the bigger trend at the setup (the setup's stored conditions, doc 106) and the one condition of this trade whose
    trades in the strategy's own record (backtest AND paper, tracker by_condition) went the same way as this result.
Every sentence carries its numbers; a part with no data is left out, never guessed.
"""
from __future__ import annotations

from datetime import datetime, timezone

IST_MS = 19_800_000
AFTER_MS = 24 * 3_600_000  # how long after a stop the price is followed
NEWS_BEFORE_MS = 60 * 60_000  # a release this close before the entry still moves the trade
MIN_BT_TRADES, MIN_PAPER_TRADES = 20, 5  # a record group smaller than this is not quoted
TREND_WORD = {"with": "with the trade", "against": "against the trade", "sideways": "sideways"}


def hm(ms: int) -> str:
    m = (ms // 60_000 + IST_MS // 60_000) % 1440
    return f"{m // 60:02d}:{m % 60:02d}"


def _num(x) -> float | None:
    try:
        return float(x)
    except (TypeError, ValueError):
        return None


def parts(story: dict) -> dict | None:
    """entry / stop / exit of an ENDED story with an entry, from its own steps and levels; None otherwise."""
    steps = story.get("steps") or []
    end = next((s for s in reversed(steps) if s.get("phase") == "ended"), None)
    ent = next((s for s in steps if s.get("phase") == "entered"), None)
    lv = {}
    for l in story.get("levels") or []:
        lv.setdefault(l.get("kind"), l)
    if not end or not ent or "entry" not in lv or "sl" not in lv:
        return None
    entry, stop = _num(lv["entry"].get("price")), _num(lv["sl"].get("price"))
    exit_px = _num((lv.get("exit") or {}).get("price")) or _num(end.get("price"))
    t0, t1 = int(ent.get("ms") or lv["entry"].get("from_ms") or 0), int(end.get("ms") or 0)
    if entry is None or stop is None or exit_px is None or not t0 or not t1 or entry == stop or t1 < t0:
        return None
    side = 1 if stop < entry else -1  # long: the stop is below
    r = (exit_px - entry) * side / abs(entry - stop)
    kind = "sl" if r <= -0.5 else "win" if r > 0.05 else "flat"
    return {"entry": entry, "stop": stop, "exit": exit_px, "t0": t0, "t1": t1, "side": side, "risk": abs(entry - stop),
            "r": r, "kind": kind}


def path_line(p: dict, m1: dict) -> str | None:
    """How the price got from the entry to the exit, from the 1M minutes {datetime | ms: bar with high / low}."""
    rows = []
    keyed_by_ms = bool(m1) and isinstance(next(iter(m1)), int)
    for ms in range(p["t0"] // 60_000 * 60_000, p["t1"] + 60_000, 60_000):  # only the trade's own minutes (speed rule)
        b = m1.get(ms) if keyed_by_ms else m1.get(datetime.fromtimestamp(ms / 1000, timezone.utc))
        if b is None:
            continue
        hi = _num(b.get("h") if isinstance(b, dict) else getattr(b, "high", None))
        lo = _num(b.get("l") if isinstance(b, dict) else getattr(b, "low", None))
        if hi is not None and lo is not None:
            rows.append((ms, hi, lo))
    if not rows:
        return None
    rows.sort()
    fav = [((hi - p["entry"]) if p["side"] > 0 else (p["entry"] - lo), ms) for ms, hi, lo in rows]
    adv = [((p["entry"] - lo) if p["side"] > 0 else (hi - p["entry"]), ms) for ms, hi, lo in rows]
    best, best_ms = max(fav)
    worst, _ = max(adv)
    best_r, worst_r = best / p["risk"], worst / p["risk"]
    mins = max(1, round((p["t1"] - p["t0"]) / 60_000))
    took = f"{mins} min" if mins < 120 else f"{mins // 60} h {mins % 60:02d} min"
    if p["kind"] == "sl":
        if best_r >= 0.3:
            return (f"It went +{best_r:.2f}R your way first (best {hm(best_ms)}), then turned and hit the SL at "
                    f"{hm(p['t1'])}, {took} after the entry.")
        return f"It never really went your way (best +{best_r:.2f}R) and hit the SL at {hm(p['t1'])}, {took} after the entry."
    if p["kind"] == "win":
        return (f"It moved your way: never more than {worst_r:.2f}R against you, +{best_r:.2f}R at best ({hm(best_ms)}), "
                f"out {took} after the entry.")
    return f"It went +{best_r:.2f}R your way and {worst_r:.2f}R against before it closed near the entry after {took}."


def after_line(p: dict, m1: dict, target: float | None, last_ms: int) -> str | None:
    """What price did after a stop (owner 30 Dec 2026: "why each trade fails" and what could have been done): whether it
    reached the target later, and how far past the SL it went before that. Facts only, from the 1M minutes read."""
    if p["kind"] != "sl" or target is None:
        return None
    dp = min(3, max(2, *(len(repr(v).partition(".")[2]) for v in (p["entry"], p["stop"]))))  # natural gas has 3 decimals
    end, over, seen = min(p["t1"] + AFTER_MS, last_ms), 0.0, None
    out = p["t1"] // 60_000 * 60_000  # the minute the SL was hit
    for ms in range(out, end + 60_000, 60_000):
        b = m1.get(ms)
        if b is None:
            continue
        over = max(over, (p["stop"] - b["l"]) * p["side"] if p["side"] > 0 else b["h"] - p["stop"])
        if ms == out:
            continue
        seen = ms
        if (b["h"] >= target) if p["side"] > 0 else (b["l"] <= target):
            days = (ms + IST_MS) // 86_400_000 - (p["t1"] + IST_MS) // 86_400_000
            when = hm(ms) + (" the next day" if days == 1 else f" {days} days later" if days else "")
            return (f"After the SL the price reached the TP {target:.{dp}f} at {when}. It first went {over:.{dp}f} points past the SL: "
                    f"a stop wider than {p['risk'] + over:.{dp}f} points would have held, this one was {p['risk']:.{dp}f}.")
    if seen is None:
        return None
    hours = max(1, round((seen - p["t1"]) / 3_600_000))
    return f"In the {hours} hour{'' if hours == 1 else 's'} after the SL the price never reached the TP {target:.{dp}f}: a wider stop would not have won this trade."


def news_line(p: dict, events: list[tuple[int, str]], names: dict) -> str | None:
    """A scheduled release inside the trade, or in the hour before the entry."""
    hits = [(t, typ) for t, typ in events if p["t0"] - NEWS_BEFORE_MS <= t <= p["t1"]]
    if not hits:
        return None
    t, typ = hits[-1]
    name = names.get(typ, typ)
    if t < p["t0"]:
        return f"News: {name} came out at {hm(t)} IST, {round((p['t0'] - t) / 60_000)} min before the entry."
    return f"News: {name} came out at {hm(t)} IST, inside the trade."


def trend_line(c: dict | None) -> str | None:
    if not c:
        return None
    bits = [f"{tf} {TREND_WORD[c[k]]}" for tf, k in (("1D", "bias_1d"), ("4H", "bias_4h")) if c.get(k) in TREND_WORD]
    return ("Bigger trend at the setup: " + ", ".join(bits) + ".") if bits else None


def record_line(p: dict, c: dict | None, by_condition: dict | None) -> str | None:
    """The condition of this trade whose trades in the strategy's record went the same way as this result in the
    backtest AND on paper (largest backtest average first)."""
    if not c or not by_condition or p["kind"] == "flat":
        return None
    sign = 1 if p["kind"] == "win" else -1
    best = None
    for cond, v in c.items():
        rec = by_condition.get(cond) or {}
        bt, pp = (rec.get("backtest") or {}).get(v) or {}, (rec.get("paper") or {}).get(v) or {}
        a, b = _num(bt.get("avg_pts")), _num(pp.get("avg_pts"))
        if a is None or b is None or (bt.get("trades") or 0) < MIN_BT_TRADES or (pp.get("trades") or 0) < MIN_PAPER_TRADES:
            continue
        if a * sign > 0 and b * sign > 0 and (best is None or abs(a) > abs(best[2])):
            best = (rec.get("label", cond), v, a, bt["trades"], b, pp.get("trades"))
    if best is None:
        return None
    label, v, a, n, b, m = best
    verb = "made" if sign > 0 else "lost"
    return (f"In this strategy's record, trades with {label} = {v} {verb} {abs(a):.2f} pts each in the backtest ({n}) "
            f"and {abs(b):.2f} on paper ({m}).")


def why_end(story: dict, m1: dict | None = None, events: list | None = None, names: dict | None = None,
            setup: dict | None = None, by_condition: dict | None = None, after: str | None = None) -> dict | None:
    """{"title", "lines"} for an ended story with an entry, else None."""
    p = parts(story)
    if p is None:
        return None
    c = (setup or {}).get("c")
    lines = [x for x in (path_line(p, m1 or {}), after, news_line(p, events or [], names or {}), trend_line(c),
                         record_line(p, c, by_condition)) if x]
    if not lines:
        return None
    title = {"sl": "Why it hit the SL", "win": "Why it reached its exit with a profit", "flat": "Why it closed flat"}[p["kind"]]
    return {"title": title, "lines": lines, "r": round(p["r"], 2)}

