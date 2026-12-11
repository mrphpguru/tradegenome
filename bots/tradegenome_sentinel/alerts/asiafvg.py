"""Asia sweep FVG 5M 1.0 live signals (112_ASIA_SWEEP_FVG.md) — gold, buys and sells, paper, read-only, no orders.

The rule (version 1.0 = research "grid5 #1" on 5M candles), times on the New York clock (US summer time handled):
  1. Box: the highest high and lowest low of the 5M candles 13:00 → 17:00 NY (the last 4H candle before gold's daily
     break). Under 40 of those candles recorded: no trade.
  2. Window 20:00 → 00:00 NY (Asia). A candle trading above the box high is a sweep up (look for a sell); below the box
     low, a sweep down (look for a buy). The sweep's extreme keeps moving while price keeps going.
  3. Shift: a 5M candle closes beyond the last 2-candle swing low (sell) / swing high (buy) formed before the extreme.
  4. FVG: the newest 3-candle gap between the sweep and the candle after the shift. Limit order at the gap's middle,
     valid 25 minutes (5 candles) from the candle after the gap is known.
  5. SL: the sweep extreme ± 0.10. Target: the other side of the box (skip if under 1R). Skip if the SL is under 3 × the
     round-trip cost. When price reaches +1R the SL moves to entry + costs + 0.1R.
  6. Exit: SL, target, or the open of the first candle at 04:00 NY. One trade a session (the earlier fill of the two
     sides; a sell first if both fill in the same candle). Costs: 0.01 % a fill + 0.10 pt slippage on stops and time exits.

A line-for-line port of research_asia_sweep_fvg_2026-12-10 (scripts/engine2.py Sess / setups / manage / trade with
Cfg2(box="D", tp="box", entry="middle", be=True, be_lock=0.1, swing=2, wait=25) on 5M candles, PREREGISTRATION_10).
Parity is proved by tests/test_sentinel_asiafvg.py. Pure functions; the alert loop (alerts/__main__.py pass_asiafvg)
owns state and messages and recomputes every pass.
"""
from __future__ import annotations

from bisect import bisect_left
from datetime import date, datetime, time as dtime, timedelta
from decimal import Decimal
from pathlib import Path
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel.alerts.engine import side_head

NAME = "Asia sweep FVG 5M"
VERSION = "1.0"
PAIR = "B-XAU_USDT"
M1, M5, TF = 60_000, 300_000, 5
NY = ZoneInfo("America/New_York")
SWING, WAIT_MIN, MIN_X, BE_LOCK = 2, 25, 3.0, 0.1
BOX_NEED = 200 // TF
FEE, SLIP, BUF = 0.0001, 0.10, 0.10
LOTS = Decimal("0.40")
PTS_DP = 2
WINDOW_DAYS = 21
DEFAULTS = {"on": True, "heads_up": True, "version": VERSION}


def settings_of(saved: dict | None = None) -> dict:
    s = saved or {}
    return {"on": bool(s.get("on", True)), "heads_up": bool(s.get("heads_up", True)), "version": VERSION}


def clean(patch: dict, current: dict) -> dict:
    s = settings_of(current)
    for k in ("on", "heads_up"):
        if k in patch:
            s[k] = bool(patch[k])
    return s


# ---- clock / candles ----------------------------------------------------------------------------------------------------

def ny_ms(d: date, h: int, days: int = 0) -> int:
    return int(datetime.combine(d + timedelta(days=days), dtime(h, 0), NY).timestamp() * 1000)


def market_open(t_ms: int) -> bool:
    """OANDA-style gold hours (research load.py): no Fri 17:00 → Sun 18:00 NY weekend, no 17:00-18:00 NY break."""
    d = datetime.fromtimestamp(t_ms / 1000, NY)
    wd, hm_ = d.weekday(), d.hour * 60 + d.minute
    if 17 * 60 <= hm_ < 18 * 60:
        return False
    return not (wd == 5 or (wd == 4 and hm_ >= 17 * 60) or (wd == 6 and hm_ < 18 * 60))


