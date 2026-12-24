"""Asia box breakout 1.0 live signals (105_ASIA_BOX_BREAKOUT.md) — gold, buys and sells, read-only, no orders: the
trader places the orders.

The rule (version 1.0), every London weekday, times on the London clock (UK summer time handled):
  1. Asia box: the highest high and lowest low of the 1M candles 00:00 → 06:00 (skip the day if under 80 % of those
     minutes were recorded). ATR = 15M ATR(14, Wilder) of the last 15M candle closed by 06:00.
  2. Break levels: box high + 0.1 ATR (buy), box low − 0.1 ATR (sell).
  3. Window 06:00 → 10:00: the first minute that trades through a level is the break (a stop order fills at the level,
     or at the minute's open if it opened beyond it). The buy level is checked first in the same minute.
  4. Trend: a buy only if that price is above the 15M EMA 200 (last 15M candle closed by then), a sell only below.
     A break against the trend is ignored; the other side may still break and trade the same day.
  5. Stop: 1.5 ATR inside the box from the broken edge (buy: box high − 1.5 ATR). No trade if the risk is over 3 ATR.
  6. No target. Exit at the stop (or the minute's open if it opened through it), else at the open of the 16:00 minute.
  7. One trade a day. Cost: fee 0.01 % a fill + 0.10 pt slippage on the entry and on a stop or time exit.

A line-for-line port of research_asia_sweep_london_2026-12-08 (scripts/engine.py Market + scripts/breakout.py scan K1 /
sim, step 3 rule 06:00 · K1 · S2 · X4 · F1). Parity is proved by tests/test_sentinel_asiabo.py. Pure functions; the
alert loop (alerts/__main__.py pass_asiabo) owns state and messages and recomputes every pass, so it restarts cleanly.
"""
from __future__ import annotations

import math
from bisect import bisect_left, bisect_right
from datetime import date, datetime, time as dtime, timedelta
from decimal import Decimal
from pathlib import Path
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel.alerts.engine import side_head

NAME = "Asia box breakout"
VERSION = "1.0"
PAIR = "B-XAU_USDT"
M1, M5, M15 = 60_000, 300_000, 900_000
LON = ZoneInfo("Europe/London")
BOX_END = 6 * 60          # London minutes after midnight
ENTRY_END = 10 * 60
EXIT_AT = 16 * 60
BUFFER_ATR = 0.1
STOP_ATR = 1.5
MAX_RISK_ATR = 3.0
ATR_N, EMA_N = 14, 200
BOX_MIN_SHARE = 0.8
FEE = 0.0001
SLIP = 0.10
LOTS = Decimal("0.40")
PTS_DP = 2
UNITS = {"dp": 2, "size": "0.40 lots", "fee": "0.01 % a fill + 0.10 pt slippage"}
WINDOW_DAYS = 21  # minutes read for the live signals: EMA 200 on 15M settles well inside this
MIN_DAYS = 10
DEFAULTS = {"on": True, "heads_up": True, "version": VERSION}
_archive: dict = {}


def settings_of(saved: dict | None = None) -> dict:
    s = saved or {}
    return {"on": bool(s.get("on", True)), "heads_up": bool(s.get("heads_up", True)), "version": VERSION}


def clean(patch: dict, current: dict) -> dict:
    s = settings_of(current)
    for k in ("on", "heads_up"):
        if k in patch:
            s[k] = bool(patch[k])
    return s


# ---- clock --------------------------------------------------------------------------------------------------------------

def wall(d: date, minutes: int) -> int:
    """UTC ms of a London wall-clock time on London date d."""
    h, m = divmod(minutes, 60)
    return int(datetime.combine(d, dtime(h, m), LON).timestamp() * 1000)


def london_date(ms: int) -> date:
    return datetime.fromtimestamp(ms / 1000, LON).date()


# ---- arrays (research engine.Market) ------------------------------------------------------------------------------------

