"""EMA200 trendline F1 live signals (67_EMA200_TRENDLINE_F1.md) — gold 15M, buys and sells, read-only, no orders: the
trader places the orders.

The rule (version F1), on 15M candles with EMA 200 and ATR 14:
  1. swing high: a 15M high above the 2 candles before it and the highest of the 5 around it (swing low mirrored);
     known 2 candles later;
  2. flat line: the newest swing and one of the 3 swings before it (3 to 192 candles earlier) within 0.25 ATR;
     buy level = the higher of the two highs (sell: the lower of the two lows); no 15M close beyond it since the first
     point; the line lives 192 candles after its second point and is traded once;
  3. break: a 15M close beyond the level;
  4. trend (owner rule): price above the EMA 200 buys only, below sells only, and EVERY 15M close from the first point
     to the break on that side;
  5. strong break: the break close at least 1 ATR away from the 15M EMA 20, else no trade;
  6. entry at the next 1M open; stop = the extreme 1M low (high) from the second point to the entry ∓ 0.1 ATR;
     no trade if the stop is under 2 points or over 3 ATR;
  7. step management, no target: +1R → stop to entry + 1 pt, +2R → lock +1R, +3R → lock +2R, and from +1R the stop
     follows each new confirmed 15M swing ∓ 0.1 ATR (tighter only); longest hold 3 days;
  8. one trade at a time; cost 1 pt a trade.

A line-for-line port of research_gold_trendline_2026-11-09/results/lab_engine.js (kind flat, lineSide all, one at a
time, swing stop, step plan, cost 1, min stop 2, max 3 ATR) plus the strong-break filter of scripts/strong_break_test.cjs.
Every 1M candle counts in the 15M candles, as the research built them; the newest 15M candle is used once its 15
minutes have passed. Parity is proved by tests/test_sentinel_trend200.py. Pure functions; the alert loop
(alerts/__main__.py pass_trend200) owns state and messages and recomputes every pass, so it restarts cleanly.
"""
from __future__ import annotations

import math
from bisect import bisect_left, bisect_right
from datetime import UTC, datetime, timedelta
from decimal import Decimal
from functools import lru_cache
from pathlib import Path
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel.alerts.engine import side_head

NAME = "EMA200 trendline F1"
VERSION = "F1"
PAIR = "B-XAU_USDT"
M1, M15 = 60_000, 900_000
LOOKBACK = 192
MAX_HOLD = 72 * 60
PIVOT_N, TOL = 2, 0.25
EMA_N, FAST_N, ATR_N = 200, 20, 14
STRONG_ATR = 1.0
COST = 1.0
MIN_RISK, MAX_RISK_ATR = 2.0, 3.0
STOP_ATR = 0.1
LOCKS = ((1, 0), (2, 1), (3, 2))
TRAIL_FROM = 1.0
LOTS = Decimal("0.40")
PTS_DP = 2
UNITS = {"dp": 2, "size": "0.40 lots", "fee": "1 pt a trade"}
WINDOW_DAYS = 21  # minutes read for the live signals: EMA 200 on 15M settles well inside this
MIN_DAYS = 10
DEFAULTS = {"on": True, "version": VERSION}
NEW_YORK = ZoneInfo("America/New_York")
_archive: dict = {}  # (UTC day, days) -> the database minutes, read once a day


def settings_of(saved: dict | None = None) -> dict:
    return {"on": bool((saved or {}).get("on", True)), "version": VERSION}


def clean(patch: dict, current: dict) -> dict:
    s = settings_of(current)
    if "on" in patch:
        s["on"] = bool(patch["on"])
    return s


# ---- 15M candles, as the research built them ------------------------------------------------------------------------

@lru_cache(maxsize=4096)
def _closed_hour(hour_s: int) -> bool:
    ny = datetime.fromtimestamp(hour_s, NEW_YORK)
    wd, h = ny.weekday(), ny.hour
    return (wd == 4 and h >= 17) or wd == 5 or (wd == 6 and h < 18)


def closed(t_s: int) -> bool:
    """The gold weekend (Friday 17:00 → Sunday 18:00 New York), by the hour the candle opens in (research closed())."""
    return _closed_hour(t_s - t_s % 3600)