def candles(minutes: dict, until_ms: int | None = None) -> list[tuple]:
    """minutes (open ms → (o, h, l, c)) → closed 5M candles of market-hour minutes [(ms, o, h, l, c)]. The newest bucket
    is dropped while its last minute is not recorded yet (no candle is read before it closes)."""
    out, cur = [], None
    for t in sorted(minutes):
        if not market_open(t):
            continue
        o, h, l, c = (float(v) for v in minutes[t])
        k = t // M5
        if cur is None or cur[0] != k:
            cur = [k, o, h, l, c, t]
            out.append(cur)
        else:
            cur[2], cur[3], cur[4], cur[5] = max(cur[2], h), min(cur[3], l), c, t
    newest = until_ms if until_ms is not None else (max(minutes) if minutes else 0)
    if out and out[-1][0] * M5 + M5 - M1 > newest:
        out.pop()
    return [(k * M5, o, h, l, c) for k, o, h, l, c, _ in out]


# ---- one session (research engine2.Sess + setups + manage + trade) ----------------------------------------------------

class Sess:
    def __init__(self, bars: list[tuple], d: date, ts: list[int] | None = None):
        self.d = d
        ts = ts if ts is not None else [x[0] for x in bars]
        a, z = bisect_left(ts, ny_ms(d, 13)), bisect_left(ts, ny_ms(d, 6, days=1) + M1)
        self.b = bars[a:z]
        self.t = [x[0] for x in self.b]
        self.box_from, self.box_to = ny_ms(d, 13), ny_ms(d, 17)
        self.win_from, self.win_to, self.exit_at = ny_ms(d, 20), ny_ms(d, 0, days=1), ny_ms(d, 4, days=1)
        self.w0 = bisect_left(self.t, self.win_from)
        self.w1 = bisect_left(self.t, self.win_to)
        bx = self.b[bisect_left(self.t, self.box_from):bisect_left(self.t, self.box_to)]
        self.box = (max(x[2] for x in bx), min(x[3] for x in bx)) if len(bx) >= BOX_NEED else None
        self.box_n = len(bx)


def swing(b, j: int, side: str, n: int) -> bool:
    if j < n or j + n >= len(b):
        return False
    if side == "sell":
        v = b[j][3]
        return all(v < b[j - k][3] for k in range(1, n + 1)) and all(v <= b[j + k][3] for k in range(1, n + 1))
    v = b[j][2]
    return all(v > b[j - k][2] for k in range(1, n + 1)) and all(v >= b[j + k][2] for k in range(1, n + 1))


