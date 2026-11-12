"""Trader view of the multi-timeframe labels (72_MTF_BIAS_DAILY_AND_TRADER_VIEW.md §3–§6): the panel in one sentence,
the agreement meter, how long each label has held, and where the price sits in yesterday's and the last trading days'
range. The Python twin of viewer/static/mtf.js MTF.summary / meter / age / location (tests/test_sentinel_trader_view.py:
parity), used by the viewer's /api/live/bias and Telegram /bias. Display only: it reads closed-bar regime rows and closed
1D bars, classifies nothing itself and never says what to do.
"""
from __future__ import annotations

ORDER = ("1D", "4H", "1H", "30M", "15M", "5M", "3M", "1M")
TF_SEC = {"1D": 86400, "4H": 14400, "1H": 3600, "30M": 1800, "15M": 900, "5M": 300, "3M": 180, "1M": 60}
BIG, INTRADAY = ("1D", "4H", "1H"), ("30M", "15M")
DIRECTION = {"trending_up": "up", "trending_down": "down", "transition_up": "turning_up", "transition_down": "turning_down",
             "ranging": "neutral"}
DIR_SCORE = {"up": 1, "turning_up": 0.5, "neutral": 0, "turning_down": -0.5, "down": -1}
ARROW = {"up": "▲", "turning_up": "↗", "neutral": "↔", "turning_down": "↘", "down": "▼", "na": "·"}
METER_WEIGHTS = {"1D": 3, "4H": 3, "1H": 2, "30M": 1, "15M": 1}
WORD = {"up": "up", "down": "down", "sideways": "sideways", "split": "split", "na": "no data"}
PHRASE = {
    "up|up": "trend and intraday both up", "up|down": "a pullback inside an uptrend", "up|sideways": "a pause inside an uptrend",
    "up|split": "intraday undecided inside an uptrend", "down|down": "trend and intraday both down",
    "down|up": "a bounce inside a downtrend", "down|sideways": "a pause inside a downtrend",
    "down|split": "intraday undecided inside a downtrend", "sideways|up": "intraday moving up inside a sideways market",
    "sideways|down": "intraday moving down inside a sideways market", "sideways|sideways": "sideways on every frame",
    "sideways|split": "a sideways market, intraday undecided",
}
ZONE_WORD = {"above": "above the range", "below": "below the range", "low": "low part (cheap end)",
             "high": "high part (expensive end)", "middle": "middle"}


