"""News bracket 1.0 live signals (107_NEWS_BRACKET.md) — gold and silver around the big US releases, paper, no orders.

The rule (version 1.0), for every Fed rate decision, US CPI and US jobs report (the News Risk Engine's HIGH events):
  1. A = 15M ATR(14, Wilder) from the 15M candles (built from 1M) of the 120 quarter hours before the release.
  2. P = the close of the minute before the release. Buy stop P + 0.25 A, sell stop P − 0.25 A, one cancels the other,
     live from the release minute for 10 minutes. A stop fills at its level, or at the minute's open if it opened
     beyond it, plus slippage. If one minute reaches both levels, the side against that minute's close is taken
     (the losing one: the research's conservative rule).
  3. Stop 1.5 A from the fill. On the fill minute the stop counts as hit if the minute reached it.
  4. No target. Out at the close of the 15th minute after the release (minus slippage).
  5. Cost a fill: fee 0.01 % + slippage $3 on gold, the same share of the price on silver ($3 × price / 3,800).

A line-for-line port of research_news_event_2026-12-10 (scripts/engine.py fam_a with X 0.25, S 1.5, H 15, conservative
fills; scripts/run.py). Parity is proved by tests/test_sentinel_newsbr.py. Pure functions; the alert loop
(alerts/__main__.py pass_newsbr) owns state and messages and recomputes every pass, so it restarts cleanly.
"""
from __future__ import annotations

import json
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel.alerts.engine import side_head
from bots.tradegenome_sentinel.data import native

NAME = "News bracket"
VERSION = "1.0"
M1, M15 = 60_000, 900_000
TYPES = {"fomc_decision": "Fed rate decision", "us_cpi": "US CPI", "us_jobs": "US jobs report"}
X_ATR, STOP_ATR = 0.25, 1.5
LIVE_MIN, HOLD_MIN = 10, 15
ARM_MIN = 5  # the heads-up card goes this many minutes before the release
ATR_N, ATR_SLOTS = 14, 120
# Rule 1.0 slippage a fill (research cost): a fixed $3 on gold, the same share of the price ($3 at 3,800) on silver.
SLIP = {"xau": ("usd", 3.0), "xag": ("share", 3.0 / 3800.0)}
MARKETS = tuple(SLIP)
WINDOW_DAYS = 3
DEFAULTS = {"on": True, "heads_up": True, "version": VERSION}
NEWS = native.STORAGE / "news"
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


def slip(market: str, price: float) -> float:
    kind, v = SLIP[market]
    return v if kind == "usd" else v * price


def unit(market: str) -> dict:
    """The market's pair (registry), fee (instrument profile) and paper size / decimals (the paper units, ema5.units)."""
    from bots.tradegenome_sentinel import markets as registry
    from bots.tradegenome_sentinel.alerts import ema5
    from bots.tradegenome_sentinel.instrument import profile as ip
    u = ema5.units(market)
    return {"pair": registry.get(market).pair, "fee": float(ip.get(market).fee_rate), "lots": u["lots"], "dp": u["dp"],
            "size": ema5.for_market(market).UNITS["size"]}


# ---- the releases ------------------------------------------------------------------------------------------------------

def events(root: Path = NEWS) -> list[tuple[int, str]]:
    """(release ms, type) of every Fed decision / CPI / jobs report: the past ones from the measured reactions
    (reactions.json), the coming ones from the calendar (calendar.json, not cancelled). One per minute."""
    by: dict[int, str] = {}
    try:
        for k, v in json.loads((root / "reactions.json").read_text(encoding="utf-8")).items():
            typ = k.split(":")[0]
            if typ in TYPES:
                by.setdefault(int(v["release_ms"]), typ)
    except (OSError, ValueError):
        pass
    try:
        cal = json.loads((root / "calendar.json").read_text(encoding="utf-8")).get("events") or {}
        for e in cal.values():
            if e.get("type") in TYPES and e.get("scheduled_ms") and e.get("status") != "cancelled":
                by.setdefault(int(e["scheduled_ms"]), e["type"])
    except (OSError, ValueError):
        pass
    order = list(TYPES)
    return sorted((t, typ) for t, typ in by.items() if typ in order)


# ---- research engine port ---------------------------------------------------------------------------------------------