def setups(s: Sess, side: str) -> list[dict]:
    """Every sweep → shift → FVG of one side, filled or not (research setups() keeps only the filled ones)."""
    b, out = s.b, []
    hi, lo = s.box
    w1 = s.w1
    t_end = b[w1][0] if w1 < len(b) else 10**15
    swept, ext, ext_i = False, 0.0, 0
    i = s.w0
    while i < w1:
        h, l, cl = b[i][2], b[i][3], b[i][4]
        if not swept:
            if (side == "sell" and h > hi) or (side == "buy" and l < lo):
                swept, ext, ext_i = True, (h if side == "sell" else l), i
            i += 1
            continue
        if (side == "sell" and h > ext) or (side == "buy" and l < ext):
            ext, ext_i = (h if side == "sell" else l), i
        j = next((k for k in range(min(ext_i, i - SWING), SWING - 1, -1) if swing(b, k, side, SWING)), None)
        if j is None or not ((side == "sell" and cl < b[j][3]) or (side == "buy" and cl > b[j][2])):
            i += 1
            continue
        fvg = None
        for a in range(min(i + 1, len(b) - 1) - 2, ext_i - 1, -1):
            if a < 0 or a + 2 >= len(b):
                continue
            if side == "sell" and b[a][3] > b[a + 2][2]:
                fvg = (b[a + 2][2], b[a][3], a + 2)
                break
            if side == "buy" and b[a][2] < b[a + 2][3]:
                fvg = (b[a][2], b[a + 2][3], a + 2)
                break
        nxt = i + 1
        if fvg:
            g0, g1, known = fvg
            limit = (g0 + g1) / 2
            start = max(known, i) + 1
            row = {"side": side, "ext": ext, "ext_ms": b[ext_i][0], "shift_ms": b[i][0], "swing": b[j][3] if side == "sell" else b[j][2],
                   "fvg": (min(g0, g1), max(g0, g1)), "fvg_ms": b[known][0], "entry": limit, "fill_i": None}
            if start < len(b):
                t_stop = b[start][0] + WAIT_MIN * M1
                row["valid_to"] = min(t_stop, t_end)
                k = start
                while k < len(b) and b[k][0] < t_stop and b[k][0] < t_end:
                    if (side == "sell" and b[k][2] >= limit) or (side == "buy" and b[k][3] <= limit):
                        row["fill_i"] = k
                        break
                    k += 1
                nxt = max(nxt, k)
                row["expired"] = row["fill_i"] is None and k < len(b)
            else:
                row["valid_to"], row["expired"] = min((b[known][0] + M5) + WAIT_MIN * M1, t_end), False
            out.append(row)
        swept = False
        i = nxt
    return out


def _plan(s: Sess, st: dict) -> dict | None:
    """Risk / target of a setup; None when the rule skips it (SL under 3 × costs, or the box target under 1R)."""
    side, entry = st["side"], st["entry"]
    hi_box, lo_box = s.box
    sl = st["ext"] + BUF if side == "sell" else st["ext"] - BUF
    risk = abs(sl - entry)
    if risk <= 0 or risk < MIN_X * (2 * FEE * entry + SLIP):
        return None
    tgt = lo_box if side == "sell" else hi_box
    rr = (entry - tgt) / risk if side == "sell" else (tgt - entry) / risk
    if rr < 1.0:
        return None
    return st | {"risk": risk, "rr": rr, "stop": sl, "target": tgt}


def manage(s: Sess, st: dict) -> dict:
    b = s.b
    side, entry, risk, k, rr = st["side"], st["entry"], st["risk"], st["fill_i"], st["rr"]
    sg = 1 if side == "buy" else -1
    sl, tp = entry - sg * risk, entry + sg * rr * risk
    be_px = entry + sg * (SLIP + 2 * FEE * entry + BE_LOCK * risk)
    be_on, be_ms, best = False, None, 0.0
    px = why = None
    if (side == "buy" and b[k][3] <= sl) or (side == "sell" and b[k][2] >= sl):
        px, why = sl - sg * SLIP, "sl"
    m = k + 1
    while px is None and m < len(b):
        o, h, l = b[m][1], b[m][2], b[m][3]
        if b[m][0] >= s.exit_at:
            px, why = o - sg * SLIP, "time"
            break
        stp = be_px if be_on else sl
        if (side == "buy" and l <= stp) or (side == "sell" and h >= stp):
            px, why = (min(o, stp) if side == "buy" else max(o, stp)) - sg * SLIP, ("be" if be_on else "sl")
            break
        if (side == "buy" and h >= tp) or (side == "sell" and l <= tp):
            px, why = tp, "tp"
            break
        best = max(best, ((h - entry) if sg > 0 else (entry - l)) / risk)
        if (side == "buy" and h >= entry + risk) or (side == "sell" and l <= entry - risk):
            if not be_on:
                be_ms = b[m][0]
            be_on = True
        m += 1
    out = {"be_px": be_px, "be_ms": be_ms, "best_r": round(best, 2)}
    if px is None:
        return out | {"open": True, "stop_now": be_px if be_on else sl, "now": b[-1][4], "now_r": round(sg * (b[-1][4] - entry) / risk, 2)}
    net = sg * (px - entry) - FEE * (entry + px)
    return out | {"open": False, "exit": px, "exit_kind": why, "exit_ms": b[m][0] if m < len(b) else b[-1][0],
                  "r": round(net / risk, 3), "net_pts": round(net, 2)}