def prep(minutes: dict) -> dict:
    """minutes (open ms → (o, h, l, c)) → the arrays the rule reads: 1M, 15M ATR / EMA by close time."""
    t1 = sorted(minutes)
    O = [float(minutes[t][0]) for t in t1]
    H = [float(minutes[t][1]) for t in t1]
    L = [float(minutes[t][2]) for t in t1]
    C = [float(minutes[t][3]) for t in t1]
    agg: dict[int, list[float]] = {}
    for i, t in enumerate(t1):
        k = t - t % M15
        r = agg.get(k)
        if r is None:
            agg[k] = [O[i], H[i], L[i], C[i]]
        else:
            r[1] = max(r[1], H[i]); r[2] = min(r[2], L[i]); r[3] = C[i]
    close_t, atrs, emas = [], [], []
    atr = ema = prev_c = None
    trs: list[float] = []
    for n, k in enumerate(sorted(agg)):
        o, h, l, c = agg[k]
        tr = h - l if prev_c is None else max(h - l, abs(h - prev_c), abs(l - prev_c))
        if atr is None:
            trs.append(tr)
            if len(trs) == ATR_N:
                atr = sum(trs) / ATR_N
        else:
            atr = (atr * (ATR_N - 1) + tr) / ATR_N
        ema = c if ema is None else ema + (c - ema) * 2 / (EMA_N + 1)
        prev_c = c
        close_t.append(k + M15)
        atrs.append(atr)
        emas.append(ema if n >= EMA_N else None)
    # Mark Library EMA 200 and Wilder ATR (owner's yes 24 Dec 2026 after strategies/live_diff.py asiabo: all 54 trades
    # of 120 days the same); the rule's own values fill in only before the library's warm-up.
    from bots.tradegenome_sentinel.marks import indicators
    bars = [agg[k] for k in sorted(agg)]
    cl = [b[3] for b in bars]
    w = indicators.warm("atr", ATR_N)
    lib_atr = indicators.atr([b[1] for b in bars], [b[2] for b in bars], cl, ATR_N)
    atrs = [o if v is None or i < w - 1 else v for i, (v, o) in enumerate(zip(lib_atr, atrs))]
    emas = [o if v is None else v for v, o in zip(indicators.ema_warmed(cl, EMA_N), emas)]
    return {"t1": t1, "O": O, "H": H, "L": L, "C": C, "c15": close_t, "atr15": atrs, "ema15": emas}


def at15(P: dict, ms: int):
    """(ATR, EMA200) of the last 15M candle closed at or before ms."""
    j = bisect_right(P["c15"], ms) - 1
    if j < 0:
        return None, None
    return P["atr15"][j], P["ema15"][j]


def _idx(P: dict, ms: int) -> int:
    return bisect_left(P["t1"], ms)


# ---- one day ------------------------------------------------------------------------------------------------------------

def day(P: dict, d: date) -> dict:
    """One London weekday. stage: hole (box data short) · box (box known, window open, no break yet) · none (window
    closed, no trade) · skip (risk over 3 ATR) · open · closed. Times in ms, prices as floats."""
    t1 = P["t1"]
    L0, B = wall(d, 0), wall(d, BOX_END)
    sig_end, t_exit = wall(d, ENTRY_END), wall(d, EXIT_AT)
    key = f"asiabo|{d.isoformat()}"
    base = {"key": key, "day": d.isoformat(), "box_from": L0, "box_to": B, "entry_end": sig_end, "exit_at": t_exit}
    a, b = _idx(P, L0), _idx(P, B)
    if not t1 or t1[-1] + M1 < B:  # the box is complete only once 06:00 London has come (9 Dec: a card went out at 10:19 IST)
        return base | {"stage": "forming"}
    if b - a < BOX_MIN_SHARE * (B - L0) / M1:
        return base | {"stage": "hole" if t1 and t1[-1] >= B - M1 else "forming"}
    hi, lo = max(P["H"][a:b]), min(P["L"][a:b])
    atr, ema_b = at15(P, B)
    if not atr:
        return base | {"stage": "hole"}
    lvl = {1: hi + BUFFER_ATR * atr, -1: lo - BUFFER_ATR * atr}
    edge = {1: hi, -1: lo}
    base |= {"hi": hi, "lo": lo, "atr": atr, "buy_level": lvl[1], "sell_level": lvl[-1], "ema_box": ema_b,
             "buy_stop": hi - STOP_ATR * atr, "sell_stop": lo + STOP_ATR * atr}
    blocked: list[dict] = []
    trig = {1: False, -1: False}
    i, n = b, len(t1)
    hit = None
    while i < n and t1[i] < sig_end:
        t, o, h, l = t1[i], P["O"][i], P["H"][i], P["L"][i]
        for s in (1, -1):
            if trig[s]:
                continue
            if (h >= lvl[s]) if s > 0 else (l <= lvl[s]):
                trig[s] = True
                _, ema = at15(P, t)
                if ema is None or not ((lvl[s] > ema) if s > 0 else (lvl[s] < ema)):
                    blocked.append({"side": "long" if s > 0 else "short", "ms": t, "level": lvl[s], "ema": ema})
                    continue
                hit = (s, i)
                break
        if hit:
            break
        i += 1
    base["against"] = blocked
    if hit is None:
        done = (t1[-1] + M1 >= sig_end) if t1 else False
        return base | {"stage": "none" if done else "box"}
    s, i = hit
    o = P["O"][i]
    entry = max(lvl[s], o) if s > 0 else min(lvl[s], o)
    stop = edge[s] - s * STOP_ATR * atr
    risk = (entry - stop) * s
    _, ema_e = at15(P, t1[i])
    row = base | {"side": "long" if s > 0 else "short", "s": s, "entry_ms": t1[i], "entry": entry, "level": lvl[s],
                  "stop": stop, "risk": risk, "ratio": risk / atr, "ema": ema_e}
    if risk <= 0 or risk > MAX_RISK_ATR * atr:
        return row | {"stage": "skip"}
    cost = FEE * entry + SLIP
    best = 0.0
    j = i
    while j < n:
        t, o, h, l = t1[j], P["O"][j], P["H"][j], P["L"][j]
        if t >= t_exit:
            px, kind = o, "time"
            break
        if (l <= stop) if s > 0 else (h >= stop):
            px = o if (j > i and ((o < stop) if s > 0 else (o > stop))) else stop
            kind = "stop"
            break
        best = max(best, ((h - entry) if s > 0 else (entry - l)) / risk)
        j += 1
    else:
        last = P["C"][-1]
        return row | {"stage": "open", "best_r": round(best, 2), "now": last, "now_r": round((last - entry) * s / risk, 2)}
    cost += FEE * px + SLIP
    gross = (px - entry) * s
    net = gross - cost
    return row | {"stage": "closed", "exit_ms": t, "exit": px, "exit_kind": kind, "best_r": round(best, 2),
                  "net_pts": round(net, 2), "r": round(net / risk, 3), "cost": round(cost, 2)}