def atr15(b: dict, t0: int, n: int = ATR_N) -> float | None:
    """The Mark Library Wilder ATR(14) of every 15M candle (built from 1M) read that closed before t0, after the
    library's warm-up (owner's yes 24 Dec 2026 after strategies/live_diff.py newsbr: every trade of 120 days the same);
    the research's 120-slot ATR (own_atr15) only while fewer candles are read."""
    from bots.tradegenome_sentinel.marks import indicators
    end = (t0 // M15) * M15
    agg: dict[int, list[float]] = {}
    for t in sorted(t for t in b if t < end):
        o, h, lo, c = b[t][:4]
        k = t - t % M15
        r = agg.get(k)
        agg[k] = [o, h, lo, c] if r is None else [r[0], max(r[1], h), min(r[2], lo), c]
    bars = [agg[k] for k in sorted(agg)]
    if len(bars) >= indicators.warm("atr", n):
        v = indicators.atr([x[1] for x in bars], [x[2] for x in bars], [x[3] for x in bars], n)[-1]
        if v is not None:
            return v
    return own_atr15(b, t0, n)


def own_atr15(b: dict, t0: int, n: int = ATR_N) -> float | None:
    """Wilder ATR(14) of 15M bars (built from 1M) that closed before t0 (research engine.atr15)."""
    start = (t0 // M15) * M15 - ATR_SLOTS * M15
    bars15 = []
    for s in range(start, (t0 // M15) * M15, M15):
        xs = [b[t] for t in range(s, s + M15, M1) if t in b]
        if xs:
            bars15.append((xs[0][0], max(x[1] for x in xs), min(x[2] for x in xs), xs[-1][3]))
    if len(bars15) < n + 5:
        return None
    trs = [bars15[0][1] - bars15[0][2]] + [max(h - lo, abs(h - pc), abs(lo - pc))
                                         for (_, h, lo, _), (_, _, _, pc) in zip(bars15[1:], bars15[:-1])]
    a = sum(trs[:n]) / n
    for x in trs[n:]:
        a = (a * (n - 1) + x) / n
    return a


def last_close(b: dict, t: int, look: int = 10) -> float | None:
    for d in range(look):
        x = b.get(t - d * M1)
        if x:
            return x[3]
    return None


def event(b: dict, t0: int, typ: str, market: str, now_ms: int | None = None) -> dict:
    """One release on one market. stage: future · armed (heads-up window) · hole (no ATR / no price) · waiting (levels
    live, no fill yet) · none (10 min without a fill) · open · closed. b: open ms → (o, h, l, c) floats."""
    now_ms = now_ms if now_ms is not None else (max(b) + M1 if b else t0)
    key = f"newsbr|{t0}"
    base = {"key": key, "t0": t0, "type": typ, "name": TYPES[typ], "market": market,
            "live_to": t0 + LIVE_MIN * M1, "exit_at": t0 + HOLD_MIN * M1}
    if now_ms < t0 - ARM_MIN * M1:
        return base | {"stage": "future"}
    A = atr15(b, t0)
    if now_ms < t0:
        p_now = last_close(b, (now_ms // M1) * M1 - M1)
        return base | {"stage": "armed", "atr": A, "price": p_now,
                       "dist": None if A is None else X_ATR * A, "stop_dist": None if A is None else STOP_ATR * A}
    p = last_close(b, t0 - M1)
    if A is None or p is None:
        return base | {"stage": "hole"}
    sl_ = slip(market, p)
    fee = unit(market)["fee"]
    up, dn = p + X_ATR * A, p - X_ATR * A
    base |= {"atr": A, "ref": p, "buy_level": up, "sell_level": dn, "slip": sl_, "stop_dist": STOP_ATR * A}
    hit = None
    for t in range(t0, t0 + LIVE_MIN * M1, M1):
        x = b.get(t)
        if not x:
            continue
        o, h, lo, c = x
        hit_up, hit_dn = h >= up, lo <= dn
        if hit_up and hit_dn:
            side = -1 if c >= o else 1
        elif hit_up:
            side = 1
        elif hit_dn:
            side = -1
        else:
            continue
        trig = up if side > 0 else dn
        hit = (side, (max(trig, o) if side > 0 else min(trig, o)) + side * sl_, t, hit_up and hit_dn)
        break
    if hit is None:
        done = now_ms >= t0 + LIVE_MIN * M1 and (max(b) + M1 if b else 0) >= t0 + LIVE_MIN * M1
        return base | {"stage": "none" if done else "waiting"}
    side, fill, te, both = hit
    stop = fill - side * STOP_ATR * A
    risk = abs(fill - stop) + sl_ + fee * 2 * abs(fill)
    row = base | {"side": "long" if side > 0 else "short", "s": side, "entry_ms": te, "entry": fill,
                  "level": up if side > 0 else dn, "stop": stop, "risk": risk, "both": both}
    end = base["exit_at"]
    best = worst = 0.0
    last = None
    for t in range(te, end, M1):
        x = b.get(t)
        if not x:
            continue
        o, h, lo, c = x
        if (lo <= stop) if side > 0 else (h >= stop):
            gap = min(stop, o) if side > 0 else max(stop, o)
            px = stop if t == te else gap
            return _close(row, t, px - side * sl_, "stop", fee, best, -1.0)
        best = max(best, ((h - fill) if side > 0 else (fill - lo)) / risk)
        worst = min(worst, ((lo - fill) if side > 0 else (fill - h)) / risk)
        last = (t, c)
    if last is None or (now_ms < end) or (last[0] + M1 < end and now_ms < end + 5 * M1):
        p_last = last[1] if last else fill
        return row | {"stage": "open", "best_r": round(best, 2), "worst_r": round(worst, 2), "now": p_last,
                      "now_r": round(((p_last - fill) * side) / risk, 2)}
    return _close(row, last[0] + M1, last[1] - side * sl_, "time", fee, best, worst)


def _close(row: dict, exit_ms: int, exit_px: float, why: str, fee: float, best: float, worst: float) -> dict:
    s, fill = row["s"], row["entry"]
    pnl = (exit_px - fill) * s - fee * (abs(fill) + abs(exit_px))
    return row | {"stage": "closed", "exit_ms": exit_ms, "exit": exit_px, "exit_kind": why, "best_r": round(best, 2), "worst_r": round(worst, 2),
                  "net_pts": pnl, "r": round(pnl / row["risk"], 3)}


def book(b: dict, market: str, since_ms: int, now_ms: int | None = None, evs: list | None = None) -> list[dict]:
    """Every release from since_ms up to the heads-up window of the next one."""
    now_ms = now_ms if now_ms is not None else (max(b) + M1 if b else 0)
    out = []
    for t0, typ in (evs if evs is not None else events()):
        if t0 < since_ms or t0 - ARM_MIN * M1 > now_ms:
            continue
        out.append(event(b, t0, typ, market, now_ms))
    return out


# ---- the tracker's and the alert state's shapes -----------------------------------------------------------------------

def _f(v, dp: int):
    return None if v is None else f"{v:.{dp}f}"


def trade(x: dict) -> dict:
    """A release row in the shape of the other engines' trades (protect/, status/, decisions/ read these)."""
    dp = unit(x["market"])["dp"]
    status = {"open": "open", "waiting": "waiting", "armed": "waiting"}.get(x["stage"])
    if x["stage"] == "closed":
        status = "win" if x["net_pts"] > 0 else "loss"
    out = {"key": x["key"], "side": x.get("side"), "entry_ms": x.get("entry_ms"), "entry": _f(x.get("entry"), dp),
           "stop": _f(x.get("stop"), dp), "target": None, "trail": False, "status": status,
           "risk": None if x.get("risk") is None else round(x["risk"], dp), "best_r": x.get("best_r"),
           "exit_at": x["exit_at"], "event": x["type"], "why": None}
    if x["stage"] == "closed":
        lots = unit(x["market"])["lots"]
        out |= {"exit": _f(x["exit"], dp), "exit_ms": x["exit_ms"], "exit_kind": x["exit_kind"],
                "net_pts": _f(x["net_pts"], dp), "net_usd": str(round(Decimal(str(x["net_pts"])) * lots, 2)), "r": x["r"]}
    return out


def score(trades: list[dict]) -> dict:
    done = [t for t in trades if t.get("status") in ("win", "loss")]
    pts = sum((Decimal(t["net_pts"]) for t in done), Decimal(0))
    return {"trades": len(done), "wins": sum(t["status"] == "win" for t in done), "net_pts": str(pts),
            "net_r": round(sum(float(t.get("r") or 0) for t in done), 2)}


def floats(minutes: dict) -> dict:
    return {t: tuple(float(v) for v in x[:4]) for t, x in minutes.items()}


def past(minutes: dict, s: dict | None = None, days_back: int = 10_000, since_ms: int | None = None,
         market: str = "xau", evs: list | None = None) -> dict:
    """Every release traded on the given minutes, in the shape of the other engines' past (strategies/tracker.py)."""
    if not minutes:
        return {"setups": []}
    b = floats(minutes)
    start = since_ms if since_ms is not None else max(min(b), max(b) - days_back * 86_400_000)
    dp = unit(market)["dp"]
    out = []
    for x in book(b, market, start, evs=evs):
        if x["stage"] not in ("open", "closed"):
            continue
        tr = trade(x)
        out.append({"key": x["key"], "side": x["side"], "skipped": False, "gap_ms": x["t0"], "ret_ms": x["t0"],
                    "conf_ms": x["entry_ms"], "entry_ms": x["entry_ms"], "entry": tr["entry"], "stop": tr["stop"],
                    "target": None, "exit": tr.get("exit"), "exit_ms": tr.get("exit_ms"), "exit_kind": tr.get("exit_kind"),
                    "net_pts": tr.get("net_pts"), "net_usd": tr.get("net_usd"), "ratio": f"{STOP_ATR:.2f}",
                    "risk_pts": _f(x["risk"], dp), "r": tr.get("r"), "best_r": x.get("best_r"), "why": None,
                    "status": tr["status"], "event": x["type"], "both_sides": x["both"]})
    return {"setups": out}


# ---- minutes: the live recorder, older days from the database --------------------------------------------------------

def history_minutes(market: str, since_ms: int = 0, before_ms: int | None = None) -> dict:
    from bots.tradegenome_sentinel.store import instrument_bars
    from bots.tradegenome_sentinel.store.db import connect

    conn = connect()
    rows = instrument_bars.minutes(conn, unit(market)["pair"], since_ms, before_ms)
    conn.close()
    return {int(t): (Decimal(str(o)), Decimal(str(h)), Decimal(str(lo)), Decimal(str(x))) for t, o, h, lo, x in rows}


def minutes(market: str, now: datetime, days: int = WINDOW_DAYS, live_dir: Path | None = None) -> dict:
    """The market recorder's settled minutes of the last `days` days, the part before the recording from the database."""
    from bots.tradegenome_sentinel.alerts import ema5, store

    now_ms = int(now.timestamp() * 1000)
    root = live_dir or store._live_dir(market)
    live = {t: v for t, v in ema5.recent_minutes(now, days=days, root=root).items() if t < now_ms} if root else {}
    start = int((now - timedelta(days=days)).timestamp() * 1000) // 86_400_000 * 86_400_000
    first = min(live) if live else now_ms
    if first <= start:
        return live
    key = (market, now.strftime("%Y-%m-%d %H"), days)
    if key not in _archive:
        for k in [k for k in _archive if k[0] == market]:
            del _archive[k]
        _archive[key] = history_minutes(market, start, first)
    return {**_archive[key], **live}


# ---- messages (facts; the rule's levels) ----------------------------------------------------------------------------

def hm(ms: int) -> str:
    m = (ms // 60000 + 330) % 1440
    return f"{m // 60:02d}:{m % 60:02d}"


def _p(x: dict, v) -> str:
    return "—" if v is None else f"{v:.{unit(x['market'])['dp']}f}"


def armed_text(label: str, x: dict) -> str:
    if x.get("atr") is None:
        return f"⏳ {label}: {NAME} · {x['name']} at {hm(x['t0'])} IST\nATR(15M) not known (data short): no trade this time"
    p = x.get("price")
    lv = "" if p is None else (f"\nAt the price now ({_p(x, p)}): BUY above {_p(x, p + x['dist'])} · SELL below {_p(x, p - x['dist'])}"
                               f"\n(the levels are set from the {hm(x['t0'] - M1)} IST close)")
    return (f"⏳ {label}: {NAME} · {x['name']} at {hm(x['t0'])} IST (heads-up, no trade yet)\n"
            f"Buy stop and sell stop {_p(x, x['dist'])} either side (0.25 × ATR(15M) {_p(x, x['atr'])}); one cancels the other{lv}\n"
            f"SL {_p(x, x['stop_dist'])} from the fill (1.5 ATR) · no target · out at {hm(x['exit_at'])} IST\n"
            f"Next: the first level hit until {hm(x['live_to'])} IST")


def ready_text(label: str, x: dict) -> str:
    both = "\nThe release minute reached both levels: the rule takes the losing side (as tested)" if x.get("both") else ""
    return (f"{side_head(label, x['side'] == 'long')}: {NAME} IN THE TRADE (paper) · {x['name']}\n"
            f"Entry {_p(x, x['entry'])} at {hm(x['entry_ms'])} IST ({'buy' if x['side'] == 'long' else 'sell'} stop "
            f"{_p(x, x['level'])} from the {hm(x['t0'] - M1)} close {_p(x, x['ref'])} ± 0.25 ATR, + slippage {_p(x, x['slip'])})\n"
            f"SL {_p(x, x['stop'])} (1.5 ATR = {_p(x, x['stop_dist'])}) · no target · out at {hm(x['exit_at'])} IST{both}\n"
            f"Sentinel places no orders.\nNext: the SL, or the time exit at {hm(x['exit_at'])} IST")


def result_text(label: str, x: dict, sc: dict) -> str:
    what = {"stop": "SL hit", "time": f"Time exit {hm(x['exit_at'])} IST"}.get(x["exit_kind"], "Exit")
    lots = unit(x["market"])["lots"]
    usd = Decimal(str(round(x["net_pts"], 6))) * lots
    return (f"{side_head(label, x['side'] == 'long')}: {NAME} {what} at {hm(x['exit_ms'])} IST · {x['name']}\n"
            f"Entry {_p(x, x['entry'])} · Exit {_p(x, x['exit'])} · best {x['best_r']:+.1f}R\n"
            f"{x['net_pts']:+.{unit(x['market'])['dp']}f} pts ({x['r']:+.2f}R, ${usd:+.2f} at {lots}) after costs\n"
            f"Live score {sc['wins']}/{sc['trades']} won, {sc['net_r']:+.2f}R\nNext: the next Fed / CPI / jobs release")


def no_trade_text(label: str, x: dict) -> str:
    why = ("ATR or the price before the release not recorded" if x["stage"] == "hole"
           else f"neither {_p(x, x['buy_level'])} nor {_p(x, x['sell_level'])} was reached by {hm(x['live_to'])} IST")
    return f"⚪ {label}: {NAME} · {x['name']} · no trade\n{why}\nNext: the next Fed / CPI / jobs release"


# ---- the trade's story (doc 89 / 102 shape) -------------------------------------------------------------------------

def story(b: dict, x: dict) -> dict:
    from bots.tradegenome_sentinel.alerts import story_phases
    return story_phases.apply(_story(b, x))


def _story(b: dict, x: dict) -> dict:
    side = x.get("side") or "long"
    sd = 1 if side == "long" else -1
    end = x.get("exit_ms") or x["exit_at"]
    out = {"strategy": "newsbr", "name": NAME, "side": side, "tf": "1M", "tf_ms": M1, "key": x["key"],
           "head": f"{'BUY' if sd == 1 else 'SELL'} · {x['name']} {hm(x['t0'])} IST",
           "frame": {"from_ms": x["t0"] - 30 * M1, "to_ms": end + 15 * M1}, "lines": [], "touches": [], "candles": [],
           "series": [], "levels": [], "path": [], "checks": [], "facts": [], "now": None,
           "steps": [{"ms": x["t0"] - M1, "tf": "1M", "step": "Setup ready", "at": x["t0"] - M1,
                      "text": f"{x['name']} at {hm(x['t0'])} IST: levels from the {hm(x['t0'] - M1)} close"}]}
    if "buy_level" in x:
        out["levels"] = [{"kind": "level", "price": x["buy_level"], "from_ms": x["t0"], "to_ms": x["live_to"], "label": f"Buy above {_p(x, x['buy_level'])}",
                          "tip": "close before the release + 0.25 ATR(15M): a buy stop, live 10 minutes"},
                         {"kind": "level", "price": x["sell_level"], "from_ms": x["t0"], "to_ms": x["live_to"], "label": f"Sell below {_p(x, x['sell_level'])}",
                          "tip": "close before the release − 0.25 ATR(15M): a sell stop, one cancels the other"}]
        out["checks"].append({"ok": True, "text": f"ATR(15M) {_p(x, x['atr'])}: levels {_p(x, X_ATR * x['atr'])} either side"})
    if x.get("entry") is None:
        return out
    entry, sl = x["entry"], x["stop"]
    if x.get("both"):
        out["checks"].append({"ok": False, "text": "the release minute reached both levels: the losing side is taken (as tested)"})
    out["candles"].append({"ms": x["entry_ms"], "tf_ms": M1, "kind": "break", "label": f"Fill {_p(x, entry)}",
                           "tip": f"{hm(x['entry_ms'])} IST: the {'buy' if sd == 1 else 'sell'} stop filled"})
    out["levels"] += [{"kind": "entry", "price": entry, "from_ms": x["entry_ms"], "to_ms": end, "label": f"Entry {_p(x, entry)}",
                       "tip": "the stop order's fill + slippage"},
                      {"kind": "sl", "price": sl, "from_ms": x["entry_ms"], "to_ms": end, "label": f"SL {_p(x, sl)}",
                       "tip": "1.5 ATR(15M) from the fill"}]
    out["steps"].append({"ms": x["entry_ms"], "tf": "1M", "step": "In the trade",
                         "text": f"entry {_p(x, entry)}, SL {_p(x, sl)}, no target, out at {hm(x['exit_at'])} IST"})
    out["path"].append({"from_ms": x["entry_ms"], "to_ms": end, "price": sl, "label": f"SL {_p(x, sl)}", "tip": "the SL never moves"})
    if x["stage"] == "open":
        t_last = max(b)
        out["now"] = {"ms": t_last, "price": x["now"], "r": x["now_r"], "best_r": x["best_r"], "sl": sl}
        out["steps"].append({"ms": t_last, "tf": "1M", "step": "Now", "text": f"{_p(x, x['now'])} · {x['now_r']:+.2f}R open"})
    elif x["stage"] == "closed":
        why = {"stop": "SL hit", "time": "time exit"}[x["exit_kind"]]
        out["steps"].append({"ms": x["exit_ms"], "tf": "1M", "step": "Result", "text": f"{why} at {_p(x, x['exit'])}: {x['r']:+.2f}R"})
        out["levels"].append({"kind": "exit", "price": x["exit"], "from_ms": x["exit_ms"], "to_ms": x["exit_ms"] + 10 * M1,
                              "label": f"Exit {_p(x, x['exit'])}", "tip": f"exit at {hm(x['exit_ms'])} IST: {x['r']:+.2f}R"})
        out["facts"] = [{"name": "Best", "value": f"{x['best_r']:+.2f}R"}, {"name": "Risk", "value": f"{_p(x, x['risk'])} pts"}]
    return out


def story_of(minutes: dict, key: str, market: str = "xau") -> dict | None:
    """The story of one release (key newsbr|<release ms>) on the given minutes."""
    try:
        t0 = int(key.split("|")[1])
    except (IndexError, ValueError):
        return None
    typ = dict(events()).get(t0)
    if typ is None:
        return None
    b = floats(minutes)
    x = event(b, t0, typ, market)
    return story(b, x) if "buy_level" in x else None


class Market:
    """The engine bound to one market (tracker.engine_for, the viewer's story by entry time)."""

    def __init__(self, key: str):
        if key not in MARKETS:
            raise KeyError(f"News bracket has no values for market {key!r}")
        self.key = key
        self.NAME, self.VERSION = NAME, VERSION
        u = unit(key)
        self.LOTS, self.PTS_DP = u["lots"], u["dp"]
        kind, v = SLIP[key]
        self.UNITS = {"dp": u["dp"], "size": u["size"],
                      "fee": f"{u['fee'] * 100:g} % a fill + slippage {f'${v:g}' if kind == 'usd' else f'{v * 100:.3f} % of the price'} a fill"}

    def settings_of(self, saved: dict | None = None) -> dict:
        return settings_of(saved)

    def past(self, minutes: dict, s: dict | None = None, days: int = 10_000, since_ms: int | None = None) -> dict:
        return past(minutes, s, days, since_ms, self.key)

    def story_of(self, minutes: dict, key: str) -> dict | None:
        return story_of(minutes, key, self.key)


def for_market(key: str) -> Market:
    return Market(key)