def day(bars: list[tuple], d: date, ts: list[int] | None = None, now_ms: int | None = None) -> dict:
    """One NY session (d = the evening it starts). stage: forming (box not complete) · hole (box short) · box (window
    open or not started, no fill yet; `pending` = a live limit) · none (window over, no trade) · open · closed."""
    s = Sess(bars, d, ts)
    key = f"asiafvg|{d.isoformat()}"
    base = {"key": key, "day": d.isoformat(), "box_from": s.box_from, "box_to": s.box_to, "win_from": s.win_from,
            "entry_end": s.win_to, "exit_at": s.exit_at}
    newest = (bars[-1][0] + M5) if bars else 0
    if newest < s.box_to:  # the box's last candle has not closed yet
        return base | {"stage": "forming"}
    if s.box is None:
        return base | {"stage": "hole", "box_n": s.box_n}
    hi, lo = s.box
    base |= {"hi": hi, "lo": lo}
    plans = []
    seen = []
    for side in ("sell", "buy"):
        for st in setups(s, side):
            seen.append(st)
            if st["fill_i"] is None:
                continue
            p = _plan(s, st)
            if p:
                plans.append(p)
                break
    base["setups"] = [{k: v for k, v in x.items() if k != "fill_i"} for x in seen]
    if not plans:
        pend = [x for x in seen if x["fill_i"] is None and not x.get("expired") and _plan(s, x | {"fill_i": 0})]
        if pend:
            p = _plan(s, pend[-1] | {"fill_i": 0})
            base["pending"] = {k: p[k] for k in ("side", "entry", "stop", "target", "risk", "rr", "valid_to", "ext", "fvg", "fvg_ms", "shift_ms")}
        done = newest >= s.win_to and not pend
        return base | {"stage": "none" if done else "box"}
    st = min(plans, key=lambda x: (x["fill_i"], x["side"] != "sell"))
    res = manage(s, st)
    row = base | {k: st[k] for k in ("side", "entry", "stop", "target", "risk", "rr", "ext", "ext_ms", "shift_ms", "swing", "fvg", "fvg_ms")}
    row |= {"side": "short" if st["side"] == "sell" else "long", "entry_ms": s.b[st["fill_i"]][0]} | res
    row["stage"] = "open" if res["open"] else "closed"
    return row


def sessions(bars: list[tuple], since_ms: int, until_ms: int | None = None) -> list[date]:
    """NY session dates (Sun-Thu evenings) whose 20:00 NY is at or after since_ms and whose box has begun."""
    if not bars:
        return []
    end = min(bars[-1][0] + M5, until_ms) if until_ms else bars[-1][0] + M5
    d = datetime.fromtimestamp(since_ms / 1000, NY).date() - timedelta(days=1)
    out = []
    while ny_ms(d, 13) < end:
        if d.weekday() in (6, 0, 1, 2, 3) and ny_ms(d, 20) >= since_ms:
            out.append(d)
        d += timedelta(days=1)
    return out


def book(bars: list[tuple], since_ms: int, until_ms: int | None = None) -> list[dict]:
    ts = [x[0] for x in bars]
    return [day(bars, d, ts) for d in sessions(bars, since_ms, until_ms)]


# ---- the tracker's and the alert state's shapes -----------------------------------------------------------------------