def days(P: dict, since_ms: int, until_ms: int | None = None) -> list[date]:
    """London weekdays whose midnight is at or after since_ms, up to the newest recorded minute (or until_ms)."""
    if not P["t1"]:
        return []
    end = min(P["t1"][-1] + M1, until_ms) if until_ms else P["t1"][-1] + M1
    d = london_date(since_ms)
    if wall(d, 0) < since_ms:
        d += timedelta(days=1)
    out = []
    while wall(d, 0) < end:
        if d.weekday() < 5:
            out.append(d)
        d += timedelta(days=1)
    return out


def book(P: dict, since_ms: int, until_ms: int | None = None) -> list[dict]:
    return [day(P, d) for d in days(P, since_ms, until_ms)]


# ---- the tracker's and the alert state's shapes -----------------------------------------------------------------------

def trade(x: dict) -> dict:
    """A day row in the shape of the other engines' trades (protect/, status/, decisions/ read these)."""
    status = {"open": "open", "skip": "skip", "box": "waiting"}.get(x["stage"])
    if x["stage"] == "closed":
        status = "win" if x["net_pts"] > 0 else "loss"
    f2 = lambda v: None if v is None else f"{v:.2f}"  # noqa: E731
    out = {"key": x["key"], "side": x.get("side"), "entry_ms": x.get("entry_ms"), "entry": f2(x.get("entry")),
           "stop": f2(x.get("stop")), "target": None, "trail": False, "status": status, "risk": None if x.get("risk") is None else round(x["risk"], 2),
           "ratio": None if x.get("ratio") is None else round(x["ratio"], 2), "best_r": x.get("best_r"), "exit_at": x["exit_at"],
           "why": "risk" if x["stage"] == "skip" else None}
    if x["stage"] == "closed":
        out |= {"exit": f2(x["exit"]), "exit_ms": x["exit_ms"], "exit_kind": x["exit_kind"], "net_pts": f"{x['net_pts']:.2f}",
                "net_usd": str(round(Decimal(str(x["net_pts"])) * LOTS, 2)), "r": x["r"]}
    return out


def score(trades: list[dict]) -> dict:
    done = [t for t in trades if t.get("status") in ("win", "loss")]
    pts = sum((Decimal(t["net_pts"]) for t in done), Decimal(0))
    return {"trades": len(done), "wins": sum(t["status"] == "win" for t in done), "net_pts": str(round(pts, 2)),
            "net_r": round(sum(float(t.get("r") or 0) for t in done), 2)}