def row(tf: str, rows: list[dict], now_s: int) -> dict:
    """The newest row closed at or before now (MTF.row's fields that this view reads): status closed | missing."""
    known = [r for r in rows or [] if r["at_ms"] // 1000 <= now_s]
    if not known:
        return {"tf": tf, "status": "missing", "dir": "na"}
    r = known[-1]
    n = len(known) - 1
    while n > 0 and known[n - 1]["label"] == r["label"]:
        n -= 1
    since = _iso_s(known[n]["opened_at"])
    return {"tf": tf, "status": "closed", "label": r["label"], "dir": DIRECTION.get(r["label"], "na"),
            "volatility": r.get("volatility"), "at": r["at_ms"] // 1000, "runSince": since, "runTruncated": n == 0,
            "runBars": len(known) - n, "prev": known[n - 1]["label"] if n > 0 else None}


def _iso_s(iso: str) -> int:
    from datetime import datetime
    return int(datetime.fromisoformat(iso).timestamp())


def group_dir(rows: list[dict | None]) -> tuple[str, list[dict]]:
    known = [r for r in rows if r and r["status"] in ("closed", "stale") and r["dir"] != "na"]
    if not known:
        return "na", known
    avg = sum(DIR_SCORE[r["dir"]] for r in known) / len(known)
    d = "up" if avg >= 0.5 else "down" if avg <= -0.5 else "sideways" if all(r["dir"] == "neutral" for r in known) else "split"
    return d, known


def summary(rows: list[dict]) -> dict:
    by = {r["tf"]: r for r in rows}
    big, bk = group_dir([by.get(tf) for tf in BIG])
    intra, ik = group_dir([by.get(tf) for tf in INTRADAY])
    lst = lambda k: " ".join(f"{r['tf']} {ARROW[r['dir']]}" for r in k)  # noqa: E731
    if big == "na":
        phrase = "not enough closed bars yet"
    elif big == "split":
        phrase = "the higher timeframes disagree"
    else:
        phrase = PHRASE.get(f"{big}|{intra}", f"big picture {WORD[big]}, intraday {WORD[intra]}")
    text = (f"Big picture {WORD[big]}{f' ({lst(bk)})' if bk else ''} · intraday {WORD[intra]}"
            f"{f' ({lst(ik)})' if ik else ''} = {phrase}.")
    return {"big": big, "intraday": intra, "phrase": phrase, "text": text}


def _js_round(x: float) -> int:
    import math
    return math.floor(x + 0.5)


def meter(rows: list[dict]) -> dict:
    by = {r["tf"]: r for r in rows}
    total = w = 0.0
    used, missing = [], []
    for tf, wt in METER_WEIGHTS.items():
        r = by.get(tf)
        if not r or r["status"] not in ("closed", "stale") or r["dir"] == "na":
            missing.append(tf)
            continue
        total += wt * DIR_SCORE[r["dir"]]
        w += wt
        used.append(tf)
    if not w:
        return {"score": None, "word": "no data", "used": used, "missing": missing}
    score = _js_round(100 * total / w)
    a = abs(score)
    word = ("strong up" if score > 0 else "strong down") if a >= 60 else ("leaning up" if score > 0 else "leaning down") \
        if a >= 25 else "mixed"
    up = sum(1 for tf in used if by[tf]["dir"] in ("up", "turning_up"))
    down = sum(1 for tf in used if by[tf]["dir"] in ("down", "turning_down"))
    return {"score": score, "word": word, "used": used, "missing": missing, "up": up, "down": down}


def age(r: dict | None, now_s: int) -> str:
    if not r or not r.get("runSince"):
        return ""
    s = max(0, now_s - r["runSince"])
    d, h, m = s // 86400, (s % 86400) // 3600, (s % 3600) // 60
    return ("≥" if r.get("runTruncated") else "") + (f"{d}d {h}h" if d else f"{h}h {m}m" if h else f"{m}m")


def location(bars1d: list[dict], price: float | None, now_s: int, today: dict | None = None) -> dict | None:
    done = [b for b in bars1d or [] if b["ct"] <= now_s]
    if price is None or not done:
        return None

    def place(lo: float, hi: float) -> dict:
        pos = (price - lo) / (hi - lo) if hi > lo else 0.5
        zone = "above" if price > hi else "below" if price < lo else "low" if pos < 1 / 3 else "high" if pos > 2 / 3 else "middle"
        return {"lo": lo, "hi": hi, "pos": max(0.0, min(1.0, pos)), "raw": pos, "zone": zone}

    y = done[-1]
    last = done[-4:]
    hi, lo = max(float(b["h"]) for b in last), min(float(b["l"]) for b in last)
    if today:
        hi, lo = max(hi, today["high"]), min(lo, today["low"])
    return {"yesterday": {**place(float(y["l"]), float(y["h"])), "day": y.get("day")},
            "week": {**place(lo, hi), "days": len(last) + (1 if today else 0)},
            "todayOpen": today["open"] if today else None, "price": price}


def view(regime: dict[str, list[dict]], bars1d: list[dict], price: float | None, now_s: int,
         today: dict | None = None) -> dict:
    """Everything /bias shows for one market at now_s."""
    rows = [row(tf, regime.get(tf, []), now_s) for tf in ORDER]
    return {"rows": [{**r, "age": age(r, now_s)} for r in rows], "summary": summary(rows), "meter": meter(rows),
            "location": location(bars1d, price, now_s, today), "price": price, "asof": now_s}


# ---- Your record against the bias (§7): each closed journal trade, read against the labels known at its entry (rows
# closed at or before the entry minute — never later ones). Cohort counts and sums only: no correlation, no verdict.
RECORD_TFS = ("1D", "4H", "1H", "30M", "15M")
RELATIONS = ("with", "against", "sideways")


def relation(side: int, d: str) -> str | None:
    s = DIR_SCORE.get(d)
    if s is None:
        return None
    return "with" if s * side > 0 else "against" if s * side < 0 else "sideways"


def record(trades: list[dict], regime: dict[str, list[dict]]) -> dict:
    """trades: viewer/journal.py rows. → per cohort (`by_4h`, `by_meter`): n, won, pnl (by currency), r (where known)."""
    def empty():
        return {k: {"n": 0, "won": 0, "pnl": {}, "r": 0.0, "n_r": 0} for k in (*RELATIONS, "no label")}
    by4, bym, used = empty(), empty(), 0
    for t in trades:
        if t.get("status") != "closed" or not t.get("opened_ms") or t.get("realized_pnl") is None:
            continue
        side = 1 if str(t.get("direction")).lower() in ("long", "buy") else -1
        at = t["opened_ms"] // 1000
        rows = [row(tf, regime.get(tf, []), at) for tf in RECORD_TFS]
        r4 = rows[1]
        mt = meter(rows)
        k4 = relation(side, r4["dir"]) if r4["status"] == "closed" else None
        km = None if mt["score"] is None else ("sideways" if abs(mt["score"]) < 25 else "with" if mt["score"] * side > 0 else "against")
        pnl = float(t["realized_pnl"])
        for book, k in ((by4, k4 or "no label"), (bym, km or "no label")):
            c = book[k]
            c["n"] += 1
            c["won"] += pnl > 0
            cur = t.get("currency") or "USDT"
            c["pnl"][cur] = round(c["pnl"].get(cur, 0.0) + pnl, 6)
            if t.get("realized_r") is not None:
                c["r"] = round(c["r"] + float(t["realized_r"]), 6)
                c["n_r"] += 1
        used += 1
    return {"trades": used, "by_4h": by4, "by_meter": bym}


def record_line(c: dict) -> str:
    if not c["n"]:
        return "0 trades"
    pnl = " ".join(f"{'+' if v >= 0 else ''}{v:,.2f} {cur}" for cur, v in sorted(c["pnl"].items()))
    r = f" · {'+' if c['r'] >= 0 else ''}{c['r']:.1f}R ({c['n_r']})" if c["n_r"] else ""
    return f"{c['n']} trade{'s' if c['n'] != 1 else ''} · {c['won']} won · {pnl}{r}"