def trade(x: dict) -> dict:
    status = {"open": "open", "box": "waiting"}.get(x["stage"])
    if x["stage"] == "closed":
        status = "win" if x["net_pts"] > 0 else "loss"
    f2 = lambda v: None if v is None else f"{v:.2f}"  # noqa: E731
    out = {"key": x["key"], "side": x.get("side"), "entry_ms": x.get("entry_ms"), "entry": f2(x.get("entry")), "stop": f2(x.get("stop")),
           "target": f2(x.get("target")), "trail": False, "status": status, "risk": None if x.get("risk") is None else round(x["risk"], 2),
           "ratio": None if x.get("rr") is None else round(x["rr"], 2), "best_r": x.get("best_r"), "exit_at": x["exit_at"], "why": None}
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
    """Every trade session on the given minutes, in the shape of the other engines' past (strategies/tracker.py)."""
    if not minutes:
        return {"setups": []}
    bars = candles(minutes)
    start = since_ms if since_ms is not None else max(min(minutes), max(minutes) - days_back * 86_400_000)
    out = []
    for x in book(bars, start):
        if x["stage"] not in ("open", "closed"):
            continue
        tr = trade(x)
        out.append({"key": x["key"], "side": x["side"], "skipped": False, "gap_ms": x["box_from"], "ret_ms": x["box_to"],
                    "conf_ms": x["shift_ms"], "entry_ms": x["entry_ms"], "entry": tr["entry"], "stop": tr["stop"], "target": tr["target"],
                    "exit": tr.get("exit"), "exit_ms": tr.get("exit_ms"), "exit_kind": tr.get("exit_kind"), "net_pts": tr.get("net_pts"),
                    "net_usd": tr.get("net_usd"), "ratio": f"{x['rr']:.2f}", "risk_pts": f"{x['risk']:.2f}", "r": tr.get("r"),
                    "best_r": x.get("best_r"), "why": None, "status": tr["status"], "box_hi": f"{x['hi']:.2f}", "box_lo": f"{x['lo']:.2f}"})
    return {"setups": out}


# ---- minutes: the live recorder, older days from the database --------------------------------------------------------

def history_minutes(since_ms: int = 0, before_ms: int | None = None) -> dict:
    from bots.tradegenome_sentinel.alerts import asiabo
    return asiabo.history_minutes(since_ms, before_ms)


def minutes(now: datetime, days_back: int = WINDOW_DAYS, live_dir: Path | None = None) -> dict:
    from bots.tradegenome_sentinel.alerts import trend200
    return trend200.minutes(now, days_back, live_dir)


# ---- messages ---------------------------------------------------------------------------------------------------------

