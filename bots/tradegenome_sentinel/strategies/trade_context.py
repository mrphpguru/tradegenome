"""The market around a trade (trade-context-1, phase 2 of the plan "From idea to paper", owner 1 Jan 2027): for any rule's
trades, from the Mark Library only (config/trade_context.json):

    ctx_session       the last named session that ended before the entry (asia / london / newyork; NSE / MCX their day)
    ctx_session_move  with | against | flat: that session's open-to-close move against the trade's side
    ctx_candle_atr    the signal candle's high-low in library ATR(14) of the rule's timeframe
    ctx_trend         with | against: the entry price against the library EMA(200) on 1-hour candles, by side
    ctx_vol           calm | normal | busy (ctx_vol_x = the 24 hours before the entry against their usual range)

    add(trades, f, market, ir) -> the same trades with these keys (missing when the data can't tell)

Read only: no rule decision uses it. Callers: strategies/bench.py (every stored backtest trade), strategies/trade_extras.py
(older runs), Laravel TradeReport shows it.
"""
from __future__ import annotations

import bisect
import json
import statistics
from functools import lru_cache
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel.strategies import tracker

CONFIG = tracker.REPO / "config" / "trade_context.json"
MIN, HOUR, DAY = 60_000, 3_600_000, 86_400_000


@lru_cache(maxsize=1)
def config() -> dict:
    return json.loads(CONFIG.read_text(encoding="utf-8"))


def _range(f: dict, lo: int, hi: int) -> float | None:
    got = [f[t] for t in range(lo - lo % MIN, hi, MIN) if t in f]
    return (max(float(c[1]) for c in got) - min(float(c[2]) for c in got)) if len(got) > 60 else None


def add(trades: list[dict], f: dict, market: str, ir: dict | None) -> list[dict]:
    """The trades with their ctx_* keys. f: 1-minute candles {ms: (o, h, l, c)} covering the trades and a warm-up."""
    from bots.tradegenome_sentinel import session_catalog
    from bots.tradegenome_sentinel.strategies import ir_eval, levels
    if not trades or not f:
        return trades
    c = config()
    ir = ir or {}
    f = {int(t): tuple(float(v) for v in x[:4]) for t, x in f.items()}  # stored candles are Decimal
    tz_name = str(ir.get("tz") or "Asia/Kolkata")
    tz = ZoneInfo(tz_name)
    tf = ir_eval.TF_MIN.get(str(ir.get("tf") or "5m"), 5)
    hours = ir_eval.hours_of(ir) if ir else "all"
    sess = c["sessions"].get(session_catalog.set_of(market), c["sessions"]["world"])
    lo, hi = min(int(t["entry_ms"]) for t in trades), max(int(t["entry_ms"]) for t in trades) + DAY
    tr = c["trend"]
    rows = [(t, e) for t, _, e in ir_eval.ema_rows(f, lo - 2 * DAY, hi, int(tr["tf"]), int(tr["period"]), tz, hours) if e is not None]
    starts = [t for t, _ in rows]
    vc = c["volatility"]
    out = []
    for t in trades:
        x = dict(t)
        at, sg = int(t["entry_ms"]), 1 if t.get("side") in ("long", "buy") else -1
        conf = int(t.get("conf_ms") or at)
        a1h = ir_eval.atr(f, at, 60, tz, 14, hours)
        last = None
        for wid in sess:
            m = levels.move(wid, f, tz_name, at)
            if m and (last is None or m["to_ms"] > last[1]["to_ms"]):
                last = (wid, m)
        if last:
            wid, m = last
            d = m["close"] - m["open"]
            x["ctx_session"] = wid
            x["ctx_session_move"] = "flat" if a1h and abs(d) < float(c["flat_share"]) * a1h else ("with" if d * sg > 0 else "against")
        a = ir_eval.atr(f, conf, tf, tz, int(c["candle"]["atr_period"]), hours)
        sig = [f[k] for k in range(conf - tf * MIN, conf, MIN) if k in f]
        if a and sig:
            x["ctx_candle_atr"] = round((max(float(b[1]) for b in sig) - min(float(b[2]) for b in sig)) / a, 2)
        i = bisect.bisect_right(starts, at - int(tr["tf"]) * MIN) - 1  # the last 1-hour candle closed by the entry
        if i >= 0:
            x["ctx_trend"] = "with" if (float(t["entry"]) - rows[i][1]) * sg > 0 else "against"
        now = _range(f, at - DAY, at)
        past = [r for k in range(1, int(vc["days"]) + 1) if (r := _range(f, at - (k + 1) * DAY, at - k * DAY))]
        if now and len(past) >= 5:
            v = now / statistics.median(past)
            x["ctx_vol_x"] = round(v, 2)
            x["ctx_vol"] = "calm" if v < float(vc["calm_below"]) else "busy" if v > float(vc["busy_above"]) else "normal"
        out.append(x)
    return out


KEYS = ("ctx_session", "ctx_session_move", "ctx_candle_atr", "ctx_trend", "ctx_vol", "ctx_vol_x")