def _ema(v: list[float], n: int) -> list[float]:
    a, out, e = 2 / (n + 1), [], 0.0
    for i, x in enumerate(v):
        e = x if i == 0 else a * x + (1 - a) * e
        out.append(e)
    return out


def prep(minutes: dict) -> dict:
    """minutes (open ms → (o, h, l, c)) → the arrays the rule reads. Times in ms."""
    t1 = sorted(minutes)
    O = [float(minutes[t][0]) for t in t1]
    H = [float(minutes[t][1]) for t in t1]
    L = [float(minutes[t][2]) for t in t1]
    C = [float(minutes[t][3]) for t in t1]
    bt, bo, bh, bl, bc = [], [], [], [], []
    for i, t in enumerate(t1):
        k = t - t % M15
        if bt and bt[-1] == k:
            bh[-1], bl[-1], bc[-1] = max(bh[-1], H[i]), min(bl[-1], L[i]), C[i]
        else:
            bt.append(k)
            bo.append(O[i])
            bh.append(H[i])
            bl.append(L[i])
            bc.append(C[i])
    if bt and t1 and bt[-1] + M15 > t1[-1] + M1:  # the newest 15M candle is still forming
        for a in (bt, bo, bh, bl, bc):
            a.pop()
    N = len(bt)
    tr = [math.nan] * N
    for i in range(1, N):
        tr[i] = max(bh[i] - bl[i], abs(bh[i] - bc[i - 1]), abs(bl[i] - bc[i - 1]))
    atr, run = [], 0.0
    for i in range(N):
        if i >= 1:
            run += tr[i]
        if i >= 15:
            run -= tr[i - 14]
        atr.append(run / ATR_N if i >= 14 else math.nan)
    e200 = [x if i >= EMA_N - 1 else math.nan for i, x in enumerate(_ema(bc, EMA_N))]
    e20 = [x if i >= 3 * FAST_N else math.nan for i, x in enumerate(_ema(bc, FAST_N))]
    st15 = [bisect_left(t1, k) for k in bt]
    en15 = [bisect_left(t1, k + M15) for k in bt]
    bar_of = [bisect_right(bt, t) - 1 for t in t1]
    P = {"N": N, "N1": len(t1), "t15": bt, "O15": bo, "H15": bh, "L15": bl, "C15": bc, "A15": atr, "E15": e200, "X20": e20,
         "closed": [closed(k // 1000) for k in bt], "st15": st15, "en15": en15, "bar_of": bar_of,
         "t1": t1, "O": O, "H": H, "L": L, "C": C}
    P["TPH"], P["TPL"] = _pivots(P)
    return P


def _pivots(P: dict) -> tuple[list[bool], list[bool]]:
    h, lo, N, n = P["H15"], P["L15"], P["N"], PIVOT_N
    ph, pl = [False] * N, [False] * N
    for i in range(n, N - n):
        hmax, lmin = max(h[i - n:i + n + 1]), min(lo[i - n:i + n + 1])
        ph[i] = h[i] == hmax and all(h[i] > h[q] for q in range(i - n, i))
        pl[i] = lo[i] == lmin and all(lo[i] < lo[q] for q in range(i - n, i))
    return ph, pl


# ---- lines and breaks -----------------------------------------------------------------------------------------------

def _build(P: dict, piv: list[int], k: int, pv: list[float], side: int, t: int) -> dict | None:
    """The line for the newest known swing piv[k - 1] (research build(), kind flat)."""
    C, p2 = P["C15"], piv[k - 1]
    atr = P["A15"][p2]
    if not math.isfinite(atr) or atr <= 0:
        return None
    cands = []
    for j in range(k - 2, -1, -1):  # the 3 newest earlier swings 3 to LOOKBACK candles back
        d = p2 - piv[j]
        if d > LOOKBACK or len(cands) == 3:
            break
        if d >= 3:
            cands.append(piv[j])
    for p1 in cands:
        if abs(pv[p1] - pv[p2]) > TOL * atr:
            continue
        lvl = max(pv[p1], pv[p2]) if side == 1 else min(pv[p1], pv[p2])
        if any((C[x] > lvl) if side == 1 else (C[x] < lvl) for x in range(p1 + 1, t)):
            continue
        return {"a": lvl, "anchor": p2, "p1": p1}
    return None


def signals(P: dict) -> list[dict]:
    """Every first 15M close beyond a flat line (research signals(), kind flat)."""
    out, N, C = [], P["N"], P["C15"]
    for side in (1, -1):
        is_p, pv = (P["TPH"], P["H15"]) if side == 1 else (P["TPL"], P["L15"])
        piv = [i for i in range(N) if is_p[i]]
        k, used, cur, last = 0, -1, None, None
        for t in range(1, N):
            while k < len(piv) and piv[k] + PIVOT_N <= t - 1:
                k += 1
            if k >= 2 and piv[k - 1] != used:
                used = piv[k - 1]
                cur = _build(P, piv, k, pv, side, t)
            if cur is not None and t - cur["anchor"] > LOOKBACK:
                cur = None
            if cur is None or cur is last:
                continue
            if (C[t] > cur["a"]) if side == 1 else (C[t] < cur["a"]):
                out.append({"ei": P["en15"][t], "side": side, "t": t, "line": cur})
                last = cur
    out.sort(key=lambda x: (x["ei"], x["side"], x["t"]))
    return out


def _trend_ok(P: dict, s: dict) -> bool:
    E, C, side = P["E15"], P["C15"], s["side"]
    return all(math.isfinite(E[q]) and (C[q] - E[q]) * side > 0 for q in range(s["line"]["p1"], s["t"] + 1))


def _stop(P: dict, s: dict, ei: int, atr: float) -> float:
    a0, side = P["st15"][s["line"]["anchor"]], s["side"]
    seg = (P["L"] if side == 1 else P["H"])[a0:ei]
    return min(seg) - STOP_ATR * atr if side == 1 else max(seg) + STOP_ATR * atr


def simulate(P: dict, i: int, side: int, entry: float, sl: float) -> dict:
    """Step management walked one 1M candle at a time (research simulatePlan with the step plan). open = the minutes end
    before the trade does; steps = each stop move (ms the new stop applies from, level, why)."""
    H, L, O, C, en15, bar_of, A15 = P["H"], P["L"], P["O"], P["C"], P["en15"], P["bar_of"], P["A15"]
    t1, N1 = P["t1"], P["N1"]
    risk, last = abs(entry - sl), min(N1 - 1, i + MAX_HOLD)
    stop, best, trail_on, why = sl, 0.0, False, "stop"
    locks = [[at, to, False] for at, to in LOCKS]
    steps: list[list] = []

    def tighten(v: float, kind: str, q: int) -> None:
        nonlocal stop, why
        if math.isfinite(v) and ((v > stop) if side == 1 else (v < stop)):
            stop, why = v, kind
            steps.append([t1[q] + M1, round(v, 2), kind])

    for q in range(i, last + 1):
        if (L[q] <= stop) if side == 1 else (H[q] >= stop):
            px = min(stop, O[q]) if side == 1 else max(stop, O[q])
            return {"x": q, "pts": (px - entry) * side, "px": px, "best": best, "open": False, "kind": why, "stop": stop, "steps": steps}
        fav = H[q] - entry if side == 1 else entry - L[q]
        best = max(best, fav / risk)
        for k in locks:
            if not k[2] and fav >= k[0] * risk:
                k[2] = True
                tighten(entry + side * COST if k[1] == 0 else entry + side * k[1] * risk, f"{k[0]}R", q)
        if not trail_on and fav >= TRAIL_FROM * risk:
            trail_on = True
        b = bar_of[q]
        if trail_on and b >= 0 and q + 1 == en15[b]:
            atr, p = A15[b], b - 2
            if p >= 0 and side == 1 and P["TPL"][p]:
                tighten(P["L15"][p] - STOP_ATR * atr, "trail", q)
            if p >= 0 and side == -1 and P["TPH"][p]:
                tighten(P["H15"][p] + STOP_ATR * atr, "trail", q)
    still = last == N1 - 1 and i + MAX_HOLD > N1 - 1
    return {"x": last, "pts": (C[last] - entry) * side, "px": C[last], "best": best, "open": still, "kind": "time", "stop": stop, "steps": steps}


def book(P: dict) -> list[dict]:
    """Every break on the trend side, in order, one trade at a time: stage waiting (break closed, entry minute not yet
    recorded), open, closed, weak (strong-break filter), stop (stop under 2 pts or over 3 ATR) or busy (a trade was
    open). Breaks against the trend or in the weekend are not F1 setups and are left out."""
    out, busy = [], -1
    N1, C15, A15, X20, t15 = P["N1"], P["C15"], P["A15"], P["X20"], P["t15"]
    for s in signals(P):
        t, ei, side = s["t"], s["ei"], s["side"]
        if P["closed"][t]:
            continue
        if not (math.isfinite(P["E15"][t]) and (C15[t] - P["E15"][t]) * side > 0) or not _trend_ok(P, s):
            continue
        atr = A15[t]
        if not math.isfinite(atr):
            continue
        ln = s["line"]
        row = {"key": f"f1|{'long' if side == 1 else 'short'}|{t15[t]}", "side": "long" if side == 1 else "short", "s": side,
               "conf_ms": t15[t], "p1_ms": t15[ln["p1"]], "p2_ms": t15[ln["anchor"]], "level": round(ln["a"], 2),
               "close": C15[t], "ema200": round(P["E15"][t], 2), "ema20": None if not math.isfinite(X20[t]) else round(X20[t], 2),
               "atr": round(atr, 2), "entry_ms": t15[t] + M15}
        row["strength"] = None if row["ema20"] is None else round(abs(C15[t] - X20[t]) / atr, 2)
        if ei <= busy:
            out.append(row | {"stage": "busy"})
            continue
        if not abs(C15[t] - X20[t]) >= STRONG_ATR * atr:  # NaN EMA 20 fails too, as the research
            out.append(row | {"stage": "weak"})
            continue
        if ei >= N1:  # the break candle just closed: the entry is the next minute's open
            sl = _stop(P, s, N1, atr)
            risk = (C15[t] - sl) * side
            out.append(row | {"stage": "waiting", "stop": round(sl, 2), "entry_est": C15[t], "risk": round(risk, 2),
                              "ratio": round(risk / atr, 2)})
            busy = 2 ** 62
            continue
        sl = _stop(P, s, ei, atr)
        entry = P["O"][ei]
        risk = (entry - sl) * side
        row |= {"entry_ms": P["t1"][ei], "entry": entry, "stop": round(sl, 2), "risk": round(risk, 2), "ratio": round(risk / atr, 2)}
        if risk < MIN_RISK or risk > MAX_RISK_ATR * atr:
            out.append(row | {"stage": "stop"})
            continue
        r = simulate(P, ei, side, entry, sl)
        busy = 2 ** 62 if r["open"] else r["x"]
        row |= {"best_r": round(r["best"], 2), "trail_stop": round(r["stop"], 2), "steps": r["steps"]}
        if r["open"]:
            out.append(row | {"stage": "open"})
            continue
        net = r["pts"] - COST
        out.append(row | {"stage": "closed", "exit_ms": P["t1"][r["x"]], "exit": round(r["px"], 2), "exit_kind": r["kind"],
                          "net_pts": round(net, 2), "r": round(net / risk, 3)})
    return out


# ---- the tracker's and the alert state's shapes -----------------------------------------------------------------------

def trade(x: dict) -> dict:
    """A book row in the shape of the EMA buy trades (protect/, trail/, status/ and decisions/ read these)."""
    status = {"waiting": "waiting", "open": "open", "weak": "skip", "stop": "skip", "busy": "busy"}.get(x["stage"])
    if x["stage"] == "closed":
        status = "win" if x["net_pts"] > 0 else "loss"
    armed = next((s[0] for s in x.get("steps") or [] if s[2] == "1R"), None)
    out = {"key": x["key"], "side": x["side"], "entry_ms": x["entry_ms"], "conf_ms": x["conf_ms"], "level": x["level"],
           "entry": None if x.get("entry") is None else f"{x['entry']:.2f}", "stop": None if x.get("stop") is None else f"{x['stop']:.2f}",
           "target": None, "trail": True, "trail_stop": None if x.get("trail_stop") is None else f"{x['trail_stop']:.2f}",
           "armed_ms": armed, "status": status, "why": x["stage"] if x["stage"] in ("weak", "stop", "busy") else None,
           "best_r": x.get("best_r"), "risk": x.get("risk"), "ratio": x.get("ratio"), "strength": x.get("strength")}
    if x["stage"] == "closed":
        out |= {"exit": f"{x['exit']:.2f}", "exit_ms": x["exit_ms"], "exit_kind": x["exit_kind"], "net_pts": f"{x['net_pts']:.2f}",
                "net_usd": str(round(Decimal(str(x["net_pts"])) * LOTS, 2)), "r": x["r"]}
    return out


def score(trades: list[dict]) -> dict:
    done = [t for t in trades if t.get("status") in ("win", "loss")]
    pts = sum((Decimal(t["net_pts"]) for t in done), Decimal(0))
    return {"trades": len(done), "wins": sum(t["status"] == "win" for t in done), "net_pts": str(round(pts, 2)),
            "net_r": round(sum(float(t.get("r") or 0) for t in done), 2)}


def past(minutes: dict, s: dict | None = None, days: int = 10_000) -> dict:
    """Every F1 setup on the given minutes, in the shape of the other engines' past (strategies/tracker.py). Weak breaks
    and out-of-range stops are status "skip"; breaks while a trade was open are "skipped"."""
    if not minutes:
        return {"setups": []}
    rows = book(prep(minutes))
    since = max(minutes) - days * 86_400_000
    out = []
    for x in rows:
        if x["entry_ms"] < since:
            continue
        tr = trade(x)
        base = {"side": x["side"], "skipped": x["stage"] == "busy", "gap_ms": x["p1_ms"], "ret_ms": x["p2_ms"], "conf_ms": x["conf_ms"],
                "entry_ms": x["entry_ms"], "entry": tr["entry"], "stop": tr["stop"], "target": None, "exit": tr.get("exit"),
                "exit_ms": tr.get("exit_ms"), "exit_kind": tr.get("exit_kind"), "net_pts": tr.get("net_pts"), "net_usd": tr.get("net_usd"),
                "ratio": None if x.get("ratio") is None else str(x["ratio"]), "level": f"{x['level']:.2f}", "why": tr["why"],
                "strength": x.get("strength"), "r": tr.get("r"), "best_r": x.get("best_r")}
        status = tr["status"] if tr["status"] != "busy" else "open"
        out.append(base | {"status": status})
    return {"setups": out}


# ---- minutes: the live recorder, older days from the database --------------------------------------------------------

def history_minutes(since_ms: int = 0, before_ms: int | None = None) -> dict:
    from bots.tradegenome_sentinel.store.db import connect

    conn = connect()
    c = conn.cursor()
    c.execute("SELECT open_ms, open, high, low, close FROM sentinel_raw_candles WHERE pair=%s AND resolution='1' AND open_ms>=%s "
              "AND open_ms<%s ORDER BY open_ms", (PAIR, since_ms, before_ms if before_ms is not None else 2 ** 62))
    rows = c.fetchall()
    conn.close()
    return {int(t): (Decimal(str(o)), Decimal(str(h)), Decimal(str(lo)), Decimal(str(x))) for t, o, h, lo, x in rows}


def minutes(now: datetime, days: int = WINDOW_DAYS, live_dir: Path | None = None) -> dict:
    """The gold recorder's settled minutes of the last `days` days, the older part from the database."""
    from bots.tradegenome_sentinel.alerts import ema5
    from bots.tradegenome_sentinel.live.feed import LIVE_DIR

    now_ms = int(now.timestamp() * 1000)
    live = {t: v for t, v in ema5.recent_minutes(now, days=days, root=live_dir or LIVE_DIR).items() if t < now_ms}
    start = int((now - timedelta(days=days)).timestamp() * 1000) // 86_400_000 * 86_400_000
    first = min(live) if live else now_ms
    if first <= start:
        return live
    key = (now.strftime("%Y-%m-%d"), days)
    try:
        if key not in _archive:
            _archive.clear()
            _archive[key] = history_minutes(start, first)
    except Exception:
        if first - start > (days - MIN_DAYS) * 86_400_000:
            raise  # too little recorded to trust the EMA 200 without the database
        return live
    return {**_archive[key], **live}


# ---- messages (facts; the rule's levels) ----------------------------------------------------------------------------

def hm(ms: int) -> str:
    m = (ms // 60000 + 330) % 1440
    return f"{m // 60:02d}:{m % 60:02d}"


def _head(label: str, x: dict) -> str:
    return side_head(label, x["side"] == "long")


def _why(x: dict) -> str:
    word = "above" if x["side"] == "long" else "below"
    return (f"Flat line {x['level']:.2f} (swings {hm(x['p1_ms'])} and {hm(x['p2_ms'])} IST) broken by the {hm(x['conf_ms'])} 15M close "
            f"{x['close']:.2f}. Every close since the first swing {word} EMA200 {x['ema200']:.2f}. Strong break: "
            f"{x['strength']:.1f} ATR from EMA20 {x['ema20']:.2f}.")


def _plan(x: dict) -> str:
    return "No target: +1R → SL to entry + 1, +2R → lock 1R, +3R → lock 2R, swing trail from 1R."


def ready_text(label: str, x: dict) -> str:
    if x["stage"] == "waiting":
        lv = (f"Entry ≈ {x['entry_est']:.2f} at the {hm(x['entry_ms'])} 1M open\nSL ≈ {x['stop']:.2f} ({x['risk']:.1f} pts = "
              f"{x['ratio']:.1f} ATR {x['atr']:.1f})\n1R ≈ {x['entry_est'] + x['s'] * x['risk']:.2f}")
        if x["risk"] < MIN_RISK or x["risk"] > MAX_RISK_ATR * x["atr"]:
            lv += f"\nNo trade unless the entry opens so the SL is 2 pts to {MAX_RISK_ATR:g} ATR away"
    else:
        lv = (f"Entry {x['entry']:.2f} at {hm(x['entry_ms'])}\nSL {x['stop']:.2f} ({x['risk']:.1f} pts = {x['ratio']:.1f} ATR)\n"
              f"1R {x['entry'] + x['s'] * x['risk']:.2f}")
    return f"{_head(label, x)}: {NAME} setup ready\n{lv}\n{_plan(x)}\n{_why(x)} Sentinel places no orders."


def filled_text(label: str, x: dict) -> str:
    return (f"{_head(label, x)}: {NAME} IN THE TRADE (paper)\nEntry {x['entry']:.2f} at {hm(x['entry_ms'])} IST\nSL {x['stop']:.2f} "
            f"({x['risk']:.1f} pts)\n1R {x['entry'] + x['s'] * x['risk']:.2f} · 2R {x['entry'] + 2 * x['s'] * x['risk']:.2f}")


def step_text(label: str, x: dict, step: list) -> str:
    what = {"1R": "+1R reached: SL to entry + 1 (no loss now)", "2R": "+2R reached: +1R locked", "3R": "+3R reached: +2R locked",
            "trail": "Swing trail: SL moved"}[step[2]]
    return f"{_head(label, x)}: {NAME} {what}\nEntry {x['entry']:.2f} · SL now {step[1]:.2f} ({hm(step[0])} IST)"


def result_text(label: str, x: dict, sc: dict) -> str:
    what = {"stop": "SL hit", "1R": "SL at entry", "2R": "+1R lock hit", "3R": "+2R lock hit", "trail": "Trailing SL hit",
            "time": "Closed after 3 days"}.get(x["exit_kind"], "Exit")
    usd = Decimal(str(x["net_pts"])) * LOTS
    return (f"{_head(label, x)}: {NAME} {what} at {hm(x['exit_ms'])} IST\nEntry {x['entry']:.2f} · Exit {x['exit']:.2f} · best {x['best_r']:+.1f}R\n"
            f"{x['net_pts']:+.2f} pts ({x['r']:+.2f}R, ${usd:+.2f} at {LOTS} lots) after 1 pt cost\n"
            f"Live score {sc['wins']}/{sc['trades']} won, {sc['net_r']:+.2f}R")


def no_trade_text(label: str, x: dict) -> str:
    if x["stage"] == "weak":
        why = f"weak break: the close is {x['strength']:.1f} ATR from EMA20 {x['ema20']:.2f} (needs 1.0)" if x["strength"] is not None else "EMA20 not settled"
    else:
        why = f"SL {x['stop']:.2f} would be {x['risk']:.1f} pts ({x['ratio']:.1f} ATR): outside 2 pts to {MAX_RISK_ATR:g} ATR"
    return f"{_head(label, x)}: {NAME} NO TRADE\nFlat line {x['level']:.2f} broken by the {hm(x['conf_ms'])} 15M close {x['close']:.2f}\n{why}"