def past(minutes: dict, s: dict | None = None, days_back: int = 10_000, since_ms: int | None = None) -> dict:
    """Every trade day on the given minutes, in the shape of the other engines' past (strategies/tracker.py). A day with
    risk over 3 ATR is status "skip"; days without a trade are left out."""
    if not minutes:
        return {"setups": []}
    P = prep(minutes)
    start = since_ms if since_ms is not None else max(min(minutes), max(minutes) - days_back * 86_400_000)
    out = []
    for x in book(P, start):
        if x["stage"] not in ("open", "closed", "skip"):
            continue
        tr = trade(x)
        out.append({"key": x["key"], "side": x["side"], "skipped": False, "gap_ms": x["box_from"], "ret_ms": x["box_to"],
                    "conf_ms": x["entry_ms"], "entry_ms": x["entry_ms"], "entry": tr["entry"], "stop": tr["stop"], "target": None,
                    "exit": tr.get("exit"), "exit_ms": tr.get("exit_ms"), "exit_kind": tr.get("exit_kind"), "net_pts": tr.get("net_pts"),
                    "net_usd": tr.get("net_usd"), "ratio": None if x.get("ratio") is None else f"{x['ratio']:.2f}",
                    "risk_pts": None if x.get("risk") is None else f"{x['risk']:.2f}", "r": tr.get("r"), "best_r": x.get("best_r"),
                    "why": tr["why"], "status": tr["status"], "box_hi": f"{x['hi']:.2f}", "box_lo": f"{x['lo']:.2f}"})
    return {"setups": out}


# ---- minutes: the live recorder, older days from the database --------------------------------------------------------

def history_minutes(since_ms: int = 0, before_ms: int | None = None) -> dict:
    from bots.tradegenome_sentinel.store.db import connect

    conn = connect()
    from bots.tradegenome_sentinel.store import instrument_bars
    rows = instrument_bars.minutes(conn, PAIR, since_ms, before_ms)
    conn.close()
    return {int(t): (Decimal(str(o)), Decimal(str(h)), Decimal(str(lo)), Decimal(str(x))) for t, o, h, lo, x in rows}


def minutes(now: datetime, days_back: int = WINDOW_DAYS, live_dir: Path | None = None) -> dict:
    """The gold recorder's settled minutes of the last `days_back` days, the older part from the database (as trend200)."""
    from bots.tradegenome_sentinel.alerts import trend200
    return trend200.minutes(now, days_back, live_dir)


# ---- messages (facts; the rule's levels) ----------------------------------------------------------------------------