def hm(ms: int) -> str:
    m = (ms // 60000 + 330) % 1440
    return f"{m // 60:02d}:{m % 60:02d}"


def _head(label: str, x: dict) -> str:
    return side_head(label, x["side"] in ("long", "buy"))


def box_text(label: str, x: dict) -> str:
    return (f"⏳ {label}: {NAME} · box ready (heads-up, no trade yet)\nBox {hm(x['box_from'])}–{hm(x['box_to'])} IST (13–17 NY): "
            f"high {x['hi']:.2f} · low {x['lo']:.2f} ({x['hi'] - x['lo']:.1f} pts)\n"
            f"Watch {hm(x['win_from'])}–{hm(x['entry_end'])} IST: a sweep above the high → look for a SELL; below the low → a BUY\n"
            f"Then: a 5M close through the last swing, the FVG it leaves, a limit at the FVG middle\nTarget: the other side of the box")


def limit_text(label: str, p: dict) -> str:
    buy = p["side"] == "buy"
    return (f"{side_head(label, buy)}: {NAME} LIMIT READY (paper)\n{'BUY' if buy else 'SELL'} limit {p['entry']:.2f} "
            f"(middle of the 5M FVG {p['fvg'][0]:.2f}–{p['fvg'][1]:.2f}) until {hm(p['valid_to'])} IST\n"
            f"SL {p['stop']:.2f} ({p['risk']:.1f} pts, beyond the sweep {'low' if buy else 'high'} {p['ext']:.2f}) · "
            f"TP {p['target']:.2f} (box {'high' if buy else 'low'}, {p['rr']:.1f}R)\nAt +1R the SL moves to entry + costs + 0.1R\n"
            f"Sentinel places no orders.")


def ready_text(label: str, x: dict) -> str:
    return (f"{_head(label, x)}: {NAME} IN THE TRADE (paper)\nFilled {x['entry']:.2f} at {hm(x['entry_ms'])} IST\n"
            f"SL {x['stop']:.2f} ({x['risk']:.1f} pts) · TP {x['target']:.2f} ({x['rr']:.1f}R)\n"
            f"At +1R ({x['entry'] + (x['risk'] if x['side'] == 'long' else -x['risk']):.2f}) the SL moves to {x['be_px']:.2f}\n"
            f"Out at {hm(x['exit_at'])} IST at the latest\nNext: SL, TP or the time exit")


def be_text(label: str, x: dict) -> str:
    return (f"{_head(label, x)}: {NAME} +1R reached · move SL to {x['be_px']:.2f}\nEntry {x['entry']:.2f} · TP {x['target']:.2f}\n"
            f"The trade can no longer lose after costs")


def result_text(label: str, x: dict, sc: dict) -> str:
    what = {"sl": "SL hit", "be": "Locked-profit SL hit", "tp": "Target hit", "time": f"Time exit {hm(x['exit_at'])} IST"}.get(x["exit_kind"], "Exit")
    usd = Decimal(str(x["net_pts"])) * LOTS
    return (f"{_head(label, x)}: {NAME} {what} at {hm(x['exit_ms'])} IST\nEntry {x['entry']:.2f} · Exit {x['exit']:.2f} · best {x['best_r']:+.1f}R\n"
            f"{x['net_pts']:+.2f} pts ({x['r']:+.2f}R, ${usd:+.2f} at {LOTS} lots) after costs\n"
            f"Paper score {sc['wins']}/{sc['trades']} won, {sc['net_r']:+.2f}R\nNext: the next Asia session")


def no_trade_text(label: str, x: dict) -> str:
    n = len(x.get("setups") or [])
    why = "no sweep → shift → FVG setup filled" + (f" ({n} setup{'s' if n != 1 else ''} seen, none filled or all skipped)" if n else " (no setup formed)")
    return f"⚪ {label}: {NAME} · no trade this session\n{why}\nNext: the next Asia session"


# ---- the trade's story (doc 89 / 102 shape) -------------------------------------------------------------------------

def story(bars: list[tuple], x: dict) -> dict:
    from bots.tradegenome_sentinel.alerts import story_phases
    return story_phases.apply(_story(bars, x))


def _story(bars: list[tuple], x: dict) -> dict:
    side = x.get("side") or "long"
    sd = 1 if side in ("long", "buy") else -1
    end = x.get("exit_ms") or x["exit_at"]
    out = {"strategy": "asiafvg", "name": NAME, "side": "long" if sd == 1 else "short", "tf": "5M", "tf_ms": M5, "key": x["key"],
           "head": f"{'BUY' if sd == 1 else 'SELL'} · Asia sweep FVG {hm(x['entry_ms']) + ' IST' if x.get('entry_ms') else ''}".strip(),
           "frame": {"from_ms": x["box_from"], "to_ms": end}, "lines": [], "touches": [], "candles": [], "series": [],
           "levels": [], "path": [], "checks": [], "facts": [], "now": None,
           "steps": [{"ms": x["box_to"], "tf": "5M", "step": "Setup ready", "at": x["box_to"],
                      "text": "the 13–17 NY box is complete" if "hi" in x else "the box is forming"}]}
    if "hi" not in x:
        return out
    out["lines"] = [{"kind": "box", "points": [[x["box_from"], x["hi"]], [x["entry_end"], x["hi"]]], "label": f"Box high {x['hi']:.2f}",
                     "tip": "highest 5M high 13:00–17:00 NY"},
                    {"kind": "box", "points": [[x["box_from"], x["lo"]], [x["entry_end"], x["lo"]]], "label": f"Box low {x['lo']:.2f}",
                     "tip": "lowest 5M low 13:00–17:00 NY"}]
    if x.get("entry") is None:
        return out
    entry, sl, risk = x["entry"], x["stop"], x["risk"]
    out["candles"] += [{"ms": x["ext_ms"], "tf_ms": M5, "kind": "sweep", "label": f"Sweep {x['ext']:.2f}", "tip": "the sweep's extreme beyond the box"},
                       {"ms": x["shift_ms"], "tf_ms": M5, "kind": "shift", "label": "Shift", "tip": f"5M close through the swing {x['swing']:.2f}"},
                       {"ms": x["fvg_ms"], "tf_ms": M5, "kind": "fvg", "label": f"FVG {x['fvg'][0]:.2f}–{x['fvg'][1]:.2f}", "tip": "the 3-candle gap"}]
    out["levels"] += [{"kind": "entry", "price": entry, "from_ms": x["entry_ms"], "to_ms": end, "label": f"Entry {entry:.2f}", "tip": "limit at the FVG middle"},
                      {"kind": "sl", "price": sl, "from_ms": x["entry_ms"], "to_ms": end, "label": f"SL {sl:.2f}", "tip": "beyond the sweep + 0.10"},
                      {"kind": "tp", "price": x["target"], "from_ms": x["entry_ms"], "to_ms": end, "label": f"TP {x['target']:.2f}", "tip": "the other side of the box"}]
    for k in (1, 2, 3):
        p = entry + sd * k * risk
        if (p - x["target"]) * sd < 0:
            out["levels"].append({"kind": "level", "price": p, "from_ms": x["entry_ms"], "to_ms": end, "label": f"{k}R {p:.2f}", "tip": f"{k} × risk"})
    out["checks"] += [{"ok": True, "text": f"Box {x['hi'] - x['lo']:.1f} pts"}, {"ok": True, "text": f"SL {risk:.1f} pts · target {x['rr']:.1f}R"}]
    out["steps"].append({"ms": x["entry_ms"], "tf": "5M", "step": "In the trade", "text": f"entry {entry:.2f}, SL {sl:.2f}, TP {x['target']:.2f}"})
    path_end = x.get("be_ms") or end
    out["path"].append({"from_ms": x["entry_ms"], "to_ms": path_end, "price": sl, "label": f"SL {sl:.2f}", "tip": "the first SL"})
    if x.get("be_ms"):
        out["path"].append({"from_ms": x["be_ms"], "to_ms": end, "price": x["be_px"], "label": f"SL {x['be_px']:.2f}", "tip": "+1R reached: SL locks costs + 0.1R"})
        out["steps"].append({"ms": x["be_ms"], "tf": "5M", "step": "+1R", "text": f"SL moved to {x['be_px']:.2f}"})
    if x["stage"] == "open":
        out["now"] = {"ms": bars[-1][0], "price": x["now"], "r": x["now_r"], "best_r": x["best_r"], "sl": x["stop_now"]}
    elif x["stage"] == "closed":
        why = {"sl": "SL hit", "be": "locked SL hit", "tp": "target hit", "time": "time exit"}[x["exit_kind"]]
        out["steps"].append({"ms": x["exit_ms"], "tf": "5M", "step": "Result", "text": f"{why} at {x['exit']:.2f}: {x['r']:+.2f}R ({x['net_pts']:+.2f} pts after costs)"})
        out["levels"].append({"kind": "exit", "price": x["exit"], "from_ms": x["exit_ms"], "to_ms": x["exit_ms"] + 6 * M5,
                              "label": f"Exit {x['exit']:.2f}", "tip": f"{x['r']:+.2f}R"})
        out["facts"] = [{"name": "Best", "value": f"{x['best_r']:+.2f}R"}, {"name": "Risk", "value": f"{risk:.2f} pts"}]
    return out


def story_of(minutes: dict, key: str) -> dict | None:
    try:
        d = date.fromisoformat(key.split("|")[1])
    except (IndexError, ValueError):
        return None
    bars = candles(minutes)
    x = day(bars, d)
    return story(bars, x) if "hi" in x else None