def hm(ms: int) -> str:
    m = (ms // 60000 + 330) % 1440
    return f"{m // 60:02d}:{m % 60:02d}"


def _head(label: str, x: dict) -> str:
    return side_head(label, x["side"] == "long")


def box_text(label: str, x: dict) -> str:
    ema = x.get("ema_box")
    trend = ("" if ema is None else f"\n15M EMA200 {ema:.2f}: price is {'above' if x['hi'] > ema and x['lo'] > ema else 'below' if x['hi'] < ema and x['lo'] < ema else 'around'} it now"
             f" (a break must be on its side: buys above, sells below)")
    return (f"⏳ {label}: {NAME} · box ready (heads-up, no trade yet)\nAsia box {hm(x['box_from'])}–{hm(x['box_to'])} IST: "
            f"high {x['hi']:.2f} · low {x['lo']:.2f} ({x['hi'] - x['lo']:.1f} pts) · ATR(15M) {x['atr']:.2f}\n"
            f"BUY above {x['buy_level']:.2f} → SL {x['buy_stop']:.2f}\nSELL below {x['sell_level']:.2f} → SL {x['sell_stop']:.2f}{trend}\n"
            f"No target · close at {hm(x['exit_at'])} IST\nNext: the first break until {hm(x['entry_end'])} IST")


def ready_text(label: str, x: dict) -> str:
    word = "above" if x["side"] == "long" else "below"
    return (f"{_head(label, x)}: {NAME} IN THE TRADE (paper)\nEntry {x['entry']:.2f} at {hm(x['entry_ms'])} IST "
            f"(break of the Asia box {'high' if x['side'] == 'long' else 'low'} + 0.1 ATR = {x['level']:.2f})\n"
            f"SL {x['stop']:.2f} ({x['risk']:.1f} pts = {x['ratio']:.1f} ATR, 1.5 ATR inside the box)\n"
            f"No target · close at {hm(x['exit_at'])} IST if the SL is not hit\nTrend: {x['entry']:.2f} {word} 15M EMA200 {x['ema']:.2f}\n"
            f"Sentinel places no orders.\nNext: the SL, or the time exit at {hm(x['exit_at'])} IST")


def time_exit_text(label: str, x: dict) -> str:
    return (f"{_head(label, x)}: {NAME} TIME EXIT NOW · close the trade\nIt is {hm(x['exit_at'])} IST: the rule closes here, "
            f"win or lose\nEntry {x['entry']:.2f} · SL {x['stop']:.2f}\nNext: the result card")


def result_text(label: str, x: dict, sc: dict) -> str:
    what = {"stop": "SL hit", "time": f"Time exit {hm(x['exit_at'])} IST"}.get(x["exit_kind"], "Exit")
    usd = Decimal(str(x["net_pts"])) * LOTS
    return (f"{_head(label, x)}: {NAME} {what} at {hm(x['exit_ms'])} IST\nEntry {x['entry']:.2f} · Exit {x['exit']:.2f} · best {x['best_r']:+.1f}R\n"
            f"{x['net_pts']:+.2f} pts ({x['r']:+.2f}R, ${usd:+.2f} at {LOTS} lots) after costs\n"
            f"Live score {sc['wins']}/{sc['trades']} won, {sc['net_r']:+.2f}R\nNext: tomorrow's Asia box")


def no_trade_text(label: str, x: dict) -> str:
    if x["stage"] == "skip":
        why = f"SL {x['stop']:.2f} would be {x['risk']:.1f} pts = {x['ratio']:.1f} ATR (over 3 ATR)"
    elif x.get("against"):
        a = x["against"][0]
        why = (f"the only break was {'up' if a['side'] == 'long' else 'down'} at {hm(a['ms'])} IST, against the 15M EMA200"
               + ("" if a["ema"] is None else f" {a['ema']:.2f}"))
    else:
        why = f"no break of {x['buy_level']:.2f} / {x['sell_level']:.2f} by {hm(x['entry_end'])} IST"
    return f"⚪ {label}: {NAME} · no trade today\n{why}\nNext: tomorrow's Asia box"


# ---- the trade's story (doc 89 / 102 shape) -------------------------------------------------------------------------

def story(P: dict, x: dict) -> dict:
    from bots.tradegenome_sentinel.alerts import story_phases
    return story_phases.apply(_story(P, x))


def _story(P: dict, x: dict) -> dict:
    """One day as the Story view draws it: the Asia box, the break levels, the break minute, entry, SL, time exit."""
    side = x.get("side") or "long"
    sd = 1 if side == "long" else -1
    end = x.get("exit_ms") or x["exit_at"]
    lines = []
    levels = []
    if "hi" in x:
        lines = [{"kind": "box", "points": [[x["box_from"], x["hi"]], [x["box_to"], x["hi"]]], "label": f"Asia high {x['hi']:.2f}",
                  "tip": f"Asia box high {x['hi']:.2f}: the highest 1M high {hm(x['box_from'])}–{hm(x['box_to'])} IST"},
                 {"kind": "box", "points": [[x["box_from"], x["lo"]], [x["box_to"], x["lo"]]], "label": f"Asia low {x['lo']:.2f}",
                  "tip": f"Asia box low {x['lo']:.2f}: the lowest 1M low {hm(x['box_from'])}–{hm(x['box_to'])} IST"}]
        levels = [{"kind": "level", "price": x["buy_level"], "from_ms": x["box_to"], "to_ms": x["entry_end"], "label": f"Buy above {x['buy_level']:.2f}",
                   "tip": "box high + 0.1 ATR(15M): a buy stop order, only above the 15M EMA200"},
                  {"kind": "level", "price": x["sell_level"], "from_ms": x["box_to"], "to_ms": x["entry_end"], "label": f"Sell below {x['sell_level']:.2f}",
                   "tip": "box low − 0.1 ATR(15M): a sell stop order, only below the 15M EMA200"}]
    j0 = bisect_left(P["c15"], x["box_from"] - 4 * 3600_000)
    ema = [[P["c15"][q], round(P["ema15"][q], 2)] for q in range(j0, len(P["c15"])) if P["c15"][q] <= end and P["ema15"][q] is not None]
    checks = []
    if "hi" in x:
        checks.append({"ok": True, "text": f"Asia box {x['hi'] - x['lo']:.1f} pts ({(x['hi'] - x['lo']) / x['atr']:.1f} ATR)"})
    for a in x.get("against") or []:
        checks.append({"ok": False, "text": f"{hm(a['ms'])} IST break {'up' if a['side'] == 'long' else 'down'} against the 15M EMA200: ignored"})
    out = {"strategy": "asiabo", "name": NAME, "side": side, "tf": "15M", "tf_ms": M15, "key": x["key"],
           "head": f"{'BUY' if sd == 1 else 'SELL'} · Asia box break {hm(x['entry_ms']) if x.get('entry_ms') else ''} IST".strip(),
           "frame": {"from_ms": x["box_from"], "to_ms": end}, "lines": lines, "touches": [], "candles": [],
           "series": [{"name": "EMA200", "points": ema, "tip": "15M EMA 200: buys only above it, sells only below"}],
           "levels": levels, "path": [], "checks": checks, "facts": [], "now": None,
           "steps": [{"ms": x["box_to"], "tf": "15M", "step": "Setup ready", "at": x["box_to"],
                      "text": "the Asia box is complete: break levels set" if "hi" in x else "the Asia box is forming"}]}
    if x.get("entry") is None:
        return out
    entry, sl, risk = x["entry"], x["stop"], x["risk"]
    checks.append({"ok": True, "text": f"Trend: {entry:.2f} {'above' if sd == 1 else 'below'} 15M EMA200 {x['ema']:.2f}"})
    checks.append({"ok": x["stage"] != "skip", "text": f"SL size {risk:.1f} pts = {x['ratio']:.1f} ATR (3 ATR at most)"})
    out["candles"].append({"ms": x["entry_ms"], "tf_ms": M1, "kind": "break", "label": f"Break {x['level']:.2f}",
                           "tip": f"{hm(x['entry_ms'])} IST: the first minute through {x['level']:.2f}"})
    out["levels"] += [{"kind": "entry", "price": entry, "from_ms": x["entry_ms"], "to_ms": end, "label": f"Entry {entry:.2f}",
                       "tip": "the stop order's fill: the break level, or the minute's open if it opened beyond it"},
                      {"kind": "sl", "price": sl, "from_ms": x["entry_ms"], "to_ms": end, "label": f"SL {sl:.2f}",
                       "tip": f"1.5 ATR inside the box from the broken {'high' if sd == 1 else 'low'}"}]
    out["steps"].append({"ms": x["entry_ms"], "tf": "1M", "step": "In the trade", "text": f"entry {entry:.2f}, SL {sl:.2f} ({risk:.1f} pts), no target, out at {hm(x['exit_at'])} IST"})
    out["path"].append({"from_ms": x["entry_ms"], "to_ms": end, "price": sl, "label": f"SL {sl:.2f}", "tip": "the SL never moves"})
    if x["stage"] == "open":
        out["now"] = {"ms": P["t1"][-1], "price": x["now"], "r": x["now_r"], "best_r": x["best_r"], "sl": sl}
        out["steps"].append({"ms": P["t1"][-1], "tf": "1M", "step": "Now", "text": f"{x['now']:.2f} · {x['now_r']:+.2f}R open · best {x['best_r']:+.2f}R"})
    elif x["stage"] == "closed":
        why = {"stop": "SL hit", "time": "time exit"}[x["exit_kind"]]
        out["steps"].append({"ms": x["exit_ms"], "tf": "1M", "step": "Result", "text": f"{why} at {x['exit']:.2f}: {x['r']:+.2f}R ({x['net_pts']:+.2f} pts after costs)"})
        out["levels"].append({"kind": "exit", "price": x["exit"], "from_ms": x["exit_ms"], "to_ms": x["exit_ms"] + 30 * M1,
                              "label": f"Exit {x['exit']:.2f}", "tip": f"exit at {hm(x['exit_ms'])} IST: {x['r']:+.2f}R"})
        out["facts"] = [{"name": "Best", "value": f"{x['best_r']:+.2f}R"}, {"name": "Risk", "value": f"{risk:.2f} pts = {x['ratio']:.1f} ATR(15M) {x['atr']:.2f}"}]
    return out


def story_of(minutes: dict, key: str) -> dict | None:
    """The story of one day (key asiabo|YYYY-MM-DD) on the given minutes."""
    try:
        d = date.fromisoformat(key.split("|")[1])
    except (IndexError, ValueError):
        return None
    P = prep(minutes)
    x = day(P, d)
    return story(P, x) if "hi" in x else None
