"""Strategy IR v1 evaluator (SB-3 step 2; owner 13 Dec 2026: "Build as planned").

Laravel owns the rule (contracts/strategy_ir.schema.json, blocks from contracts/strategy_vocabulary.json) and writes each
approved version to storage/bot-sentinel/strategy-ir/<key>.v<version_id>.json = {version_id, version_number, ir_hash,
request_id, draft_id, approved_at, ir}. This module only reads it: it runs the IR over 1-minute candles and returns the
live engines' past() shape, so strategies/bench.py tests it unchanged (registry engine "ir:<version_id>").

The binding semantics are the schema's description (1)-(12); the trade is followed exactly like the hand-coded
engines (strategies/lab/londonpb.py is the acceptance reference: the same rule as IR must give the same trades).
EMA comes from the Mark Library (marks/indicators.ema) and true ranges from coach/inputs._trs (no second copy of that math). A block with no
implementation here is "needs_person" (coverage()), never skipped.
"""
from __future__ import annotations

import json
import re
import types
from datetime import date, datetime, timedelta
from functools import lru_cache
from pathlib import Path
from zoneinfo import ZoneInfo

from bots.tradegenome_sentinel.strategies import tracker

MIN = 60_000
DAY_MS = 86_400_000
FOLDER = tracker.REPO / "storage" / "bot-sentinel" / "strategy-ir"
VOCAB = tracker.REPO / "contracts" / "strategy_vocabulary.json"
# The rule engine's version (config/strategy_stages.json › rule_engine): raised when a fix changes what it finds, so an
# official test made by an older engine can run once more (Laravel RuleEngine.php reads the same number).
ENGINE_VERSION = int(json.loads((tracker.REPO / "config" / "strategy_stages.json").read_text(encoding="utf-8"))["rule_engine"]["version"])
STORY_VERSION = int(json.loads((tracker.REPO / "config" / "strategy_stages.json").read_text(encoding="utf-8"))["trade_story"]["version"])  # how a story is drawn
DAYS = {"mon": 0, "tue": 1, "wed": 2, "thu": 3, "fri": 4, "sat": 5, "sun": 6}
TF_MIN = {"1m": 1, "3m": 3, "5m": 5, "15m": 15, "30m": 30, "1h": 60, "4h": 240, "1d": 1440}
MARKET = {"ng": "natgas"}  # vocabulary market key -> Sentinel market key
NEED = 0.6  # a candle with under 60 % of its minutes does not exist (semantics 3)


class NeedsPerson(Exception):
    pass


# ---- the export file --------------------------------------------------------------------------------------------------

def load(version_id: int | str, folder: Path | None = None) -> dict:
    hits = sorted((folder or FOLDER).glob(f"*.v{version_id}.json"))
    if not hits:
        raise SystemExit(f"no strategy-ir export for version {version_id}")
    return json.loads(hits[0].read_text(encoding="utf-8"))


def market_of(ir: dict) -> str:
    m = ir.get("market", "xau")
    return MARKET.get(m, m)


def coverage(ir: dict, positions: bool = False) -> list[str]:
    """Blocks / options this evaluator cannot run (empty = it runs). Anything listed makes the rule needs_person.
    positions: the caller prices option legs over the chart trades (options/position.py); others (the R bench, R paper)
    cannot, so for them a rule with option legs waits."""
    bad = []
    for s in ir.get("setup") or []:
        if s["block"] not in SETUP:
            bad.append(f"setup block {s['block']!r}")
    for b in [c for w in ir.get("ways") or [] for c in w.get("all") or []]:
        if b.get("block") not in ONLY_IF:
            bad.append(f"only-if block {b.get('block')!r}")
        elif b["block"] == "expiry_day" and not positions:
            bad.append("only-if 'expiry_day' (needs the option chain's expiry list: the option tests run it)")
        tf = (b.get("params") or {}).get("tf")
        if tf and tf not in TF_MIN:
            bad.append(f"timeframe {tf!r}")
    if (ir.get("day_limits") or {}).get("skip_expiry") and not positions:
        bad.append("skip expiry day (needs the option chain's expiry list: the option tests run it)")
    for part, ok in (("entry", {"order"}), ("stop", {"stop"}), ("target", {"target"})):
        b = ir.get(part) or {}
        if b.get("block") not in ok:
            bad.append(f"{part} block {b.get('block')!r}")
    for b in ir.get("manage") or []:
        if b.get("block") != "manage" or (b.get("params") or {}).get("kind") not in MANAGE:
            bad.append(f"manage {(b.get('params') or {}).get('kind')!r}")
    for b in ir.get("exit") or []:
        if b.get("block") not in EXITS:
            bad.append(f"exit block {b.get('block')!r}")
    for s in ir.get("setup") or []:
        for k in ("tf",):
            tf = (s.get("params") or {}).get(k)
            if tf and tf not in TF_MIN:
                bad.append(f"timeframe {tf!r}")
    pos = ir.get("position") or {}
    if pos.get("instrument", "chart") != "chart" and not (positions and pos.get("instrument") == "options"):
        bad.append(f"position {pos.get('instrument')!r} (priced in rupees by the option tests, not by this one)")
    if (ir.get("stop") or {}).get("params", {}).get("at") == "none" and pos.get("instrument") != "options":
        bad.append("stop 'none' without option legs")
    return bad



# ---- candles -----------------------------------------------------------------------------------------------------------

_STORE = None  # the Store whose minutes are being evaluated: its candles are memoised (SB-4 P2 feature store)


def candle(f: dict, lo: int, minutes_: int, hours: str = "all"):
    """(o, h, l, c) of the 1M candles in [lo, lo + minutes_), or None under 60 % of them (semantics 3). hours (hours_of): a
    candle the market's close cuts short (NSE 15:15 on 1H, a trading day) needs 60 % of the minutes it can have."""
    st = _STORE
    if st is not None and f is st.f:
        k = (lo, minutes_, hours)
        if k not in st.candles:
            st.candles[k] = _candle(f, lo, minutes_, hours)
        return st.candles[k]
    return _candle(f, lo, minutes_, hours)


def candle_kept(f: dict, t: int, tf: int, hours: str) -> bool:
    """indicators.candle_kept, worked out once per candle: every day of a test reads back over the same candles."""
    from bots.tradegenome_sentinel.marks import indicators
    st = _STORE
    if st is None or f is not st.f:
        return indicators.candle_kept(t, tf, hours)
    k = (t, tf, hours)
    if k not in st.kept:
        st.kept[k] = indicators.candle_kept(t, tf, hours)
    return st.kept[k]


def _candle(f: dict, lo: int, minutes_: int, hours: str = "all"):
    can, cuts = minutes_, ()
    if hours in INDIA:
        first, last = _india_day(hours)
        at = (lo + IST_MS) % DAY_MS
        if at >= first:
            can = max(1, min(minutes_, (last - at) // MIN)) if at < last else minutes_
            if hours == "nse":  # the closing auction's minutes (15:30 on) are no part of the day's last candle, as on the chart
                minutes_ = can
                cuts = [(lo - at + a, lo - at + b) for a, b in _nse_breaks((lo + IST_MS) // DAY_MS) if a < at + can * MIN and b > at]
    elif minutes_ == DAY_MIN and hours != "all":
        minutes_ = can = DAY_MIN - 60  # the trading day ends at 17:00 New York, an hour before the next one opens
    rows = [f[t] for t in range(lo, lo + minutes_ * MIN, MIN) if t in f and not (cuts and any(a <= t < b for a, b in cuts))]
    if len(rows) < NEED * can:
        return None
    return rows[0][0], max(r[1] for r in rows), min(r[2] for r in rows), rows[-1][3]


DAY_MIN = 1440
IST_MS = 330 * MIN  # India keeps no daylight saving
INDIA = ("nse", "mcx")
_INDIA_DAY: dict = {}


def _india_day(venue: str) -> tuple[int, int]:
    """(open, close) of a normal NSE / MCX day in ms after midnight IST, from the session catalog (SC-1 R17)."""
    if venue not in _INDIA_DAY:
        from bots.tradegenome_sentinel import session_catalog
        m = session_catalog.market(venue)
        _INDIA_DAY[venue] = tuple((int(m[k][:2]) * 60 + int(m[k][3:5])) * MIN for k in ("open", "close"))
    return _INDIA_DAY[venue]


@lru_cache(maxsize=None)
def _nse_breaks(day: int) -> tuple[tuple[int, int], ...]:
    """Breaks inside a normal NSE day (days since 1970, IST) in ms after midnight, from the calendar the chart's candles use
    (config/sessions.json session_eras: 15:15-15:20 had no reliable index price from 3 Aug to 6 Dec 2026)."""
    return tuple(tuple((x.hour * 60 + x.minute) * MIN for x in b) for b in _nse_calendar().day(date(1970, 1, 1) + timedelta(days=day)).breaks)


def _nse_trades(t: int) -> bool:
    """Is minute t inside the NSE day? The store also holds minutes the brokers send outside it (the pre-open; the closing auction, where
    the index jumped 400 points on 28 Dec 2026): no trade of a rule ends on them. A special session's own hours are left as stored."""
    at = (t + IST_MS) % DAY_MS
    first, last = _india_day("nse")
    return first <= at < last or date(1970, 1, 1) + timedelta(days=(t + IST_MS) // DAY_MS) in _nse_calendar().special


@lru_cache(maxsize=1)
def _nse_calendar():
    from bots.tradegenome_sentinel.data.nse_calendar import NseCalendar
    return NseCalendar({})


def grid(lo: int, hi: int, tf: int, tz: ZoneInfo, hours: str = "all") -> list[int]:
    """Candle starts of a tf-minute grid inside [lo, hi), on the market's own chart grid (owner's test 25 Dec 2026; hours_of):
    NSE / MCX candles are counted from the day's open (09:15, 10:15 ..., as Kite and the NIFTY chart, data/nse_calendar.py),
    crypto ones from 00:00 UTC (as the exchange and the charts); a crypto day is the 18:00 New York trading day (data/daily.py).
    hours 'all': the zone's midnight."""
    step = tf * MIN
    if hours in INDIA:
        first, out = _india_day(hours)[0], []
        day0 = (lo + IST_MS) // DAY_MS * DAY_MS - IST_MS
        while day0 < hi:
            out += [t for t in range(day0 + first, day0 + DAY_MS, step) if t >= lo and t + step <= hi]
            day0 += DAY_MS
        return out
    if hours != "all" and tf == DAY_MIN:
        ny = ZoneInfo("America/New_York")
        d, out = datetime.fromtimestamp(lo / 1000, ny).date(), []
        while (t := int(datetime(d.year, d.month, d.day, 18, tzinfo=ny).timestamp() * 1000)) + step <= hi:
            if t >= lo:
                out.append(t)
            d += timedelta(days=1)
        return out
    if hours != "all":
        return list(range(lo + -lo % step, hi - step + 1, step))
    day0 = int(datetime.fromtimestamp(lo / 1000, tz).replace(hour=0, minute=0, second=0, microsecond=0).timestamp() * 1000)
    t = lo + (-(lo - day0)) % step
    out = []
    while t + step <= hi:
        out.append(t)
        t += step
    return out


def swing_points(bars: list, swing_bars: int) -> tuple[list[int], list[int]]:
    """The Mark Library's swings (marks/structure.swing_points); swing_bars = the whole pattern, 3 = one candle a side."""
    from bots.tradegenome_sentinel.marks import structure
    return structure.swing_points([b[1] for b in bars], [b[2] for b in bars], max(1, (int(swing_bars) - 1) // 2))


def hours_of(ir: dict) -> str:
    """The candle mode the rule's EMAs read (config/marks.json › ema.hours, as the chart): crypto = market hours, plus
    the weekend when the rule trades Sat / Sun; India = its venue ('nse', 'mcx'): session candles, counted from the open."""
    from bots.tradegenome_sentinel.marks import indicators
    from bots.tradegenome_sentinel.strategies import bench
    if market_of(ir) in bench.PRIVATE:
        return "mcx" if market_of(ir).startswith("mcx") else "nse"
    return indicators.ema_hours(ir.get("days"))


def ema_rows(f: dict, keep_from: int, until: int, tf: int, period: int, tz: ZoneInfo,
             hours: str = "all") -> list[tuple[int, tuple, float | None]]:
    """[(candle start, candle, EMA or None)] for tf candles starting in [keep_from, until): the Mark Library EMA
    (marks/indicators, config/marks.json › ema, owner 23 Dec 2026: one EMA for all and everywhere), read back far enough
    for its warm-up (warmup_periods × period candles); None while it has not had that much history. hours: which
    candles count (hours_of: the same candle mode as the chart, so the line is the chart's line)."""
    from bots.tradegenome_sentinel.marks import indicators
    lo = keep_from - indicators.ema_lookback_days(tf, period) * DAY_MS  # the longest (India) day count: data decides the rest
    st = _STORE
    if st is not None and f is st.f and st.first is not None:
        lo = max(lo, st.first - DAY_MS)  # nothing older is held: no empty slots to walk
    bars = [(t, c) for t in grid(lo, until, tf, tz, hours) if (c := candle(f, t, tf, hours)) and candle_kept(f, t, tf, hours)]
    em = indicators.ema_warmed([c[3] for _, c in bars], period)
    return [(t, c, e) for (t, c), e in zip(bars, em) if t >= keep_from]


def rsi_rows(f: dict, keep_from: int, until: int, tf: int, period: int, tz: ZoneInfo,
             hours: str = "all") -> list[tuple[int, tuple, float | None]]:
    """[(candle start, candle, RSI or None)]: the Mark Library RSI (marks/indicators.rsi, config/marks.json › rsi, owner
    24 Dec 2026) on the same candles as the library EMA (hours), read back for its warm-up; None until warm."""
    from bots.tradegenome_sentinel.marks import indicators
    lo = keep_from - indicators.ema_lookback_days(tf, period, mark="rsi") * DAY_MS
    st = _STORE
    if st is not None and f is st.f and st.first is not None:
        lo = max(lo, st.first - DAY_MS)
    bars = [(t, c) for t in grid(lo, until, tf, tz, hours) if (c := candle(f, t, tf, hours)) and candle_kept(f, t, tf, hours)]
    rs = indicators.rsi_warmed([c[3] for _, c in bars], period)
    return [(t, c, r) for (t, c), r in zip(bars, rs) if t >= keep_from]


def lib_rows(f: dict, keep_from: int, until: int, tf: int, tz: ZoneInfo, hours: str, mark: str, n: int,
             calc) -> list[tuple[int, tuple, object]]:
    """[(candle start, candle, value or None)] of any Mark Library indicator (calc(highs, lows, closes, bars) -> one value per
    candle) on the library EMA's candles (hours), read back for warm(mark, n) candles; None until warm."""
    from bots.tradegenome_sentinel.marks import indicators
    lo = keep_from - indicators.ema_lookback_days(tf, n, mark=mark) * DAY_MS
    st = _STORE
    if st is not None and f is st.f and st.first is not None:
        lo = max(lo, st.first - DAY_MS)
    bars = [(t, c) for t in grid(lo, until, tf, tz, hours) if (c := candle(f, t, tf, hours)) and candle_kept(f, t, tf, hours)]
    hs, ls, cs = [float(c[1]) for _, c in bars], [float(c[2]) for _, c in bars], [float(c[3]) for _, c in bars]
    vs = indicators.warmed(calc(hs, ls, cs, bars), mark, n)
    return [(t, c, v) for (t, c), v in zip(bars, vs) if t >= keep_from]


def _lib(block: str, p: dict) -> tuple[str, int, object]:
    """(mark, warm-up period, calc) of a library-indicator check: the one calculator in marks/indicators."""
    from bots.tradegenome_sentinel.marks import indicators as I
    if block in ("macd_level", "macd_cross"):
        f, s_, g = int(p.get("fast", 12)), int(p.get("slow", 26)), int(p.get("signal", 9))
        return "macd", max(f, s_), lambda h, lo, c, b: I.macd(c, f, s_, g)
    if block in ("supertrend_side", "supertrend_flip"):
        n, m = int(p.get("period", 10)), float(p.get("mult", 3))
        return "supertrend", n, lambda h, lo, c, b: I.supertrend(h, lo, c, n, m)
    if block == "adx_level":
        n = int(p.get("period", 14))
        return "adx", n, lambda h, lo, c, b: I.adx(h, lo, c, n)
    if block in ("bands_side", "bands_break"):
        n, k = int(p.get("period", 20)), float(p.get("std", 2))
        return "bands", n, lambda h, lo, c, b: I.bollinger(c, n, k)
    if block == "price_vs_sma":
        n = int(p.get("period", 50))
        return "sma", n, lambda h, lo, c, b: I.sma(c, n)
    if block in TREND_LINE:
        from bots.tradegenome_sentinel.marks import structure
        st = I.settings("trendline")
        kw = {"join": p.get("join", "wick"), "swing": int(p.get("swing", st["swing"])), "touches": int(p.get("touches", st["touches"])),
              "slope": p.get("slope", "both"), "confirm": {"first": 1, "second": 2}.get(p.get("confirm"), int(st["confirm"]))}

        def lines(h, lo, c, b):
            """Per candle: {"dir": the lines' direction, "events": the trend line events at its close, "of": the lines and
            candle times they came from (for the story's drawing)}. Candles without an event share one of three values: a
            test keeps every day's candles, so a value of its own for each cost more memory than the candles."""
            got = structure.trend_lines([(t, *x) for t, x in b], near_atr=st["near_atr"], max_age=st["max_age"],
                                        retest_bars=st["retest_bars"], **kw)
            of = {"lines": got["lines"], "times": [t for t, _ in b], "swing": kw["swing"]}
            quiet = {d: {"dir": d, "events": [], "of": None} for d in (-1, 0, 1)}
            out = [quiet[d] for d in got["direction"]]
            for e in got["events"]:
                if out[e["i"]]["of"] is None:
                    out[e["i"]] = {"dir": got["direction"][e["i"]], "events": [], "of": of}
                out[e["i"]]["events"].append(e)
            return out
        return "trendline", int(st["max_age"]), lines
    if block in STRUCTURE:
        from bots.tradegenome_sentinel.marks import structure
        st = I.settings("market_structure")
        size = int(p.get("swing", st["swing"]))

        def shape(h, lo, c, b):
            """As the trend lines: {"dir": the trend, "events": the structure events at the candle's close, "of": what the
            story draws from}; a candle without an event shares one of three values."""
            got = structure.structure_events([(t, *x) for t, x in b], size, near_atr=st["near_atr"], retest_bars=st["retest_bars"])
            of = {"times": [t for t, _ in b], "swings": got["swings"], "swing": size, "high": h, "low": lo}
            quiet = {d: {"dir": d, "events": [], "of": None} for d in (-1, 0, 1)}
            out = [quiet[d] for d in got["direction"]]
            for e in got["events"]:
                if out[e["i"]]["of"] is None:
                    out[e["i"]] = {"dir": got["direction"][e["i"]], "events": [], "of": of}
                out[e["i"]]["events"].append(e)
            return out
        return "market_structure", int(st["warm_swings"]) * size, shape
    if block in ZONE:
        from bots.tradegenome_sentinel.marks import zones
        kind = p.get("zone", "sr_zone")
        st = I.settings(kind)
        size = int(p.get("swing", st["swing"]))
        kw = {"touches": int(p.get("touches", st["touches"])), "height_atr": float(p.get("height_atr", st["height_atr"]))} if kind == "sr_zone" else {k: st[k] for k in ("touches", "min_width_atr", "height_atr") if k in st}
        kw |= {"move_atr": float(p.get("move_atr", st["move_atr"]))} if kind == "supply_demand" else {"move_atr": st["move_atr"], "part": p.get("part", st["part"])} if kind == "fib" else {}

        def made(h, lo, c, b):
            """As the trend lines: {"dir": at a zone under (1) or over (-1) the market, "events", "of"}."""
            got = zones.zone_events([(t, *x) for t, x in b], kind, size, near_atr=st["near_atr"], max_age=st["max_age"], retest_bars=st["retest_bars"],
                                    min_span=st.get("min_span", 0), **kw)
            of = {"zones": got["zones"], "times": [t for t, _ in b], "closes": c, "swing": size}
            quiet = {d: {"dir": d, "events": [], "of": None} for d in (-1, 0, 1)}
            out = [quiet[d] for d in got["at"]]
            for e in got["events"]:
                if out[e["i"]]["of"] is None:
                    out[e["i"]] = {"dir": got["at"][e["i"]], "events": [], "of": of}
                out[e["i"]]["events"].append(e)
            return out
        return kind, int(st["max_age"]), made
    raise KeyError(block)


TREND_LINE = ("trend_line", "trend_line_side")
STRUCTURE = ("structure", "structure_side")
ZONE = ("zone", "zone_side")
FIRST_WAY = {"trend_line": "break", "structure": "continue", "zone": "bounce"}  # a price action start's way when the rule names none
LIB_CHECKS = ("macd_level", "supertrend_side", "adx_level", "bands_side", "price_vs_sma", "macd_cross", "supertrend_flip", "bands_break",
              *TREND_LINE, *STRUCTURE, *ZONE)
LIB_TF = {"macd_level": "1h", "adx_level": "1h", "macd_cross": "1h", "trend_line_side": "1h", "structure_side": "1h"}


def lib_uses(ir: dict) -> list[tuple[int, int, str]]:
    """(tf minutes, warm-up period, mark) of every library-indicator check the rule reads (MACD, Supertrend, ADX, bands, SMA)."""
    out = []
    for b in list(ir.get("setup") or []) + list(ir.get("only_if") or []) + [x for w in ir.get("ways") or [] for x in w.get("all") or []]:
        if b.get("block") in LIB_CHECKS:
            p = b.get("params") or {}
            mark, n, _ = _lib(b["block"], p)
            out.append((TF_MIN.get(p.get("tf") or LIB_TF.get(b["block"], "15m"), 15), n, mark))
    return out


def rsi_uses(ir: dict) -> list[tuple[int, int]]:
    """(tf minutes, period) of every library RSI the rule reads: RSI steps and RSI-level checks."""
    out = []
    for b in list(ir.get("setup") or []) + list(ir.get("only_if") or []) + [x for w in ir.get("ways") or [] for x in w.get("all") or []]:
        if b.get("block") in ("rsi", "rsi_level"):
            p = b.get("params") or {}
            out.append((TF_MIN.get(p.get("tf") or "1h", 60), int(p.get("period", 14))))
    return out


def ema_uses(ir: dict) -> list[tuple[int, int]]:
    """(tf minutes, period) of every library EMA the rule reads: EMA / EMA-cross steps and the EMA checks."""
    out = []
    for b in list(ir.get("setup") or []) + list(ir.get("only_if") or []) + [x for w in ir.get("ways") or [] for x in w.get("all") or []]:
        p = b.get("params") or {}
        tf = TF_MIN.get(p.get("tf") or ir.get("tf") or "15m", 15)
        if b.get("block") in ("ema", "price_vs_ema") and p.get("period"):
            out.append((tf, int(p["period"])))
        elif b.get("block") in ("ema_pair", "ema_cross", "price_between_emas"):
            out += [(tf, int(p["fast"])), (tf, int(p["slow"]))]
    return out


def atr_uses(ir: dict) -> list[tuple[int, int]]:
    """(tf minutes, period) of every library ATR the rule may read: the ATR check, and ATR(14) on each of the rule's
    timeframes when anything (stop, trail, FVG size, EMA move size) is measured in ATR."""
    import json
    out = []
    blocks = list(ir.get("setup") or []) + list(ir.get("only_if") or []) + [x for w in ir.get("ways") or [] for x in w.get("all") or []]
    for b in blocks:
        p = b.get("params") or {}
        if b.get("block") == "atr_level":
            out.append((TF_MIN.get(p.get("tf") or "15m", 15), int(p.get("period", 14))))
        elif b.get("block") in ("level", "candle_shape"):  # how near counts as a touch
            out.append((TF_MIN.get(p.get("tf") or "15m", 15), 14))
    if "atr" in json.dumps({k: v for k, v in ir.items() if k != "meta"}).replace("atr_level", ""):
        tfs = {TF_MIN.get(ir.get("tf") or "15m", 15)} | {tf for tf, _ in ema_uses(ir) + rsi_uses(ir)}
        tfs |= {TF_MIN[(b.get("params") or {})["tf"]] for b in blocks if (b.get("params") or {}).get("tf") in TF_MIN}
        out += [(tf, 14) for tf in sorted(tfs)]
    return out


def warm_days(ir: dict) -> int:
    """Calendar days of history to load before a test window so the rule's library marks are warm from its first day."""
    from bots.tradegenome_sentinel import marks
    from bots.tradegenome_sentinel.marks import indicators
    from bots.tradegenome_sentinel.strategies import bench
    kind = "india" if market_of(ir) in bench.PRIVATE else "crypto"
    return max([indicators.ema_settings()["min_lookback_days"]] + [indicators.ema_lookback_days(tf, n, kind) for tf, n in ema_uses(ir)]
               + [indicators.ema_lookback_days(tf, n, kind, mark="rsi") for tf, n in rsi_uses(ir)]
               + [indicators.ema_lookback_days(tf, n, kind, mark="atr") for tf, n in atr_uses(ir)]
               + [indicators.ema_lookback_days(tf, n, kind, mark=m) for tf, n, m in lib_uses(ir)]
               + [marks.lookback_days(ir)])  # opens, gaps, earlier levels: paper sees what the backtest sees (28 Dec 2026)


def short_history(st) -> list[dict]:
    """[{tf, period, days, first, last, from_start}]: library EMAs that had too little history on some days (the test says
    so in words). from_start: those days are one run of days at the very start of the data (the warm-up), nothing later."""
    label = {v: k for k, v in TF_MIN.items()}
    out = []
    for k, ds in sorted(getattr(st, "short_ema", {}).items(), key=lambda kv: (len(kv[0]), kv[0])):
        tf, n = k[0], k[1]
        mark = k[2] if len(k) > 2 else "ema"  # ("rsi" keys carry the mark)
        ds = sorted(ds)
        run = [date.fromisoformat(d) for d in ds]
        together = all((b - a).days <= 3 for a, b in zip(run, run[1:]))  # a weekend inside the warm-up still counts as one run
        out.append({"mark": mark, "tf": label.get(tf, f"{tf}m"), "period": n, "days": len(ds), "first": ds[0], "last": ds[-1],
                    "from_start": together and ds[0] <= (getattr(st, "first_day", None) or ds[0])})
    return out


def ema_series(f: dict, until: int, tf: int, period: int, tz: ZoneInfo, hours: str = "all") -> list[tuple[int, float, float]]:
    """[(candle start, close, EMA)] of the last 5 days up to `until`, warm values only (the builder's chart line)."""
    return [(t, c[3], e) for t, c, e in ema_rows(f, until - 5 * DAY_MS, until, tf, period, tz, hours) if e is not None]


def atr_rows(f: dict, keep_from: int, until: int, tf: int, period: int, tz: ZoneInfo,
             hours: str = "all", last_before: bool = False) -> list[tuple[int, tuple, float | None]]:
    """[(candle start, candle, ATR through that candle or None)], last_before: with the last candle before keep_from: the Mark Library Wilder ATR (marks/indicators.atr,
    config/marks.json › atr, owner 24 Dec 2026: Wilder is the one ATR) on the same candles as the library EMA (hours),
    read back for its warm-up; None until warm."""
    from bots.tradegenome_sentinel.marks import indicators
    lo = keep_from - indicators.ema_lookback_days(tf, period, mark="atr") * DAY_MS
    st = _STORE
    if st is not None and f is st.f and st.first is not None:
        lo = max(lo, st.first - DAY_MS)
    bars = [(t, c) for t in grid(lo, until, tf, tz, hours) if (c := candle(f, t, tf, hours)) and candle_kept(f, t, tf, hours)]
    a = indicators.warmed(indicators.atr([c[1] for _, c in bars], [c[2] for _, c in bars], [c[3] for _, c in bars], period),
                          "atr", period)
    rows = [(t, c, v) for (t, c), v in zip(bars, a)]
    first = next((i for i, (t, _, _) in enumerate(rows) if t >= keep_from), len(rows))
    return rows[max(0, first - 1) if last_before else first:]


_ATR_DAYS: dict = {}


def atr(f: dict, until: int, tf: int, tz: ZoneInfo, n: int = 14, hours: str = "all") -> float | None:
    """The library ATR(n) of the tf candles closed by `until` (atr_rows), worked out once per day and reused."""
    import bisect
    b = until // DAY_MS
    k = (id(f), tf, n, str(tz), hours, b)
    hit = _ATR_DAYS.get(k)
    if hit is None or hit[0] is not f:
        # last_before: a Monday's or a holiday's first minutes still read the last trading day's ATR
        rows = atr_rows(f, (b - 1) * DAY_MS, (b + 1) * DAY_MS + tf * MIN, tf, n, tz, hours, last_before=True)
        hit = (f, [t + tf * MIN for t, _, _ in rows], [v for _, _, v in rows])
        if len(_ATR_DAYS) > 32:
            _ATR_DAYS.clear()
        _ATR_DAYS[k] = hit
    i = bisect.bisect_right(hit[1], until) - 1
    return hit[2][i] if i >= 0 else None


# ---- the day's state ---------------------------------------------------------------------------------------------------

class Day:
    def __init__(self, f: dict, d: date, ir: dict):
        self.f, self.d, self.ir = f, d, ir
        self.tz = ZoneInfo(ir["tz"])
        self.hours = hours_of(ir)
        self.expired: int | None = None  # the last minute of an order that never filled
        self.after: int | None = None  # the last exit (or the start a check refused): the next start is a later close
        self.out: dict[str, dict] = {}
        self.dir: int | None = {"long": 1, "short": -1}.get(ir.get("side", "both"))
        self.t: int | None = None  # when the last step was decided
        self.signal = None  # (o, h, l, c) of the last candle-making step
        self.signal_tf = TF_MIN.get(ir.get("tf", "15m"), 15)
        self.live_last: int | None = None  # paper on live data: the newest minute (an order still waiting / a trade still open)
        self.cache: dict = {}  # per-day values shared by the day's trades (run_day passes one dict), e.g. _ema_day
        self.level_at: int | None = None  # when the step now running starts looking: "previous" levels end by then
        self.room: dict | None = None  # room-1: what the room check measured at the fill (room_check)
        self.refined: dict | None = None  # mtf-entry-1: the entry timeframe's confirming candle (refine_entry)

    def level(self, base: str) -> dict | None:
        """A global level (config/levels.json, lvl:...) as seen by the step now running: {high, low, mid, range}."""
        from bots.tradegenome_sentinel.strategies import levels
        at = self.level_at or self.t or self.day_start()
        k = ("lvl", base, self.ir["tz"], at)
        if k not in self.cache:
            self.cache[k] = levels.value(base, self.f, market_of(self.ir), self.ir["tz"], at)
        return self.cache[k]

    def trading_day(self) -> tuple[int, int] | None:
        """The market's trading day that ENDS on rule day d (CME day 18:00 New York the evening before → 17:00; NSE /
        MCX day), from config/levels.json day_window + the session catalog."""
        k = ("tday", self.d, self.ir["tz"], market_of(self.ir))
        if k not in self.cache:
            from bots.tradegenome_sentinel import session_catalog
            from bots.tradegenome_sentinel.marks import clock
            wid, z = clock.day_window(market_of(self.ir)), ZoneInfo(self.ir["tz"])
            self.cache[k] = next((r for dd in (-1, 0) if (r := session_catalog.resolve(wid, self.d + timedelta(days=dd), self.ir["tz"]))
                                  and datetime.fromtimestamp((r[1] - 1) / 1000, z).date() == self.d), None)
        return self.cache[k]

    def day_start(self) -> int:
        """When this rule day begins: its trading day's start (the evening before for the CME day), else 00:00."""
        td = self.trading_day()
        return td[0] if td else self.at("00:00")

    def session(self, sid: str, minutes: int | None = None, first: bool = True) -> tuple[int, int] | None:
        """(start, end) ms of named session sid for this rule day (owner 19 Dec 2026, 5 videos):
        - the first step: the first instance that STARTS inside the market's trading day ending on d (so Monday's Asian
          session is Sunday 19:00 New York, inside the CME day of Monday; a Friday evening has none);
        - a step after an earlier one: the next instance still open when that step was decided ("Asian range, then
          London" = the London that opens as Asia ends, not the morning before)."""
        from bots.tradegenome_sentinel import session_catalog
        tz = self.ir["tz"]
        after = None if first else self.t
        td = self.trading_day() if after is None else None
        if after is None and td is None:
            return None  # not a trading day of this market (a weekend)
        lo = td[0] if td else self.at("00:00")
        for k in (-1, 0, 1, 2, 3):
            r = session_catalog.resolve(sid, self.d + timedelta(days=k), tz, minutes)
            if r is None:
                continue
            if after is not None:
                if r[1] > after:
                    return r
            elif r[0] >= lo and (td is None or r[0] < td[1]):
                return r
        return None

    def at(self, hhmm: str) -> int:
        h, m = (int(x) for x in hhmm.split(":"))
        return int(datetime(self.d.year, self.d.month, self.d.day, h, m, tzinfo=self.tz).timestamp() * 1000)

    def next_at(self, hhmm: str, after: int) -> int:
        """That clock time on the rule's day, or when it is not after `after` on the next day (India: the next weekday, so
        a Friday's trade closes on Monday, not at Friday's last price)."""
        from bots.tradegenome_sentinel.strategies import bench
        h, m = (int(x) for x in hhmm.split(":"))
        d = self.d
        t = self.at(hhmm)
        while t <= after or (d != self.d and d.weekday() > 4 and market_of(self.ir) in bench.PRIVATE):
            d += timedelta(days=1)
            t = int(datetime(d.year, d.month, d.day, h, m, tzinfo=self.tz).timestamp() * 1000)
        return t

    def window(self, s: dict, tf: int) -> tuple[int, int]:
        if s.get("window", {}).get("session"):  # a named session of the catalog (SC-1 R17), DST right
            w = s["window"]
            r = self.session(w["session"], w.get("minutes"), first=s.get("id") == (self.ir.get("setup") or [{}])[0].get("id"))
            if r is not None and w.get("part") == "after":  # from the session's end to the end of the trading day (owner 25 Dec 2026)
                return r[1], max(r[1], self.trading_day()[1])
            return r if r is not None else (self.at("00:00"), self.at("00:00"))  # no such session: an empty window
        if s.get("window"):
            return self.at(s["window"]["from"]), self.at(s["window"]["to"])
        if s.get("within_bars") and self.t is not None:
            return self.t, self.t + int(s["within_bars"]) * tf * MIN
        raise NeedsPerson(f"step {s['id']}: no window and no within_bars")

    def ref(self, name: str, sg: int | None = None) -> float | None:
        sid, _, field = name.partition(".")
        o = self.level(sid) if sid.startswith("lvl:") else self.out.get(sid)
        if o is None:
            return None
        sg = sg if sg is not None else self.dir
        if not field:
            return None
        if field in ("far", "near"):
            if not sg or "high" not in o:
                return None
            far = o["high"] if sg == 1 else o["low"]
            near = o["low"] if sg == 1 else o["high"]
            return far if field == "far" else near
        v = o.get(field)
        return v if isinstance(v, (int, float)) else None

    def set_dir(self, s: dict, sg: int) -> bool:
        if self.ir.get("direction_from") == s["id"] or self.dir is None:
            if self.ir.get("side", "both") != "both" and {"long": 1, "short": -1}[self.ir["side"]] != sg:
                return False
            self.dir = sg
            return True
        return self.dir == sg


# ---- setup blocks ------------------------------------------------------------------------------------------------------

def _tf(s: dict, default: str = "15m") -> int:
    return TF_MIN[(s.get("params") or {}).get("tf", default)]


def b_box(D: Day, s: dict) -> bool:
    tf = _tf(s)
    lo, hi = D.window(s, tf)
    bars = [candle(D.f, t, tf, D.hours) for t in grid(lo, hi, tf, D.tz, D.hours)]
    if not bars or any(b is None for b in bars):
        return False
    h, l_ = max(b[1] for b in bars), min(b[2] for b in bars)
    D.out[s["id"]] = {"high": h, "low": l_, "range": h - l_}
    D.t = hi
    return True


def b_marks(D: Day, s: dict) -> bool:
    """Mark levels (SB-4, owner 18 Dec 2026 "it must mark Globex and Tokyo IB"): today's named sessions (session:<id>,
    config/sessions.json; ready once that session has ended) and earlier levels (lvl:..., config/levels.json; ready
    when this step starts). A later sweep / break of this step watches every ready level."""
    from bots.tradegenome_sentinel import session_catalog
    from bots.tradegenome_sentinel.strategies import levels
    start = D.level_at or D.t or _next_window_start(D, s) or D.day_start()
    got = []
    for it in (s.get("params") or {}).get("items") or []:
        if it.startswith("session:"):
            k = ("mark", it, D.d, D.ir["tz"])
            if k not in D.cache:
                r = D.session(it[8:], first=True)  # "today's" session = of the rule's trading day
                x = levels._extremes(D.f, *r) if r else None
                ok = x and x[2] >= levels.registry()["min_share"] * (r[1] - r[0]) / MIN
                D.cache[k] = {"item": it, "name": _session_name(it[8:]), "high": x[0], "low": x[1], "range": x[0] - x[1],
                              "mid": (x[0] + x[1]) / 2, "start_ms": r[0], "from_ms": r[1]} if ok else None
            m = D.cache[k]
        elif it.startswith("range:"):  # a clock range of the rule's trading day, like a session (time-range-1, 28 Dec 2026)
            from bots.tradegenome_sentinel.marks import clock
            v = clock.time_range(it[6:], D.f, D.ir["tz"], start, day_start=D.day_start())
            m = {"item": it, **v} if v else None
        elif it.startswith("lvl:"):
            v = D.level(it)
            m = {"item": it, "name": levels.words(it).removeprefix("the "), **v, "start_ms": None, "from_ms": start} if v else None
        else:  # every other mark comes from the Mark Library (THUMB RULE SC-1 R18): open:<period>, round:<step>, ...
            from bots.tradegenome_sentinel import marks
            k = ("mark", it, D.ir["tz"], start)
            if k not in D.cache:
                D.cache[k] = marks.value(it, D.f, market_of(D.ir), D.ir["tz"], start)
            m = {"item": it, **D.cache[k]} if D.cache[k] else None
        if m:
            got.append(m)
    if not got:
        return False
    D.out[s["id"]] = {"marks": got}
    first = min(m["from_ms"] for m in got)
    D.t = first if D.t is None else max(D.t, first)
    return True


def _next_window_start(D: Day, s: dict) -> int | None:
    """A marks step with no window of its own is read when the next step starts watching (today's open is not known at
    the very start of the trading day, 19 Dec rule-day change)."""
    steps = D.ir.get("setup") or []
    nxt = next((steps[i + 1] for i, x in enumerate(steps[:-1]) if x is s), None)
    if not nxt or not nxt.get("window"):
        return None
    try:
        return D.window(nxt, 1)[0]
    except NeedsPerson:
        return None


def b_trend(D: Day, s: dict) -> bool:
    p = s.get("params") or {}
    tf = _tf(s)
    lo, hi = D.window(s, tf)
    bars = [candle(D.f, t, tf, D.hours) for t in grid(lo, hi, tf, D.tz, D.hours)]
    if len(bars) < 3 or any(b is None for b in bars):
        return False
    sh, sl = swing_points(bars, int(p.get("swing_bars", 3)))
    if len(sh) < 2 or len(sl) < 2:
        return False
    cc = p.get("close_confirms", True)
    hs, ls = [bars[i][1] for i in sh], [bars[i][2] for i in sl]
    up = hs[-1] > hs[-2] and ls[-1] > ls[-2] and (not cc or bars[-1][3] > bars[0][0])
    down = hs[-1] < hs[-2] and ls[-1] < ls[-2] and (not cc or bars[-1][3] < bars[0][0])
    if up == down:
        return False
    sg = 1 if up else -1
    h, l_ = max(b[1] for b in bars), min(b[2] for b in bars)
    D.out[s["id"]] = {"direction": sg, "high": h, "low": l_, "range": h - l_}
    D.t = hi
    return D.set_dir(s, sg)


def b_pullback(D: Day, s: dict) -> bool:
    p = s.get("params") or {}
    ref = D.out.get(p["of"])
    sg = (ref or {}).get("direction") or D.dir
    if not ref or not sg or "range" not in ref:
        return False
    lo, hi = D.window(s, TF_MIN.get(D.ir.get("tf", "15m"), 15))
    pb = candle(D.f, lo, (hi - lo) // MIN)  # one aggregate of the window (vocabulary: window block)
    rng = ref["range"]
    if pb is None or rng <= 0:
        return False
    pct, nne = float(p["min_pct"]) / 100, p.get("no_new_extreme", True)
    if sg == -1 and (pb[1] - ref["low"] < pct * rng or (nne and pb[2] < ref["low"])):
        return False
    if sg == 1 and (ref["high"] - pb[2] < pct * rng or (nne and pb[1] > ref["high"])):
        return False
    D.out[s["id"]] = {"high": pb[1], "low": pb[2]}
    D.t = hi
    return True


def _pattern(kind: str, c, prev, sg: int) -> bool:
    """The Mark Library's candle shape (marks/candles.shape)."""
    from bots.tradegenome_sentinel.marks import candles
    if kind not in candles.SHAPES:
        raise NeedsPerson(f"candle pattern {kind!r}")
    return candles.shape(kind, c, prev, sg)


def b_candle(D: Day, s: dict) -> bool:
    p = s.get("params") or {}
    sg = D.dir
    if not sg:
        return False
    tfs = sorted((TF_MIN[x] for x in p["tfs"]))
    small, big = tfs[0], tfs[-1]
    lo, hi = D.window(s, big)
    lo = max(lo, D.t or 0) if not s.get("window") else lo
    for t in grid(lo, hi, big, D.tz, D.hours):
        end = t + big * MIN
        cs = candle(D.f, end - small * MIN, small)
        prev = candle(D.f, end - 2 * small * MIN, small)
        if not cs or not _pattern(p.get("pattern", "close_with_direction"), cs, prev, sg):
            continue
        if p.get("together", True) and any((c := candle(D.f, end - m * MIN, m)) is None or (c[3] - c[0]) * sg <= 0 for m in tfs[1:]):
            continue
        D.out[s["id"]] = {"candle": cs}
        D.signal, D.signal_tf, D.t = cs, small, end
        return True
    return False


def _events(D: Day, s: dict, tf: int):
    lo, hi = D.window(s, tf)
    if D.t is not None:  # a SEQUENCE: never before the step before it was decided (semantics 2)
        lo = max(lo, D.t) if s.get("window") else D.t
    for t in grid(lo, hi, tf, D.tz, D.hours):
        c = candle(D.f, t, tf, D.hours)
        if c:
            yield t, c


def _hl_ref(D: Day, name: str, t: int | None = None, c=None) -> list[tuple[int, float, dict | None]]:
    """(direction it gives, level, the marked level or None) triples: a step id = both its high (up = long) and low
    (down = short). A "Mark levels" step gives every marked level that is ready by candle t (SB-4, owner 18 Dec 2026)."""
    sid, _, field = name.partition(".")
    o = (D.level(sid) if sid.startswith("lvl:") else D.out.get(sid)) or {}
    each = [m for m in o["marks"] if t is None or m["from_ms"] <= t] if "marks" in o else [dict(o, _plain=True)]
    out = []
    for m in each:
        if "grid" in m:  # round numbers: the grid levels around this candle's open (Mark Library)
            if c is not None:
                from bots.tradegenome_sentinel import marks
                out += [(sg, g["high"] if sg == 1 else g["low"], g) for sg, g in marks.grid_marks(m, c[0])
                        if field in ("", "far", "near", "mid", "range") or (field == "high") == (sg == 1)]
            continue
        if "high" not in m:
            continue
        mk = None if m.get("_plain") else m
        if field == "high":
            out.append((1, m["high"], mk))
        elif field == "low":
            out.append((-1, m["low"], mk))
        else:
            out += [(1, m["high"], mk), (-1, m["low"], mk)]
    return out


def _used(D: Day, name: str, m: dict | None) -> None:
    """The marked level an event step used: the marks step's .high/.low/.far/.near/.range/.mid now mean that level."""
    if m is not None:
        sid = name.partition(".")[0]
        D.out[sid].update(high=m["high"], low=m["low"], range=m["range"], mid=m["mid"], used=m["name"])


def b_break(D: Day, s: dict) -> bool:
    p = s.get("params") or {}
    tf = _tf(s)
    for t, c in _events(D, s, tf):
        for sg, lvl, m in _hl_ref(D, p["level"], t, c):
            past = (c[3] if p.get("by", "close") == "close" else (c[1] if sg == 1 else c[2]))
            if (past - lvl) * sg > 0 and D.set_dir(s, sg):
                D.out[s["id"]] = {"direction": sg, "candle": c, **({"level_name": m["name"]} if m else {})}
                _used(D, p["level"], m)
                D.signal, D.signal_tf, D.t = c, tf, t + tf * MIN
                return True
    return False


def b_sweep(D: Day, s: dict) -> bool:
    p = s.get("params") or {}
    tf = _tf(s)
    for t, c in _events(D, s, tf):
        for side, lvl, m in _hl_ref(D, p["level"], t, c):
            if side == 1 and c[1] > lvl and c[3] < lvl and D.set_dir(s, -1):
                D.out[s["id"]] = {"direction": -1, "candle": c, "extreme": c[1]}
            elif side == -1 and c[2] < lvl and c[3] > lvl and D.set_dir(s, 1):
                D.out[s["id"]] = {"direction": 1, "candle": c, "extreme": c[2]}
            else:
                continue
            if m:
                D.out[s["id"]]["level_name"] = m["name"]
            _used(D, p["level"], m)
            D.signal, D.signal_tf, D.t = c, tf, t + tf * MIN
            return True
    return False


def b_structure_shift(D: Day, s: dict) -> bool:
    p = s.get("params") or {}
    tf, sb = _tf(s), int(p.get("swing_bars", 3))
    lo, hi = D.window(s, tf)
    start = D.t if (D.t is not None and not s.get("window")) else lo
    hist = [(t, c) for t in grid(start - 30 * tf * MIN, hi, tf, D.tz, D.hours) if (c := candle(D.f, t, tf, D.hours))]
    for j, (t, c) in enumerate(hist):
        if t < start:
            continue
        bars = [x[1] for x in hist[:j]]
        sh, sl = swing_points(bars, sb)
        for sg in ((D.dir,) if p.get("against", "prior_move") == "prior_move" and D.dir else (1, -1)):
            ref = [bars[i][1] for i in sh] if sg == 1 else [bars[i][2] for i in sl]
            if ref and (c[3] - ref[-1]) * sg > 0 and D.set_dir(s, sg):
                opp = [bars[i][2] for i in sl] if sg == 1 else [bars[i][1] for i in sh]
                D.out[s["id"]] = {"direction": sg, "candle": c, "swing": opp[-1] if opp else None}
                D.signal, D.signal_tf, D.t = c, tf, t + tf * MIN
                return True
    return False


def b_fvg(D: Day, s: dict) -> bool:
    p = s.get("params") or {}
    tf = _tf(s, "5m")
    sg = D.dir
    if not sg:
        return False
    lo, hi = D.window(s, tf)
    start = D.t if (D.t is not None and not s.get("window")) else lo
    cs = [(t, c) for t in grid(start - 2 * tf * MIN, hi, tf, D.tz, D.hours) if (c := candle(D.f, t, tf, D.hours))]
    for i in range(2, len(cs)):
        (t1, c1), (t3, c3) = cs[i - 2], cs[i]
        if t3 < start or t3 - t1 != 2 * tf * MIN:
            continue
        top, bot = (c3[2], c1[1]) if sg == 1 else (c1[2], c3[1])
        if top <= bot:
            continue
        if float(p.get("min_atr", 0)) > 0:
            a = atr(D.f, t3, tf, D.tz, int(p.get("atr_period", 14)), D.hours)
            if a is None or top - bot < float(p["min_atr"]) * a:
                continue
        D.out[s["id"]] = {"direction": sg, "candle": c3, "top": top, "bottom": bot, "mid": (top + bot) / 2}
        D.signal, D.signal_tf, D.t = c3, tf, t3 + tf * MIN
        return True
    return False


def b_candle_pair(D: Day, s: dict) -> bool:
    """Two candles side by side, one red and one green (the 'traffic light'): their high and low. colours: either,
    red_then_green, green_then_red; skip_first: candles from the window start not used. Doji (open = close) never count."""
    p = s.get("params") or {}
    tf = TF_MIN[p.get("tf", "1m")]
    lo, hi = D.window(s, tf)
    starts = grid(lo, hi, tf, D.tz, D.hours)[int(p.get("skip_first", 1)):] if s.get("window") else grid(lo, hi, tf, D.tz, D.hours)
    if D.t is not None:  # a SEQUENCE: both candles after the step before (or the last exit)
        starts = [t for t in starts if t >= D.t]
    want = p.get("colours", "either")
    prev = None
    for t in starts:
        c = candle(D.f, t, tf, D.hours)
        if c is None:
            prev = None
            continue
        if prev is not None:
            a, b = prev[1], c
            ca, cb = (a[3] > a[0]) - (a[3] < a[0]), (b[3] > b[0]) - (b[3] < b[0])
            ok = ca * cb == -1 and (want == "either" or (want == "red_then_green" and ca == -1) or (want == "green_then_red" and ca == 1))
            if ok:
                h, l_ = max(a[1], b[1]), min(a[2], b[2])
                D.out[s["id"]] = {"high": h, "low": l_, "range": h - l_, "candle": b}
                D.signal, D.signal_tf, D.t = b, tf, t + tf * MIN
                return True
        prev = (t, c)
    return False


def _ema_day(D: Day, tf: int, period: int) -> tuple[list, dict]:
    """The tf candles from 5 days before the day to 2 days after, with the library EMA (None until warm; ema_rows), made
    once per day and shared by the day's rules."""
    hours = D.hours
    k = (tf, period, hours)
    if k not in D.cache:
        day0 = D.at("00:00")
        rows = ema_rows(D.f, day0 - (5 if tf < 240 else 12) * DAY_MS, day0 + 2 * DAY_MS, tf, period, D.tz, hours)
        D.cache[k] = (rows, {t: i for i, (t, _, _) in enumerate(rows)})
        if rows and _STORE is not None and any(e is None for t, _, e in rows if day0 <= t < day0 + DAY_MS):
            _STORE.short_ema.setdefault((tf, period), set()).add(D.d.isoformat())  # the days with too little history
    return D.cache[k]


def _ema_atr(D: Day, tf: int, period: int, j: int, n: int = 14) -> float | None:
    """The library ATR(n) of the closed candles before row j (atr(), on the rule's candle hours)."""
    rows = D.cache[(tf, period, D.hours)][0]
    return atr(D.f, rows[j][0], tf, D.tz, n, D.hours)


def _side(c, e: float | None) -> int:
    return 0 if e is None else (c[3] > e) - (c[3] < e)


def _ema_filters(D: Day, p: dict, tf: int, period: int, t1: int, sg: int) -> bool:
    """The optional EMA settings: patterns (the candle's shape), min_away_atr (a move in one go before the pullback),
    cross_bars + max_crosses (no zigzag)."""
    if not (p.get("patterns") or p.get("min_away_atr") or p.get("cross_bars")):
        return True
    rows, idx = _ema_day(D, tf, period)
    j = idx.get(t1)
    if j is None or j < 1:
        return False
    c, prev = rows[j][1], rows[j - 1][1]
    if p.get("patterns") and not any(_pattern(k, c, prev, sg) for k in p["patterns"]):
        return False
    if p.get("cross_bars"):
        sides = [x for x in (_side(r[1], r[2]) for r in rows[max(0, j - int(p["cross_bars"])):j + 1]) if x]
        if sum(a != b for a, b in zip(sides, sides[1:])) > int(p.get("max_crosses", 1)):
            return False
    if p.get("min_away_atr"):
        k = j - 1
        while k >= 0 and _side(rows[k][1], rows[k][2]) == sg:
            k -= 1
        run = rows[k + 1:j]
        a = _ema_atr(D, tf, period, j)
        if k < 0 or not run or not a:
            return False
        far = max((r[1][1] - r[2]) if sg == 1 else (r[2] - r[1][2]) for r in run)
        if far < float(p["min_away_atr"]) * a:
            return False
    return True


def _ema_touch(D: Day, s: dict, p: dict, tf: int, period: int) -> bool:
    """touch_with_direction (16 Dec 2026): the first candle in the window (or after the step before) whose range reaches
    the EMA and that closes on one side of it; that side is the direction."""
    rows, idx = _ema_day(D, tf, period)
    checks, own = _closes(D, s, tf)  # no window: the candle that ended when the step before was decided, as the other conditions
    for at_ in checks:
        j = _closing_row(D, rows, at_, tf, own) if own else idx.get(at_ - tf * MIN)
        if j is None or rows[j][2] is None:
            continue
        t = rows[j][0]
        c, e = rows[j][1], rows[j][2]
        rel = _side(c, e)
        if not rel or not c[2] <= e <= c[1]:
            continue
        if D.dir is not None and D.ir.get("direction_from") != s["id"] and rel != D.dir:
            continue
        if not _ema_filters(D, p, tf, period, t, rel) or not D.set_dir(s, rel):
            continue
        D.out[s["id"]] = {"direction": rel, "candle": c}
        D.signal, D.signal_tf, D.t = c, tf, at_
        return True
    return False


def _closes(D: Day, s: dict, tf: int) -> tuple[list[int], bool]:
    """(the moments a library start looks at, whether each belongs to one candle): every candle close of the step's window,
    or the moment the step before ended on. A rule's first step after an exit (or a start a check refused) looks at every
    later close; a later step only at candles that began after the step before. Two closes fall outside the window's own
    candles and are read all the same (owner's test 25 Dec 2026): one from the evening before that closes inside a
    whole-day window (00:00), and, at the window's start, on daily candles and India's 4H, the last candle before the open: it closes when the market does, so the trade starts at the
    next open."""
    if not (s.get("window") or s.get("within_bars")):
        return ([D.t] if D.t else []), False
    lo, hi = D.window(s, tf)
    begin = lo
    if D.t is not None and D.t != D.after:
        begin = max(lo, D.t) if s.get("window") else D.t
    elif D.t is not None and not s.get("window"):
        begin = D.t
    whole = s.get("window") and begin == lo == D.at("00:00") and D.hours not in INDIA
    out = [t + tf * MIN for t in grid(begin - (tf * MIN if whole else 0), hi, tf, D.tz, D.hours)] if tf < DAY_MIN else []
    if s.get("window") and begin == lo:
        first = max(lo, D.at("00:00") + _india_day(D.hours)[0]) if D.hours in INDIA else lo
        if tf == DAY_MIN or (D.hours in INDIA and tf >= 240 and first == D.at("00:00") + _india_day(D.hours)[0]):
            out = [first] + [t for t in out if t > first]
    return [t for t in out if D.after is None or t > D.after], True


def _closing_row(D: Day, rows: list, at: int, tf: int, own: bool) -> int | None:
    """The row of the candle that closed at `at`; own False: the newest one closed by then. A missing candle is no candle: an
    older one's event is not told twice. The daily (India: 4H) candle read at the open is the last trading day's, once."""
    j = _closed_row(rows, None, at, tf)
    if j is None or not own or rows[j][0] == at - tf * MIN:
        return j
    if tf < DAY_MIN and not (D.hours in INDIA and tf >= 240 and at == D.at("00:00") + _india_day(D.hours)[0]):
        return None
    days = {DAYS[x] for x in D.ir["days"]}
    for k in range(1, 11):  # the last rule day with trading at this time: what it could read is not new today
        t = at - k * DAY_MS
        if datetime.fromtimestamp(t / 1000, D.tz).weekday() in days and any(x in D.f for x in range(t, t + 60 * MIN, MIN)):
            return j if (_closed_row(rows, None, t, tf) or 0) < j else None
    return j


def b_ema(D: Day, s: dict) -> bool:
    p = s.get("params") or {}
    tf, period, cond = _tf(s), int(p["period"]), p["condition"]
    if cond == "touch_with_direction":
        return _ema_touch(D, s, p, tf, period)
    checks, own = _closes(D, s, tf)
    rows, idx = _ema_day(D, tf, period)
    for at_ in checks:
        j = _closing_row(D, rows, at_, tf, own)
        if j is None or j < 1 or rows[j - 1][2] is None:
            continue
        (_, b0, e0), (t1, b1, e1) = rows[j - 1], rows[j]
        rel = _side(b1, e1)
        crossed = rel != _side(b0, e0)
        if not rel:
            continue
        want = {"above": 1, "below": -1, "cross_up": 1, "cross_down": -1}.get(cond, D.dir)
        if cond.startswith("cross") and not crossed:
            continue
        if want is None and D.ir.get("direction_from") == s["id"]:
            want = rel  # nothing decided yet and this step is the rule's direction: its own cross (or side) decides, as rsi
        if want is None:
            if cond in ("with_direction", "cross_with_direction"):
                continue
        if rel != want:
            continue
        c = candle(D.f, t1, tf, D.hours)
        if not _ema_filters(D, p, tf, period, t1, rel):
            continue
        if cond.startswith("cross") or cond in ("above", "below"):
            if not D.set_dir(s, rel) and cond not in ("above", "below"):
                continue
        D.out[s["id"]] = {"direction": rel, "candle": c}
        if own:
            D.signal, D.signal_tf, D.t = c, tf, at_
        return True
    return False


def b_ema_cross(D: Day, s: dict) -> bool:
    """EMA crosses EMA (owner 23 Dec 2026, several EMAs): on the step's candles the fast library EMA crosses the slow one;
    the side it ends on is the direction (up = buy). Checked like the EMA step: each candle close of its window, or the
    close the step before ended on."""
    p = s.get("params") or {}
    tf, cond = _tf(s), p["condition"]
    checks, own = _closes(D, s, tf)
    (fr, fi), (sr, si) = _ema_day(D, tf, int(p["fast"])), _ema_day(D, tf, int(p["slow"]))
    for at_ in checks:
        j = _closing_row(D, fr, at_, tf, own)
        if j is None or j < 1 or fr[j - 1][0] not in si or fr[j][0] not in si:
            continue
        f0, f1, s0, s1 = fr[j - 1][2], fr[j][2], sr[si[fr[j - 1][0]]][2], sr[si[fr[j][0]]][2]
        if None in (f0, f1, s0, s1):
            continue
        rel = (f1 > s1) - (f1 < s1)
        if not rel or rel == (f0 > s0) - (f0 < s0):
            continue
        want = {"cross_up": 1, "cross_down": -1}.get(cond, D.dir)
        if want is None and D.ir.get("direction_from") == s["id"]:
            want = rel
        if want is None or rel != want or not D.set_dir(s, rel):
            continue
        t1 = fr[j][0]
        c = candle(D.f, t1, tf, D.hours)
        D.out[s["id"]] = {"direction": rel, "candle": c}
        if own:
            D.signal, D.signal_tf, D.t = c, tf, at_
        return True
    return False


def b_at_time(D: Day, s: dict) -> bool:
    """A clock moment each rule day (multi-leg plan, owner 20 Dec 2026: "sell the straddle at 09:20"): after_min minutes
    into the step's window (a catalog session, SC-1 R17). The signal candle = the tf minutes up to then; too few of them (09:20
    on 15M candles, five minutes after the open): the minute closing then; none (09:15, the open itself): the opening price
    of the minute that starts then. The step keeps its own tf either way, so an ATR stop is on the rule's candles, never on
    1M ones (owner's test 25 Dec 2026). No direction: the rule's side, or legs that do not follow the signal."""
    tf = _tf(s, "5m")
    lo, hi = D.window(s, tf)
    t = lo + int((s.get("params") or {}).get("after_min", 0)) * MIN
    if not (t == lo or lo <= t < hi) or (D.t is not None and t < D.t):
        return False
    if D.live_last is not None and t > D.live_last + MIN:
        return False  # still ahead: most of its candle is there already, but the moment has not come
    c = candle(D.f, t - tf * MIN, tf) or candle(D.f, t - MIN, 1) or ((D.f[t][0],) * 4 if t in D.f else None)
    if c is None:
        return False
    D.out[s["id"]] = {"high": c[1], "low": c[2], "range": c[1] - c[2]}
    D.signal, D.signal_tf, D.t = c, tf, t
    return True


def _rsi_day(D: Day, tf: int, period: int) -> tuple[list, dict]:
    """The tf candles from 5 days before the day to 2 days after with the library RSI (rsi_rows: warm-up and candle hours
    from config/marks.json › rsi), made once per day and shared by the day's rules."""
    hours = D.hours
    k = ("rsi", tf, period, hours)
    if k not in D.cache:
        day0 = D.at("00:00")
        rows = rsi_rows(D.f, day0 - (5 if tf < 240 else 12) * DAY_MS, day0 + 2 * DAY_MS, tf, period, D.tz, hours)
        D.cache[k] = (rows, {t: i for i, (t, _, _) in enumerate(rows)})
        if rows and _STORE is not None and any(r is None for t, _, r in rows if day0 <= t < day0 + DAY_MS):
            _STORE.short_ema.setdefault((tf, period, "rsi"), set()).add(D.d.isoformat())  # the days with too little history
    return D.cache[k]


def b_rsi(D: Day, s: dict) -> bool:
    """RSI step (Step 3 plan, owner 21 Dec 2026): the tf close's Wilder RSI above / below / crossing a level; with the
    direction, buys use the level and sells 100 minus it."""
    p = s.get("params") or {}
    tf, period, cond, lvl = _tf(s, "1h"), int(p.get("period", 14)), p["condition"], float(p["level"])
    rows, idx = _rsi_day(D, tf, period)
    checks, own = _closes(D, s, tf)
    for at_ in checks:
        j = _closing_row(D, rows, at_, tf, own) if own else idx.get(at_ - tf * MIN)
        if j is None or j < 1 or rows[j][2] is None or rows[j - 1][2] is None:
            continue
        r0, r1 = rows[j - 1][2], rows[j][2]
        hits = []
        if cond in ("above", "cross_up"):
            hits = [1] if (r1 > lvl and (cond == "above" or r0 <= lvl)) else []
        elif cond in ("below", "cross_down"):
            hits = [-1] if (r1 < lvl and (cond == "below" or r0 >= lvl)) else []
        else:
            cross = cond == "cross_with_direction"
            up, dn = lvl, 100 - lvl
            if r1 > up and (not cross or r0 <= up):
                hits.append(1)
            if r1 < dn and (not cross or r0 >= dn):
                hits.append(-1)
            if D.dir is not None and D.ir.get("direction_from") != s["id"]:
                hits = [h for h in hits if h == D.dir]
        for rel in hits:
            if not D.set_dir(s, rel) and cond not in ("above", "below"):
                continue
            c = rows[j][1]
            D.out[s["id"]] = {"direction": rel, "candle": c}
            if own:  # its own candle (else: checked on the step before's)
                D.signal, D.signal_tf, D.t = c, tf, at_
            return True
    return False


def _lib_state(block: str, c, v) -> int:
    """+1 / -1 / 0: which side a library start's line is on at one candle (MACD over its signal, Supertrend up, a close
    above the upper / below the lower band)."""
    if v is None:
        return 0
    if block == "macd_cross":
        return (v[0] > v[1]) - (v[0] < v[1])
    if block == "supertrend_flip":
        return int(v[1])
    x = float(c[3])
    return 1 if x > v[2] else (-1 if x < v[0] else 0)


def _formed_in(D: Day, p: dict, of: dict, e: dict, tf: int) -> bool:
    """A zone start limited to zones made inside a session of this trading day (formed_in: ["session:<id>"])."""
    from bots.tradegenome_sentinel.marks import zones
    item = (p.get("formed_in") or [""])[0]
    r = D.session(item[8:], first=True) if item.startswith("session:") else None
    return r is not None and zones.formed_within(of["zones"][e["zone"]], of["times"], tf * MIN, r[0], r[1])


def b_lib_start(D: Day, s: dict) -> bool:
    """Library starts (owner 24 Dec 2026): the MACD line crosses its signal, Supertrend flips, a candle closes outside a
    Bollinger band. The side the line moves to is the direction (bands with fade: the other way). cross_up / cross_down:
    one side only; above / below: the first close on that side (no move needed). Checked like the EMA steps.
    trend_line (owner 24 Dec 2026): the chosen trend line event (break, retest, bounce) at that candle's close; its side is
    the direction, `line` = the line's price there, `swing` = the far end of the move, both for a stop.
    structure (owner 24 Dec 2026, ST-2): the same with the market structure events; `line` = the broken high or low.
    zone (owner 24 Dec 2026, ZN-2): the same with the zone events; `line` = the zone's far edge."""
    p = s.get("params") or {}
    blk, cond = s["block"], p.get("condition", "cross_with_direction")
    tf = TF_MIN[p.get("tf") or LIB_TF.get(blk, "15m")]
    checks, own = _closes(D, s, tf)
    rows = _lib_day(D, blk, p, tf)
    for at_ in checks:
        j = _closing_row(D, rows, at_, tf, own)
        if j is None or j < 1 or rows[j][2] is None or rows[j - 1][2] is None:
            continue
        if blk in FIRST_WAY:
            for e in rows[j][2]["events"]:
                if e["kind"] != p.get("what", FIRST_WAY[blk]) or (D.dir is not None and D.ir.get("direction_from") != s["id"] and e["side"] != D.dir):
                    continue
                if blk == "zone" and p.get("formed_in") and not _formed_in(D, p, rows[j][2]["of"], e, tf):
                    continue
                if not D.set_dir(s, e["side"]):
                    continue
                D.out[s["id"]] = {"direction": e["side"], "candle": rows[j][1], "line": e["price"], "swing": e["swing"], "event": (e, rows[j][2]["of"])}
                if blk == "zone" and (move := rows[j][2]["of"]["zones"][e["zone"]].get("move")):
                    D.out[s["id"]]["move"] = move
                if own:
                    D.signal, D.signal_tf, D.t = rows[j][1], tf, at_
                return True
            continue
        s0, s1 = _lib_state(blk, rows[j - 1][1], rows[j - 1][2]), _lib_state(blk, rows[j][1], rows[j][2])
        moved = s1 != 0 and s1 != s0
        if cond in ("above", "below"):
            ok, rel = s1 == (1 if cond == "above" else -1), s1
        else:
            ok, rel = moved and ({"cross_up": 1, "cross_down": -1}.get(cond, s1) == s1), s1
        if not ok:
            continue
        if p.get("fade"):
            rel = -rel
        if D.dir is not None and D.ir.get("direction_from") != s["id"] and rel != D.dir:
            continue
        if not D.set_dir(s, rel) and cond not in ("above", "below"):
            continue
        c = rows[j][1]
        D.out[s["id"]] = {"direction": rel, "candle": c}
        if own:
            D.signal, D.signal_tf, D.t = c, tf, at_
        return True
    return False


# ---- only if (Step 3 plan, owner 21 Dec 2026) ----------------------------------------------------------------------------
# Each check reads the last candle of its own timeframe that closed by the moment the start fired (D.t). All must hold;
# otherwise run_day waits for the next start that day.

_EXPIRIES = None  # day -> listed expiry dates (the option chain), set by the option tests (options/position.explore)



def _day_levels(D: Day, s: dict) -> list[dict]:
    """The levels a "level" start watches on this rule day: [{item, name, price, side, from_ms}] from its Mark Library items.
    A range (a session, an earlier day / week) gives its high as resistance and its low as support; one price (an open)
    counts for both sides. Each is watched from when it is known, at the earliest from the start of the trading day, so
    a move that began before the window still counts in it."""
    from bots.tradegenome_sentinel import marks
    from bots.tradegenome_sentinel.marks import structure
    from bots.tradegenome_sentinel.strategies import levels
    p = s.get("params") or {}
    day0, begin = D.day_start(), D.window(s, _tf(s))[0] if s.get("window") else D.day_start()
    out = []

    def add(item: str, name: str, price: float, side: int, since: int, **more) -> None:
        out.append({"item": item, "name": name, "price": float(price), "side": side, "from_ms": max(since, day0), **more})

    for it in p.get("items") or []:
        if it.startswith("session:"):
            r = D.session(it[8:], first=True)
            x = levels._extremes(D.f, *r) if r else None
            if x and x[2] >= levels.registry()["min_share"] * (r[1] - r[0]) / MIN:
                add(it, f"today's {_session_name(it[8:])} high", x[0], structure.RESISTANCE, r[1], inside=True)
                add(it, f"today's {_session_name(it[8:])} low", x[1], structure.SUPPORT, r[1], inside=True)
        elif it.startswith("range:"):  # today's clock range, like a session (time-range-1, 28 Dec 2026)
            from bots.tradegenome_sentinel.marks import clock
            v = clock.time_range(it[6:], D.f, D.ir["tz"], max(begin, day0), day_start=day0)
            if v:
                add(it, f"{v['name']} high", v["high"], structure.RESISTANCE, v["from_ms"], inside=True)
                add(it, f"{v['name']} low", v["low"], structure.SUPPORT, v["from_ms"], inside=True)
        elif it.startswith("lvl:"):
            at0, at1 = (levels.value(it, D.f, market_of(D.ir), D.ir["tz"], at) for at in (day0, max(begin, day0)))
            if at1:
                since = day0 if at0 == at1 or it == "lvl:prev_week" else begin  # Sunday evening is Monday's trading day: last week is over
                add(it, levels.words(f"{it}.high").removeprefix("the "), at1["high"], structure.RESISTANCE, since)
                add(it, levels.words(f"{it}.low").removeprefix("the "), at1["low"], structure.SUPPORT, since)
        elif it.startswith("poi:"):  # zones, not one price: b_level adds them (_poi_events)
            continue
        else:
            at = max(begin, day0)
            m = marks.value(it, D.f, market_of(D.ir), D.ir["tz"], at)
            if m is None and it.startswith("open:"):  # a window that starts with the day: its open is known a minute later
                m = marks.value(it, D.f, market_of(D.ir), D.ir["tz"], at + 16 * MIN)
            if m and "grid" in m:
                out.append({"item": it, "grid": m["grid"], "from_ms": day0})
            elif m:
                for side in (structure.RESISTANCE, structure.SUPPORT):
                    add(it, m["name"], m["high"], side, m["from_ms"])
    return out


def _level_day(D: Day, s: dict, tf: int) -> tuple[list, list, dict]:
    """(rows, levels, {candle start: [events]}) of a "level" start for the rule day, once per day: the Mark Library's
    level events (marks/structure.level_events) on the library's candles and ATR."""
    from bots.tradegenome_sentinel.marks import indicators, structure
    p = s.get("params") or {}
    # what the start waits for (break, bounce ...) only filters these events (b_level): the versions a search tries share them,
    # and every level start of the day shares its candles (1 Jan 2027: a copy per version took gigabytes in a search)
    k = ("level", tf, json.dumps([{x: v for x, v in p.items() if x != "what"}, s.get("window")], sort_keys=True), D.hours)
    if k in D.cache:
        return D.cache[k]
    st = indicators.settings("level_events")
    day0 = D.day_start()
    kr = ("level rows", tf, D.hours)
    if kr not in D.cache:
        D.cache[kr] = atr_rows(D.f, day0 - (12 * DAY_MS if tf >= 240 else 0), D.at("00:00") + 2 * DAY_MS, tf, 14, D.tz, D.hours)
    rows = D.cache[kr]
    starts, found = [t for t, _, _ in rows], _found_levels(D, s, rows, tf)
    events: dict[int, list] = {}
    for e in structure.level_events([(t, *c) for t, c, _ in rows], found, confirm={"first": 1, "second": 2}.get(p.get("confirm"), st["confirm"]),
                                    near_atr=st["near_atr"], retest_bars=st["retest_bars"], atr=[a for _, _, a in rows]):
        if e["i"] < found[e["level"]].get("to", len(rows)):
            events.setdefault(starts[e["i"]], []).append(e)
    if _STORE is not None and next((a is None for t, _, a in rows if t >= day0), False):
        _STORE.short_ema.setdefault((tf, 14, "atr"), set()).add(D.d.isoformat())
    D.cache[k] = rows, found, events
    return D.cache[k]


def _found_levels(D: Day, s: dict, rows: list, tf: int) -> list[dict]:
    """The levels a start watches on these rows. A 4H or daily candle can close as the day before ends and start a trade at this
    day's open (_closes): it is measured against its own day's levels, which stop (`to`) where this day's candles begin."""
    import bisect
    found = _levels_on(D, s, rows)
    for k in range(1, 11) if tf >= 240 and D.trading_day() is not None else ():
        B = Day(D.f, D.d - timedelta(days=k), D.ir)
        first, to = (bisect.bisect_left(rows, t, key=lambda x: x[0]) for t in B.trading_day() or (0, 0))
        if first < to:  # the last trading day with candles; a candle that began after it (Sunday's 4H) is this day's
            day0 = D.day_start()
            return [{**lv, "to": to} for lv in _levels_on(B, s, rows) if lv["from"] < to] + [{**lv, "from": to} if lv["from_ms"] == day0 else lv for lv in found]
    return found


def _levels_on(D: Day, s: dict, rows: list) -> list[dict]:
    """_day_levels with `from` = the first of these rows that may use each level, and round numbers written out."""
    import bisect
    from bots.tradegenome_sentinel.marks import structure
    starts, found = [t for t, _, _ in rows], []
    for lv in _day_levels(D, s):
        since = bisect.bisect_left(starts, lv["from_ms"])
        if "grid" not in lv:
            found.append({**lv, "from": since})
        elif rows:  # every round number the day's candles reach
            g = lv["grid"]
            lo, hi = min(c[2] for _, c, _ in rows), max(c[1] for _, c, _ in rows)
            for n in range(int(lo // g), int(hi // g) + 2):
                y = round(n * g, 10)
                found += [{"item": lv["item"], "name": f"round number {y:g}", "price": y, "side": side, "from_ms": lv["from_ms"], "from": since}
                          for side in (structure.RESISTANCE, structure.SUPPORT)]
    return found


def b_level(D: Day, s: dict) -> bool:
    """Price at a level (owner 24 Dec 2026, LV-2): a candle closes past one of the chosen levels (break), comes back to it
    and holds (retest), goes past it and closes back inside (sweep, a false break) or touches it and turns (bounce). The
    first of them in the window starts the trade its way; `line` = the level's price, `swing` = the far end of the move."""
    p, tf = s.get("params") or {}, _tf(s)
    rows, found, events = _level_day(D, s, tf)
    want = p.get("what", "break")
    events = {t: [e for e in es if e["kind"] == want] for t, es in events.items()}
    if any(str(it).startswith("poi:") for it in p.get("items") or []):
        found = list(found)
        for t, es in _poi_events(D, s, tf, rows, found, want).items():
            events[t] = sorted(events.get(t, []) + es, key=lambda e: e["level"])
    return _event_start(D, s, tf, rows, events,
                        lambda e: {"line": e["price"], "swing": e["swing"], "level_name": found[e["level"]]["name"], "level_event": e})


POI_NAMES = {"order_block": "order block", "fvg": "fair value gap"}
_POI: dict = {}  # (id(minutes), their span, tf, kind, tz, hours) -> {candle start: zone events}, the newest few


def _poi_day(D: Day, kind: str, tf: int) -> dict:
    """{candle start: (events, of)} of one zone kind over ALL the loaded minutes, worked out once (speed rule): zone_events
    is causal, so one run over the whole history gives each day the answers a run over that day's own rows gives. A search
    that tried the level start per day kept every day's rows and zones and ran out of memory (owner's rule, 1 Jan 2027)."""
    f = D.f
    k = (id(f), len(f), tf, kind, str(D.tz), D.hours)
    if k not in _POI:
        while len(_POI) >= 4:
            _POI.pop(next(iter(_POI)))
        mark, n, calc = _lib("zone", {"zone": kind, "tf": _tf_name(tf).lower()})
        rows = lib_rows(f, min(f), max(f) + MIN, tf, D.tz, D.hours, mark, n, calc) if f else []
        _POI[k] = {t: (info["events"], info["of"]) for t, _, info in rows if info and info.get("events")}
    return _POI[k]


def _poi_events(D: Day, s: dict, tf: int, rows: list, found: list, want: str) -> dict[int, list]:
    """poi-1 (owner 31 Dec 2026: "take any not tap poi or high low of previous new york"): the level start's untouched zones.
    Order blocks and fair value gaps of the Mark Library (marks/zones.zone_events) made before the step's window opens; each
    counts on price's first comeback only, so one touched before the window is used up. Their events join the level events
    as if each zone were one more level (appended to `found`)."""
    import bisect
    p = s.get("params") or {}
    begin = D.window(s, tf)[0] if s.get("window") else D.day_start()
    starts, out = [t for t, _, _ in rows], {}
    for it in p.get("items") or []:
        if not str(it).startswith("poi:"):
            continue
        kind = it[4:]
        got = _poi_day(D, kind, tf)
        for t in starts:
            if t not in got:
                continue
            k = bisect.bisect_left(starts, t)
            evs, of = got[t]
            for e in evs:
                z = of["zones"][e["zone"]]
                if e["kind"] != want or of["times"][z["known"]] + tf * MIN > begin:
                    continue
                edge = z["edges"][e.get("edge", 0)]
                found.append({"item": it, "name": f"{POI_NAMES[kind]} {edge['low']:g}–{edge['high']:g}", "price": e["price"], "side": edge["side"],
                              "from_ms": of["times"][z["known"]], "from": 0})
                out.setdefault(t, []).append({"kind": want, "side": e["side"], "i": k, "level": len(found) - 1, "price": e["price"],
                                              "since": k, "swing": e["swing"], "poi": found[-1]})
    return out


def _event_start(D: Day, s: dict, tf: int, rows: list, events: dict, out) -> bool:
    """The first library event ({candle start: [events]}) of the step's window that fits the trade's side starts the trade."""
    checks, own = _closes(D, s, tf)
    for at_ in checks if events else ():
        j = _closing_row(D, rows, at_, tf, own) if own else None
        for e in events.get(at_ - tf * MIN if not own else None if j is None else rows[j][0], ()):
            if D.dir is not None and D.ir.get("direction_from") != s["id"] and e["side"] != D.dir:
                continue
            if not D.set_dir(s, e["side"]):
                continue
            c = rows[e["i"]][1]
            D.out[s["id"]] = {"direction": e["side"], "candle": c, **out(e)}
            D.signal, D.signal_tf, D.t = c, tf, at_
            return True
    return False


def _shape_events(D: Day, tf: int, what: str, min_atr: float = 0) -> tuple[list, dict]:
    """(rows, {candle start: [events]}) of a candle shape (marks/candles.candle_events) on the library's candles, from 5 days
    before the rule day (12 and 45 for a break of a big candle, which can hold the market for days), once per day."""
    from bots.tradegenome_sentinel.marks import candles
    k = ("shape", tf, what, min_atr, D.hours)
    if k not in D.cache:
        back = (12, 45) if what == "inside_break" else (5, 12)
        kr = ("shape rows", tf, back, D.hours)
        if kr not in D.cache:
            D.cache[kr] = atr_rows(D.f, D.day_start() - back[tf >= 240] * DAY_MS, D.at("00:00") + 2 * DAY_MS, tf, 14, D.tz, D.hours)
        rows, events = D.cache[kr], {}
        for e in candles.candle_events([(t, *c) for t, c, _ in rows], what, min_atr, [a for _, _, a in rows]):
            events.setdefault(rows[e["i"]][0], []).append(e)
        D.cache[k] = rows, events
    return D.cache[k]


def b_candle_shape(D: Day, s: dict) -> bool:
    """A candle shape (owner 24 Dec 2026, CD-2): engulfing, rejection, strong, or inside then a break; anywhere, at one of the
    chosen levels, or at the last swing high or low. A buy's shape must turn at a low, a sell's at a high (candles.at_price).
    `swing` = the far end of the shape, for a stop."""
    from bots.tradegenome_sentinel.marks import candles, indicators, structure
    p, tf = s.get("params") or {}, _tf(s)
    st, where = indicators.settings("candle_shape"), p.get("where", "anywhere")
    rows, events = _shape_events(D, tf, p.get("what", "engulfing"), float(p.get("min_atr") or 0))
    day0 = D.day_start()
    if (where != "anywhere" or p.get("min_atr")) and _STORE is not None and any(a is None for t, _, a in rows if t >= day0):
        _STORE.short_ema.setdefault((tf, 14, "atr"), set()).add(D.d.isoformat())
    if where != "anywhere":
        k = ("shape at", tf, json.dumps([p, s.get("window")], sort_keys=True), D.hours)
        if k not in D.cache:
            found = _found_levels(D, s, rows, tf) if where == "level" else []
            seen = day0 if tf < 240 else day0 - 12 * DAY_MS
            n = int(p.get("swing", st["swing"]))
            swings = structure.swing_points([c[1] for _, c, _ in rows], [c[2] for _, c, _ in rows], n) if where == "swing" else None
            kept: dict[int, list] = {}
            for t, es in events.items():
                for e in es if t >= seen and rows[es[0]["i"]][2] is not None else ():
                    if where == "level":
                        cand = [lv for lv in found if lv["from"] <= e["i"] < lv.get("to", len(rows))]
                    else:
                        cand = [{"side": sg, "price": rows[q][1][1 if sg == 1 else 2], "name": f"last {'high' if sg == 1 else 'low'}", "from_ms": rows[q][0], "known": rows[q + n][0] + tf * MIN}
                                for sg, pts in zip((1, -1), swings) if (q := candles.last_swing(pts, e, n)) is not None]
                    hit = candles.at_price(e, rows[e["i"]][1][3], [(lv["side"], lv["price"]) for lv in cand], st["near_atr"] * rows[e["i"]][2])
                    if hit is not None:
                        kept.setdefault(t, []).append({**e, "at": cand[hit]})
            D.cache[k] = kept, found
        events = D.cache[k][0]
    return _event_start(D, s, tf, rows, events, lambda e: {"swing": e["low"] if e["side"] == 1 else e["high"], "shape_event": e,
                                                          **({"level_name": e["at"]["name"]} if e.get("at") else {})})


TURN_SHAPES = ("rejection", "engulfing")  # candle_side what "turn": either shape (29 Dec 2026, video 84 "a rejection candle or engulfing")


def _side_events(D: Day, tf: int, what: str) -> tuple[list, dict]:
    """The shape events of a candle_side check; "turn" = a rejection or an engulfing candle, whichever came."""
    if what != "turn":
        return _shape_events(D, tf, what)
    rows, merged = None, {}
    for w in TURN_SHAPES:
        rows, ev = _shape_events(D, tf, w)
        for t, es in ev.items():
            merged.setdefault(t, []).extend(es)
    return rows, merged


def c_candle_side(D: Day, p: dict) -> bool:
    """The last closed candle finished this shape (CD-3), for a buy (above) or a sell (below)."""
    tf = TF_MIN[p.get("tf", "15m")]
    rows, events = _side_events(D, tf, p.get("what", "engulfing"))
    j = _closed_row(rows, None, D.t, tf)
    return j is not None and any(e["side"] == _want(p["side"], D.dir) for e in events.get(rows[j][0], ()))


def _lib_day(D: Day, block: str, p: dict, tf: int) -> list:
    """The tf candles from 5 days before the day to 2 days after with a library indicator (lib_rows), once per day."""
    hours = D.hours
    mark, n, calc = _lib(block, p)
    k = ("lib", block, tf, tuple(sorted((x, str(v)) for x, v in p.items() if x not in ("side", "level", "what"))), hours)
    if k not in D.cache:
        day0 = D.at("00:00")
        rows = lib_rows(D.f, day0 - (5 if tf < 240 else 12) * DAY_MS, day0 + 2 * DAY_MS, tf, D.tz, hours, mark, n, calc)
        D.cache[k] = rows
        if rows and _STORE is not None and any(v is None for t, _, v in rows if day0 <= t < day0 + DAY_MS):
            _STORE.short_ema.setdefault((tf, n, mark), set()).add(D.d.isoformat())  # the days with too little history
    return D.cache[k]


def _lib_value(D: Day, block: str, p: dict):
    """(candle, value) of the last candle of the check's timeframe closed by the start, or None."""
    tf = TF_MIN[p.get("tf") or LIB_TF.get(block, "15m")]
    rows = _lib_day(D, block, p, tf)
    j = _closed_row(rows, None, D.t, tf)
    return None if j is None or rows[j][2] is None else (rows[j][1], rows[j][2])


def c_macd_level(D: Day, p: dict) -> bool:
    v = _lib_value(D, "macd_level", p)
    return v is not None and (v[1][0] > v[1][1]) - (v[1][0] < v[1][1]) == _want(p["side"], D.dir)


def c_supertrend_side(D: Day, p: dict) -> bool:
    v = _lib_value(D, "supertrend_side", p)
    return v is not None and v[1][1] == _want(p["side"], D.dir)


def c_adx_level(D: Day, p: dict) -> bool:
    v = _lib_value(D, "adx_level", p)
    if v is None:
        return False
    return v[1][2] > float(p["level"]) if p["side"] == "above" else v[1][2] < float(p["level"])


def c_bands_side(D: Day, p: dict) -> bool:
    v = _lib_value(D, "bands_side", p)
    if v is None:
        return False
    c, (lo, _, hi) = float(v[0][3]), v[1]
    return c > hi if _want(p["side"], D.dir) == 1 else c < lo


def c_price_vs_sma(D: Day, p: dict) -> bool:
    v = _lib_value(D, "price_vs_sma", p)
    return v is not None and _side(v[0], v[1]) == _want(p["side"], D.dir)


def c_trend_line_side(D: Day, p: dict) -> bool:
    """Price is above a rising (or flat) trend line under the lows, or below a falling one over the highs."""
    v = _lib_value(D, "trend_line_side", p)
    return v is not None and v[1]["dir"] == _want(p["side"], D.dir)


def c_structure_side(D: Day, p: dict) -> bool:
    """The market is in an up trend (closes past its swing highs) or a down trend; neither right after a turn."""
    v = _lib_value(D, "structure_side", p)
    return v is not None and v[1]["dir"] == _want(p["side"], D.dir)


def c_zone_side(D: Day, p: dict) -> bool:
    """The last closed candle is at a zone or channel line under the market (above, for a buy) or over it (below)."""
    v = _lib_value(D, "zone_side", p)
    return v is not None and v[1]["dir"] == _want(p["side"], D.dir)


def _closed_row(rows: list, idx: dict, at: int, tf: int) -> int | None:
    """The newest row (rows sorted by candle start) whose candle closed by `at`."""
    import bisect
    j = bisect.bisect_right(rows, at - tf * MIN, key=lambda r: r[0]) - 1
    return j if j >= 0 else None


def _want(side: str, sg: int | None) -> int:
    return {"above": 1, "below": -1}.get(side, sg or 1)


def c_price_vs_ema(D: Day, p: dict) -> bool:
    tf, period = TF_MIN[p.get("tf", "15m")], int(p["period"])
    rows, idx = _ema_day(D, tf, period)
    j = _closed_row(rows, idx, D.t, tf)
    return j is not None and rows[j][2] is not None and _side(rows[j][1], rows[j][2]) == _want(p["side"], D.dir)


def c_ema_pair(D: Day, p: dict) -> bool:
    tf = TF_MIN[p.get("tf", "15m")]
    (fr, fi), (sr, si) = _ema_day(D, tf, int(p["fast"])), _ema_day(D, tf, int(p["slow"]))
    j = _closed_row(fr, fi, D.t, tf)
    if j is None or fr[j][2] is None or fr[j][0] not in si or sr[si[fr[j][0]]][2] is None:
        return False
    diff = fr[j][2] - sr[si[fr[j][0]]][2]
    return ((diff > 0) - (diff < 0)) == _want(p["side"], D.dir)


def c_price_between_emas(D: Day, p: dict) -> bool:
    """The last closed tf candle closed between two library EMAs (a pullback zone), either one on top."""
    tf = TF_MIN[p.get("tf", "15m")]
    (fr, fi), (sr, si) = _ema_day(D, tf, int(p["fast"])), _ema_day(D, tf, int(p["slow"]))
    j = _closed_row(fr, fi, D.t, tf)
    if j is None or fr[j][2] is None or fr[j][0] not in si or sr[si[fr[j][0]]][2] is None:
        return False
    a, b, c = fr[j][2], sr[si[fr[j][0]]][2], fr[j][1][3]
    return min(a, b) <= c <= max(a, b)


def c_rsi_band(D: Day, p: dict) -> bool:
    """RSI inside a band (owner 29 Dec 2026, video 84 "RSI 30 to 35 for buys, about 70 for sells"): low <= RSI <= high of the
    last closed candle; mirror: a sell needs the band turned over (100 - high to 100 - low)."""
    tf = TF_MIN[p.get("tf", "1h")]
    rows, idx = _rsi_day(D, tf, int(p.get("period", 14)))
    j = _closed_row(rows, idx, D.t, tf)
    if j is None or rows[j][2] is None:
        return False
    lo, hi, r = float(p["low"]), float(p["high"]), rows[j][2]
    if p.get("mirror", True) and D.dir == -1:
        lo, hi = 100 - hi, 100 - lo
    return lo <= r <= hi


def c_rsi_level(D: Day, p: dict) -> bool:
    tf, lvl = TF_MIN[p.get("tf", "1h")], float(p["level"])
    rows, idx = _rsi_day(D, tf, int(p.get("period", 14)))
    j = _closed_row(rows, idx, D.t, tf)
    if j is None or rows[j][2] is None:
        return False
    r = rows[j][2]
    w = _want(p["side"], D.dir)
    if p["side"] == "with_direction" and w == -1:
        return r < 100 - lvl
    return r > lvl if w == 1 else r < lvl


def c_expiry_day(D: Day, p: dict) -> bool:
    from bots.tradegenome_sentinel.options import expiries
    if _EXPIRIES is None:
        return False
    day = datetime.fromtimestamp(D.t / 1000, ZoneInfo("Asia/Kolkata")).date()
    listed = _EXPIRIES(day)
    exp = expiries.resolve({"rule": p.get("expiry", "week"), "n": 0}, listed, day)
    when = p["when"]
    if when == "not_expiry":
        return exp != day
    if when == "is_expiry":
        return exp == day
    # day_before: the expiry is the next weekday after today (weekends in between only)
    return exp is not None and exp > day and all((day + timedelta(days=k)).weekday() >= 5 for k in range(1, (exp - day).days))


def c_atr_level(D: Day, p: dict) -> bool:
    """A busy or a quiet market: ATR(n) of the closed tf candles before the start, in points."""
    tf, n = TF_MIN[p.get("tf", "15m")], int(p.get("period", 14))
    a = atr(D.f, D.t, tf, D.tz, n, D.hours)
    if a is None:
        return False
    return a > float(p["points"]) if p["side"] == "above" else a < float(p["points"])


def c_time_between(D: Day, p: dict) -> bool:
    return D.at(p["from"]) <= D.t <= D.at(p["to"])


def c_price_vs_level(D: Day, p: dict) -> bool:
    """The last closed tf close above / below a global level (config/levels.json): previous day, opening range …"""
    tf = TF_MIN[p.get("tf", "15m")]
    rows, idx = _ema_day(D, tf, 2)  # the day's tf candles (cached); the EMA itself is not used
    j = _closed_row(rows, idx, D.t, tf)
    c = rows[j][1] if j is not None else None
    D.level_at = D.t
    v = D.ref(p["level"])
    if c is None or v is None:
        return False
    return c[3] > v if p["side"] == "above" else c[3] < v


def c_range_size(D: Day, p: dict) -> bool:
    """Only if a range (today's session, an earlier day / week / session, an opening gap) is between min_atr and max_atr times
    the tf ATR(period) when it ended: "skip a too wide or too small Asian range" (owner 28 Dec 2026, the 5 videos). The
    measure is the Mark Library's (marks.range_of + structure.range_size), so charts and alerts can use the same one."""
    from bots.tradegenome_sentinel import marks
    from bots.tradegenome_sentinel.marks import structure
    item = (p.get("range") or ["session:asia"])[0]
    ses = D.session(item[8:], first=True) if item.startswith("session:") else None
    r = marks.range_of(item, D.f, market_of(D.ir), D.ir["tz"], D.t, session=ses)
    if r is None:
        return False
    tf = TF_MIN[p.get("tf", "15m")]
    k = structure.range_size(r["high"], r["low"], atr(D.f, r["from_ms"], tf, D.tz, int(p.get("period", 14)), D.hours))
    return k is not None and float(p.get("min_atr", 0)) <= k <= float(p.get("max_atr", 1e9))


def c_bias_side(D: Day, p: dict) -> bool:
    """Only if Sentinel's bias (bias-0.1: 4H + 1H + 30M + 15M majority of the regime labels, as the chart and the cards) says
    the trade's way at the start, from the labels known by then (Mark Library bias; owner 28 Dec 2026). WAIT = no trade.
    bias-tfs-1 (owner 29 Dec 2026): `frames` usual (Sentinel's four) | above (the timeframes above the rule's chart) | a named
    set (1d, 4h, 4h_1d, 1h_4h, 1h: a video's "Daily bias"), `agree` majority | all, `mode` with (the bias must say the trade's way) |
    not_against (WAIT is fine too; only the opposite bias stops the trade)."""
    b = bias_read(D, p)
    want = {"long": "long", "short": "short"}.get(p.get("side")) or {1: "long", -1: "short"}.get(D.dir)
    if b is None:
        return False
    return b != {"long": "short", "short": "long"}.get(want) if p.get("mode") == "not_against" else b == want


def bias_frames(D: Day, p: dict) -> tuple:
    from bots.tradegenome_sentinel.marks import bias
    return bias.frames(p.get("frames", "usual"), D.ir.get("tf"))


def bias_read(D: Day, p: dict, at: int | None = None) -> str | None:
    """long | short | WAIT at the start (or `at`) over the check's timeframes; None = no stored labels."""
    from bots.tradegenome_sentinel.marks import bias
    t = D.t if at is None else at
    if p.get("frames", "usual") == "usual" and p.get("agree", "majority") == "majority":
        return bias.bias_at(market_of(D.ir), t)  # Sentinel's own bias, exactly as the chart and the cards
    got = bias.decide_at(market_of(D.ir), t, bias_frames(D, p), p.get("agree", "majority"))
    return None if got is None else got["bias"]


ONLY_IF = {"price_vs_ema": c_price_vs_ema, "ema_pair": c_ema_pair, "price_between_emas": c_price_between_emas, "rsi_level": c_rsi_level, "rsi_band": c_rsi_band, "expiry_day": c_expiry_day,
           "atr_level": c_atr_level, "time_between": c_time_between, "price_vs_level": c_price_vs_level,
           "macd_level": c_macd_level, "supertrend_side": c_supertrend_side, "adx_level": c_adx_level, "bands_side": c_bands_side,
           "price_vs_sma": c_price_vs_sma, "trend_line_side": c_trend_line_side, "structure_side": c_structure_side,
           "candle_side": c_candle_side, "zone_side": c_zone_side, "range_size": c_range_size, "bias_side": c_bias_side}


def candle_colour(D: Day, p: dict) -> bool:
    tf = TF_MIN[p.get("tf", "15m")]
    rows, idx = _ema_day(D, tf, 2)
    j = _closed_row(rows, idx, D.t, tf)
    if j is None:
        return False
    o, c = rows[j][1][0], rows[j][1][3]
    return c > o if p["colour"] == "green" else c < o


ONLY_IF["candle_colour"] = candle_colour


def session_moved(D: Day, p: dict) -> dict | None:
    """session-move-1: the last ended instance of the check's session (strategies/levels.move) at the start."""
    from bots.tradegenome_sentinel.strategies import levels
    sid = str((p.get("session") or [""])[0]).removeprefix("session:")
    k = ("session move", sid, D.t)
    if k not in D.cache:
        D.cache[k] = levels.move(sid, D.f, D.ir["tz"], D.t) if D.t is not None else None
    return D.cache[k]


def c_session_move(D: Day, p: dict) -> bool:
    """The last session closed the trade's way (with_direction) or up / down (owner 1 Jan 2027: "trade with the New York move")."""
    m = session_moved(D, p)
    if m is None or not m["move"]:
        return False
    return m["move"] == {"up": 1, "down": -1}.get(p.get("side", "with_direction"), D.dir)


ONLY_IF["session_move"] = c_session_move


def candle_size(D: Day, p: dict) -> tuple[float, float] | None:
    """candle-size-1: (height, the library ATR(14) before it) of the last closed tf candle at the start."""
    tf = TF_MIN[p.get("tf", "5m")]
    if D.t is None:
        return None
    t0 = D.t - D.t % (tf * MIN) - tf * MIN
    c = candle(D.f, t0, tf, D.hours)
    a = atr(D.f, t0, tf, D.tz, 14, D.hours)
    return None if c is None or not a else (float(c[1]) - float(c[2]), float(a))


def c_candle_size(D: Day, p: dict) -> bool:
    """The last closed candle is at least min_atr x ATR tall (owner 1 Jan 2027: small reaction candles lost in both halves)."""
    got = candle_size(D, p)
    return got is not None and got[0] >= float(p.get("min_atr", 0.8)) * got[1]


ONLY_IF["candle_size"] = c_candle_size


def _vol_starts(D: Day, tf: int) -> tuple[list, dict, list]:
    rows, idx = _ema_day(D, tf, 2)
    k = ("vol_starts", tf, D.hours)
    if k not in D.cache:
        D.cache[k] = [r[0] for r in rows]
    return rows, idx, D.cache[k]


def vol_ratio(D: Day, p: dict, at: int) -> float | None:
    """The last candle closed by `at`: its volume / the average of the `period` before it (marks/volume.ratio)."""
    from bots.tradegenome_sentinel.marks import volume
    tf = TF_MIN[p.get("tf", "5m")]
    rows, idx, starts = _vol_starts(D, tf)
    j = _closed_row(rows, idx, at, tf)
    return None if j is None else volume.ratio(market_of(D.ir), starts, j, tf, int(p.get("period", 20)))


def c_volume_level(D: Day, p: dict) -> bool:
    """volume-1 (owner 29 Dec 2026, "we have volume so why not"): the last closed candle's traded volume against the average of
    the `period` candles before it (marks/volume.py: the stored minute volume, as the chart's volume strip sums it). No known
    volume (an index, a minute without it) = not true."""
    r = vol_ratio(D, p, D.t)
    if r is None:
        return False
    return r >= float(p.get("mult", 1.5)) if p.get("side", "above") == "above" else r <= float(p.get("mult", 1.5))


def vwap_now(D: Day, tf: int, at: int | None = None) -> tuple[float, float] | None:
    """(the last closed candle's close, the session VWAP at it): the Mark Library VWAP (marks/indicators.vwap) of the rule day's
    candles so far, from the trading day's start, with the stored volume; None when a candle's volume is unknown."""
    from bots.tradegenome_sentinel.marks import indicators, volume
    rows, idx, starts = _vol_starts(D, tf)
    j = _closed_row(rows, idx, D.t if at is None else at, tf)
    if j is None:
        return None
    day0, m = D.day_start(), market_of(D.ir)
    part = [i for i in range(j + 1) if rows[i][0] >= day0]
    vols = [volume.candle(m, starts[i], tf) for i in part]
    if not part or any(v is None for v in vols):
        return None
    hs, ls, cs = ([float(rows[i][1][k]) for i in part] for k in (1, 2, 3))
    v = indicators.vwap(hs, ls, cs, vols, [0] * len(part))[-1]
    return None if v is None else (cs[-1], v)


def c_price_vs_vwap(D: Day, p: dict) -> bool:
    """Price (the last closed candle's close) above or below the day's VWAP, or on the trade's side."""
    got = vwap_now(D, TF_MIN[p.get("tf", "5m")])
    return got is not None and (got[0] > got[1]) - (got[0] < got[1]) == _want(p.get("side", "with_direction"), D.dir)


def room_levels(D: Day, items: list, at: int, px: float, sg: int) -> list[tuple[str, float]]:
    """room-1 (owner 29 Dec 2026, video 85 "skip if 2R can't be reached before a higher-timeframe level"): the Mark Library levels
    known at `at` that lie beyond `px` in the trade's way (above for a buy, below for a sell), as (name, price): a session's
    or an earlier day's / week's high and low, an open line, an opening gap, a range, the next round number and Sentinel's
    liquidity levels (marks/liquidity.py: active 1H / 4H swings, equal highs / lows, PDH / PDL)."""
    from bots.tradegenome_sentinel import marks
    from bots.tradegenome_sentinel.marks import liquidity, structure
    m, out = market_of(D.ir), []
    for item in items or []:
        mid, _, arg = str(item).partition(":")
        if mid == "liq":
            out += [(n, p) for n, p, _ in liquidity.levels(m, D.f, at, arg or "all")]
        elif mid == "round":
            step = float(arg)
            hi, lo = structure.round_around(step, px)
            out.append((f"round number {(hi if hi != px else hi + step) if sg == 1 else (lo if lo != px else lo - step):g}",
                        (hi if hi != px else hi + step) if sg == 1 else (lo if lo != px else lo - step)))
        else:
            sess = D.session(arg) if mid == "session" else None
            v = marks.value(item, D.f, m, D.ir["tz"], at) if mid == "open" else marks.range_of(item, D.f, m, D.ir["tz"], at, session=sess)
            if v:
                nm = marks.name(item)
                out += [(f"{nm} high", float(v["high"])), (f"{nm} low", float(v["low"]))]
    return [(n, p) for n, p in out if (p - px) * sg > 0]


def room_check(D: Day, px: float, stop: float | None, target: float | None, risk: float | None) -> bool:
    """Every room_to_level check of the rule (in any box), at the fill: the nearest level in the trade's way must be at least
    `need` R from the entry: the target's own R (of "target"), or min_r. No level in the way = room. D.room keeps what was
    measured (the story says it)."""
    rooms = [b.get("params") or {} for w in D.ir.get("ways") or [] for b in w.get("all") or [] if b.get("block") == "room_to_level"]
    if not rooms or not risk or risk <= 0:
        return True
    sg = D.dir
    for p in rooms:
        if p.get("of", "target") == "target":
            need = (target - px) * sg / risk if target is not None else None
        else:
            need = float(p.get("min_r", 2))
        lv = room_levels(D, p.get("items") or [], D.t, px, sg)
        near = min(lv, key=lambda x: abs(x[1] - px)) if lv else None
        got = None if near is None else abs(near[1] - px) / risk
        D.room = {"need": need, "room": got, "level": None if near is None else near[0], "price": None if near is None else near[1]}
        if need is not None and got is not None and got < need:
            return False
    return True


def c_room_to_level(D: Day, p: dict) -> bool:
    """Decided at the fill, where the entry and the stop are known (room_check in trade); a box reads it as true."""
    return True


ONLY_IF["room_to_level"] = c_room_to_level
ONLY_IF["volume_level"] = c_volume_level
ONLY_IF["price_vs_vwap"] = c_price_vs_vwap


def _box(D: Day, wi: int, w: dict) -> bool:
    """One Buy-if / Sell-if / Only-if box: every line true. In a test (a Store) each line is checked and counted, so a test
    with no trades can name the line that was never true (funnel)."""
    lines = w.get("all") or []
    if _STORE is None:
        return all(ONLY_IF[b["block"]](D, b.get("params") or {}) for b in lines)
    got = [bool(ONLY_IF[b["block"]](D, b.get("params") or {})) for b in lines]
    seen = _STORE.funnel.setdefault("lines", {})
    for li, g in enumerate(got):
        k = f"{wi}.{li}"
        seen[k] = seen.get(k, 0) + g
    return all(got)


def _count(step: str) -> None:
    if _STORE is not None:
        _STORE.funnel[step] = _STORE.funnel.get(step, 0) + 1


def funnel(st) -> dict:
    """How far a test's starts got: days tested, starts, starts that passed Which way / Only if, trades; per box line,
    how many starts it was true at ("way.line"). Says why a test has no trades."""
    fu = getattr(st, "funnel", {})
    return {"days": fu.get("days", 0), "starts": fu.get("starts", 0), "passed": fu.get("passed", 0), "trades": fu.get("trades", 0),
            "lines": dict(sorted((fu.get("lines") or {}).items()))}


def way(D: Day) -> bool:
    """Which way? (owner 21 Dec 2026): at the start, each Buy-if / Sell-if box (every line true) votes for its side; boxes
    on one side are OR. One side wins: that is the trade's direction. Neither, or both: not this start (wait for the next).
    A start that already set the direction keeps it: boxes for the other side do not count. 'any' boxes (fixed legs, or
    crypto's Only if, owner 23 Dec 2026) do not vote: once the direction is known, at least one of them must hold."""
    ways = D.ir.get("ways") or []
    if not ways:
        return True
    keep = D.dir
    sided = [w for w in ways if w.get("side") in ("long", "short")]
    gates = [w for w in ways if w.get("side") not in ("long", "short")]
    if sided:
        hits = set()
        for w in sided:
            sg = {"long": 1, "short": -1}[w["side"]]
            if keep is not None and sg != keep:
                continue
            D.dir = sg
            if _box(D, ways.index(w), w):
                hits.add(sg)
        D.dir = keep
        if len(hits) != 1:
            return False
        D.dir = hits.pop()
    if gates and (D.dir is None or not any([_box(D, ways.index(w), w) for w in gates])):
        D.dir = keep
        return False
    return True


def expiry_today(D: Day, kind: str) -> bool:
    """Today is the weekly / monthly expiry (the option chain's expiry list; False without one)."""
    from bots.tradegenome_sentinel.options import expiries
    if _EXPIRIES is None:
        return False
    return expiries.resolve({"rule": kind, "n": 0}, _EXPIRIES(D.d), D.d) == D.d


def nominal(D: Day) -> None:
    """Fixed option legs need no direction: the chart trade is a nominal long that only times the position."""
    if D.dir is None and fixed_legs(D.ir):
        D.dir = 1


def fixed_legs(ir: dict) -> bool:
    from bots.tradegenome_sentinel.options import catalog
    return catalog.fixed_legs(ir.get("position"))


SETUP = {"ema_cross": b_ema_cross, "at_time": b_at_time, "candle_pair": b_candle_pair, "box": b_box, "marks": b_marks, "trend": b_trend, "pullback": b_pullback, "candle": b_candle, "break": b_break, "sweep": b_sweep,
         "structure_shift": b_structure_shift, "fvg": b_fvg, "ema": b_ema, "rsi": b_rsi,
         "macd_cross": b_lib_start, "supertrend_flip": b_lib_start, "bands_break": b_lib_start, "trend_line": b_lib_start, "structure": b_lib_start, "level": b_level,
         "candle_shape": b_candle_shape, "zone": b_lib_start}
MANAGE = {"breakeven", "half_off", "trail_atr", "trail_swing"}
EXITS = {"time_exit", "time_in_trade", "signal_flip", "candle_exit"}  # Step 4 "When to exit" (owner 21 Dec 2026); candle_exit mtf-exit-1


def later_day(D: Day, at: int) -> Day:
    """The rule's day as seen days after the start: the cached candle rows of a Day end two days after it."""
    d = datetime.fromtimestamp(at / 1000, D.tz).date()
    if d <= D.d + timedelta(days=1):
        return D
    N = Day(D.f, d, D.ir)
    N.live_last, N.out, N.dir, N.signal_tf = D.live_last, D.out, D.dir, D.signal_tf
    N.cache = _STORE.day((d, D.ir["tz"])) if _STORE is not None else D.cache.setdefault(("later", d), {})
    return N


def flipped(D: Day, at: int) -> bool:
    """The signal flipped (owner 21 Dec 2026): at `at`, a Which-way box of the other side has every line true."""
    other = -(D.dir or 1)
    side = "long" if other == 1 else "short"
    keep = D.t, D.dir
    D.t, D.dir = at, other
    try:
        return any(w.get("side") == side and w.get("all") and all(ONLY_IF[b["block"]](D, b.get("params") or {}) for b in w["all"])
                   for w in D.ir.get("ways") or [])
    finally:
        D.t, D.dir = keep


# ---- the trade (semantics 6-9) -----------------------------------------------------------------------------------------

def _move_target(D: Day, kind: str) -> float | None:
    """The price of a move target (owner 25 Dec 2026): the end of the move a Fibonacci pullback started from, or past it."""
    from bots.tradegenome_sentinel.marks.zones import MOVE_TARGETS
    move = next((o["move"] for o in reversed(list(D.out.values())) if o.get("move")), None)
    return None if kind not in MOVE_TARGETS or move is None else move[1] + MOVE_TARGETS[kind] * (move[1] - move[0])


def _short_atr(D: Day, tf: int) -> None:
    """A start without a trade because its ATR stop has too little history: the test says so (short_history)."""
    if _STORE is not None:
        _STORE.short_ema.setdefault((tf, 14, "atr"), set()).add(D.d.isoformat())


def held_position(ir: dict) -> bool:
    """Option legs with nothing on the clock that closes them the same day: held to N trading days before the expiry, or to the
    expiry itself (Step 4 "Near expiry"). One trade per expiry (owner 27 Dec 2026, natural gas ₹4 call and put)."""
    pos = ir.get("position") or {}
    return pos.get("instrument") == "options" and any(lg.get("expiry") for lg in pos.get("legs") or []) \
        and not any(b.get("block") in EXITS for b in ir.get("exit") or [])


CAP_DAYS = 3  # with no exit on the clock a chart trade ends this many days after its start


def open_minutes(ir: dict) -> int | None:
    """The shortest "it has been open for" of the rule, in minutes."""
    return min((int(b["params"]["minutes"]) for b in ir.get("exit") or [] if b.get("block") == "time_in_trade"), default=None)


def long_trade(ir: dict) -> bool:
    """A trade that may stay open past CAP_DAYS, on any market (owner 28 Dec 2026: "A trade can run intraday, some day, weekly,
    monthly … true in all market"): option legs held toward their expiry, or "it has been open for" more than that. One trade
    at a time: the next can start once it has closed."""
    return held_position(ir) or (open_minutes(ir) or 0) > CAP_DAYS * DAY_MIN and not any(b.get("block") == "time_exit" for b in ir.get("exit") or [])


def clock_only(ir: dict) -> bool:
    """Option legs whose start and end need no candle: every step is a time of day, nothing on the chart is a stop, a target or an
    exit. What the chart did in a minute changes nothing, so paper may go on before that minute's candle is stored."""
    pos, manage = ir.get("position") or {}, ir.get("manage") or []
    return pos.get("instrument") == "options" and bool(ir.get("setup")) and all(s["block"] == "at_time" for s in ir["setup"]) \
        and not any(str(lg.get("kind")).startswith("signal") for lg in pos.get("legs") or []) and not ir.get("direction_from") and not manage \
        and not (ir.get("ways") or ir.get("only_if") or ir.get("day_limits")) and ir["entry"]["params"].get("type") == "close" \
        and ir["stop"]["params"].get("at") == "none" and ir["target"]["params"].get("kind") == "none" \
        and all(b.get("block") in ("time_exit", "time_in_trade") for b in ir.get("exit") or [])


_ROLLS = None  # (market, from_ms, to_ms) -> [(roll ms, new contract − old contract)], set by bench.rolls on first use; tests give their own


def rolls(ir: dict, lo: int, hi: int) -> list[tuple[int, float]]:
    """When the chart of this market moves to its next future in (lo, hi], and by how much its price jumps there."""
    from bots.tradegenome_sentinel.strategies import bench
    return (_ROLLS or bench.rolls)(market_of(ir), lo, hi)


def held_to(D: Day) -> date | None:
    """The last day of a held position opened today (its nearest leg decides); None: no listed expiry, or that day is not ahead."""
    from bots.tradegenome_sentinel.options import expiries
    pos = D.ir["position"]
    listed = _EXPIRIES(D.d) if _EXPIRIES else []
    exps = [expiries.resolve(lg["expiry"], listed, D.d) for lg in pos["legs"] if lg.get("expiry")]
    if not exps or None in exps:
        return None
    n = next((int(x["value"]) for x in pos.get("exits") or [] if x["kind"] == "before_expiry_days"), 0)
    end = datetime.fromtimestamp((D.live_last or (_STORE.last if _STORE else 0)) / 1000, D.tz).date()

    def is_open(d: date) -> bool:
        if expiries.holiday(market_of(D.ir), d):
            return False
        a = int(datetime(d.year, d.month, d.day, tzinfo=D.tz).timestamp() * 1000)
        return d >= end or any(t in D.f for t in range(a, a + DAY_MS, MIN))
    day = expiries.close_day(min(exps), n, is_open)
    return day if day > D.d else None


ENTRY_CONFIRMS = ("close_with", "engulfing", "rejection", "turn", "strong", "choch", "bos")


def entry_tf(ir: dict) -> int | None:
    """The entry's own timeframe in minutes (mtf-entry-1), or None when the entry is on the signal candle."""
    w = ((ir.get("entry") or {}).get("params") or {}).get("wait_tf") or "none"
    return TF_MIN.get(w) if w != "none" else None


def refine_entry(D: Day, p: dict) -> tuple[int, tuple, int] | None:
    """mtf-entry-1 (owner 29 Dec 2026: "signal in one time frame, entry exit on another … it might be any time frame"): after the
    start, watch the entry's own (smaller) timeframe for `within_min` minutes and take the first of its candles that confirms
    the trade's way: close_with (closes the trade's way), engulfing / rejection / strong / turn (either shape) from the Mark
    Library candles, choch (a structure turn) / bos (a structure break with the trend) from the library structure. Returns
    (that candle's close, its (o, h, l, c), its minutes) or None when none came in time."""
    tf = TF_MIN[p["wait_tf"]]
    how = p.get("confirm", "close_with")
    t0, end, sg = D.t, D.t + int(p.get("within_min", 15)) * MIN, D.dir
    # only the few candles of the wait (and the one before, for a shape): a day's cache of small candles, kept for every day
    # of a test, took 800 MB in a search (1 Jan 2027); a shape here needs only its candle and the one before it
    near = [(t, c, None) for t in grid(t0 - 3 * tf * MIN, end, tf, D.tz, D.hours) if (c := candle(D.f, t, tf, D.hours)) and candle_kept(D.f, t, tf, D.hours)]
    if how in ("engulfing", "rejection", "strong", "turn"):
        from bots.tradegenome_sentinel.marks import candles
        rows, ev = near, {}
        for w in TURN_SHAPES if how == "turn" else (how,):
            for e in candles.candle_events([(t, *c) for t, c, _ in near], w):
                ev.setdefault(near[e["i"]][0], []).append(e)
        hit = lambda t, c, v: any(e["side"] == sg for e in ev.get(t, ()))  # noqa: E731
    elif how in ("choch", "bos"):
        rows = _lib_day(D, "structure_side", {"tf": p["wait_tf"]}, tf)
        kind = "turn" if how == "choch" else "continue"
        hit = lambda t, c, v: bool(v) and any(e["kind"] == kind and e["side"] == sg for e in v["events"])  # noqa: E731
    else:
        rows = near
        hit = lambda t, c, v: (float(c[3]) - float(c[0])) * sg > 0  # noqa: E731
    import bisect
    for t, c, v in rows[bisect.bisect_left(rows, t0 - tf * MIN, key=lambda r: r[0]):]:
        close = t + tf * MIN
        if close > end:
            break
        if close > t0 and hit(t, c, v):
            return close, tuple(float(x) for x in c[:4]), tf
    return None


def trade(D: Day) -> dict | None:
    ir, f, sg = D.ir, D.f, D.dir
    en, st_, tg = ir["entry"].get("params") or {}, ir["stop"].get("params") or {}, ir["target"].get("params") or {}
    t_sig, sig, tf = D.t, D.signal, D.signal_tf
    tf_entry = tf  # mtf-entry-1: the order's own candles (valid_bars); the stop's ATR, trails and exits keep the rule's timeframe
    if entry_tf(ir):  # mtf-entry-1: the entry waits for its own timeframe's confirmation; its candle becomes the signal candle
        got = refine_entry(D, en)
        if got is None:
            D.expired = D.t + int(en.get("within_min", 15)) * MIN - MIN  # nothing in time: the next start is a later one
            return None
        t_sig, sig, tf_entry = got
        D.refined = {"from_ms": D.t, "at_ms": t_sig, "tf": tf, "confirm": en.get("confirm", "close_with"), "candle": sig}
    t_exit = min((D.next_at(b["params"]["at"], t_sig) for b in ir.get("exit") or [] if b.get("block") == "time_exit"), default=t_sig + CAP_DAYS * DAY_MS)
    hold = held_position(ir)
    if hold:
        day = held_to(D)
        if day is None:
            return None
        t_exit = int((datetime(day.year, day.month, day.day, tzinfo=D.tz) + timedelta(days=1)).timestamp() * 1000)
    off_e = float(en.get("offset_pts", 0))
    typ = en["type"]
    if typ == "close":
        level = sig[3] if sig else None
    elif en.get("at", "signal_candle") == "signal_candle":
        level = None if sig is None else ((sig[1] if sg == 1 else sig[2]) + (off_e * sg if typ == "stop" else -off_e * sg))
    else:
        level = D.ref(en["at"])
        if level is not None:
            level += off_e * sg if typ == "stop" else -off_e * sg
    if level is None:
        return None
    valid = int(en.get("valid_bars", 1)) * tf_entry * MIN
    t, filled = t_sig, None
    while t < t_sig + valid and t < t_exit:
        b = f.get(t)
        if b:
            if typ == "close":
                filled = (t, b[0])
            elif typ == "stop" and ((b[1] >= level) if sg == 1 else (b[2] <= level)):
                filled = (t, max(level, b[0]) if sg == 1 else min(level, b[0]))
            elif typ == "limit" and ((b[2] <= level) if sg == 1 else (b[1] >= level)):
                filled = (t, min(level, b[0]) if sg == 1 else max(level, b[0]))
            if filled:
                break
        t += MIN
    if filled is None:
        last = D.live_last
        if last is not None and last + MIN < t_sig + valid and last + MIN < t_exit:  # minutes of the order still to come
            stop0 = (sig[2] if sg == 1 else sig[1]) if (st_.get("at") == "signal_candle" and sig) else None
            if stop0 is not None:
                stop0 -= sg * float(st_.get("offset_pts", 0))
            r0 = None if stop0 is None else (level - stop0) * sg
            tgt0 = level + sg * r0 * float(tg["r"]) if (tg.get("kind") == "r" and r0) else (D.ref(tg["level"]) if tg.get("kind") == "level" else _move_target(D, tg["kind"]))
            return {"side": "long" if sg == 1 else "short", "status": "pending", "conf_ms": D.t, "entry_ms": None,
                    "valid_to": t_sig + valid, "entry": f"{level:.4f}", "stop": None if stop0 is None else f"{stop0:.4f}",
                    "target": None if tgt0 is None else f"{tgt0:.4f}", "order": typ, "skipped": False}
        D.expired = min(t_sig + valid, t_exit) - MIN  # one order at a time: the next start is one that closes once it has lapsed
        return None
    t_in, px = filled
    at_ = st_["at"]
    if at_ == "signal_candle":
        stop = None if sig is None else (sig[2] if sg == 1 else sig[1])
    elif at_ in ("swing", "line"):  # line: the trend line's or the level's price at the start
        stop = next((o[at_] for o in reversed(list(D.out.values())) if o.get(at_) is not None), None)
    elif at_ == "points":
        stop = px - sg * float(st_["points"])
    elif at_ == "atr":
        atf = TF_MIN.get(st_.get("atr_tf") or "", tf)  # mtf-exit-1: the ATR of the stop's own timeframe
        a = atr(f, t_sig, atf, D.tz, 14, D.hours)
        stop = None if a is None else px - sg * float(st_["atr_mult"]) * a
        if a is None:
            _short_atr(D, atf)
    elif at_ == "none":  # option legs: the position's own exits or the time exit close it (validator allows it only then)
        stop = None
    else:
        stop = D.ref(st_["level"], sg) if st_.get("level") else None
    if stop is None and at_ != "none":
        return None
    if stop is not None:
        stop -= sg * float(st_.get("offset_pts", 0))
        if st_.get("nearer"):  # stop-nearer-1 (owner's video 2, 30 Dec 2026): a big breakout candle's stop at the range edge
            alt = D.ref(st_["nearer"], sg)
            a = atr(f, t_sig, tf, D.tz, 14, D.hours) if st_.get("nearer_atr") else None
            big = not st_.get("nearer_atr") or (a is not None and sig is not None and sig[1] - sig[2] >= float(st_["nearer_atr"]) * a)
            if alt is not None and big:
                alt -= sg * float(st_.get("offset_pts", 0))
                if 0 < (px - alt) * sg < (px - stop) * sg:
                    stop = alt
        if st_.get("min_atr"):  # the smallest stop (owner's list 24 Dec 2026): a line can be a tick away right after its break
            a = atr(f, t_sig, tf, D.tz, 14, D.hours)
            if a is None:
                _short_atr(D, tf)
                return None
            if (px - stop) * sg > 0:
                stop = px - sg * max((px - stop) * sg, float(st_["min_atr"]) * a)
    risk = None if stop is None else (px - stop) * sg
    if risk is not None and risk <= 0:
        return None
    kind = tg["kind"]
    target = (px + sg * risk * float(tg["r"]) if risk else None) if kind == "r" else D.ref(tg["level"]) if kind == "level" else \
        px + sg * float(tg["points"]) if kind == "points" else _move_target(D, kind)
    held = open_minutes(ir)
    t_held = t_in + held * MIN if held else None
    if t_held is not None and (t_held < t_exit or not hold and long_trade(ir)):
        t_exit, exit_why = t_held, "open_min"
    else:
        exit_why = "time"
    if (kind == "level" or kind.startswith("move_")) and (target is None or (target - px) * sg <= 0):
        return None
    if not room_check(D, px, stop, target, risk):  # room-1: not enough room to the next level: no trade, the next start may
        return None
    return _follow(D, {"sg": sg, "tf": tf, "conf_ms": D.t, "entry_ms": t_in, "px": px, "stop": stop, "target": target, "risk": risk, "t_exit": t_exit, "why": exit_why,
                       **({"level": lv} if (lv := _level_of(D)) else {})})


def _level_of(D: Day) -> str | None:
    """The level or zone the trade's start was at (its level_name), for the trade report (phase 1, owner 1 Jan 2027): the
    direction step's, else the first step that named one. Read only: no rule decision uses it."""
    first = D.out.get(D.ir.get("direction_from")) or {}
    if first.get("level_name"):
        return str(first["level_name"])
    return next((str(o["level_name"]) for o in D.out.values() if isinstance(o, dict) and o.get("level_name")), None)


def candle_exit_hit(D: Day, p: dict, at: int, sg: int, t_in: int) -> bool:
    """mtf-exit-1 (owner 29 Dec 2026: "entry exit on another … any time frame"): a candle of the exit's own timeframe that closed
    at `at` (after the entry) closed against the trade past its line: the library EMA(period) of that timeframe, or the last
    swing low (a buy) / high (a sell) of that timeframe's candles confirmed before it."""
    tf = TF_MIN[p.get("tf") or D.ir.get("tf", "15m")]
    if (at - t_in) < tf * MIN:
        return False
    if p.get("line", "ema") == "ema":
        rows, idx = _ema_day(D, tf, int(p.get("period", 20)))
        i = idx.get(at - tf * MIN)
        if i is None or rows[i][2] is None:
            return False
        c = float(rows[i][1][3])
        return (c - float(rows[i][2])) * sg < 0
    t0 = at - tf * MIN
    bars = [c for x in grid(t0 - 40 * tf * MIN, at, tf, D.tz, D.hours) if (c := candle(D.f, x, tf, D.hours))]
    if len(bars) < 8:
        return False
    sh, sl = swing_points(bars[:-1], 3)
    lvl = (bars[sl[-1]][2] if sl else None) if sg == 1 else (bars[sh[-1]][1] if sh else None)
    return lvl is not None and (float(bars[-1][3]) - float(lvl)) * sg < 0


KEEP_BACK_MS = DAY_MS  # an open trade is kept as it stood a day ago: a minute that is stored late still counts


def _follow(D: Day, p: dict) -> dict:
    """The trade from its fill (or from where it was kept, `at` / `cur` / `half_px`) to its exit, minute by minute. p = plain
    numbers, so an open trade can be saved and followed on after a restart: row["kept"]."""
    ir, f, sg, tf, t_in, risk, t_exit = D.ir, D.f, p["sg"], p["tf"], p["entry_ms"], p["risk"], p["t_exit"]
    px0, stop0, target0 = p["px"], p["stop"], p["target"]
    hold = held_position(ir)
    flip = any(b.get("block") == "signal_flip" for b in ir.get("exit") or [])
    mg = {b["params"]["kind"]: b["params"] for b in ir.get("manage") or []}
    trail_tf = TF_MIN.get((mg.get("trail_atr") or {}).get("tf") or "", tf)  # mtf-exit-1: an ATR trail on its own candles
    cx = next((b["params"] for b in ir.get("exit") or [] if b.get("block") == "candle_exit"), None)  # mtf-exit-1
    t, cur, half_px, shift, out, kept = p.get("at", t_in), p.get("cur", stop0), p.get("half_px"), p.get("shift", 0.0), None, None
    rolled, n_rolls = p.get("rolled", 0), p.get("n_rolls", 0)
    last = _STORE.last if _STORE is not None else max(f)
    long = long_trade(ir)
    ahead = [r for r in rolls(ir, t, min(t_exit, last)) if r[0] > t] if long and (stop0 is not None or target0 is not None or flip) else []
    px, stop, target = px0 + shift, None if stop0 is None else stop0 + shift, None if target0 is None else target0 + shift
    keep_at = D.live_last - KEEP_BACK_MS if D.live_last is not None else None
    while t < t_exit and t <= last:
        if keep_at is not None and kept is None and t > keep_at:
            kept = {"at": t, "cur": cur, "half_px": half_px, "shift": shift, "rolled": rolled, "n_rolls": n_rolls}
        while ahead and t >= ahead[0][0]:  # the chart moved to the next future: every price of the trade moves with it
            rolled, d = ahead.pop(0)
            n_rolls += 1
            shift, px = shift + d, px + d
            stop, target, cur, half_px = (None if v is None else v + d for v in (stop, target, cur, half_px))
        b = f.get(t) if D.hours != "nse" or _nse_trades(t) else None
        if b:
            if cur is not None and ((b[2] <= cur) if sg == 1 else (b[1] >= cur)):
                gap = b[0] if t != t_in and (b[0] - cur) * sg < 0 else cur
                out = (t, gap, "stop" if cur == stop else "managed stop")
                break
            if target is not None and ((b[1] >= target) if sg == 1 else (b[2] <= target)):
                out = (t, target, "target")
                break
            if flip and t + MIN < t_exit and (t + MIN) in f and flipped(later_day(D, t + MIN) if long else D, t + MIN):  # out at the next minute's open
                out = (t + MIN, f[t + MIN][0], "flip")
                break
            if cx and t + MIN < t_exit and (t + MIN) in f and candle_exit_hit(later_day(D, t + MIN) if long else D, cx, t + MIN, sg, t_in):
                out = (t + MIN, f[t + MIN][0], "candle close")  # out at the next minute's open
                break
            best = (b[1] - px) if sg == 1 else (px - b[2])
            if risk is None:
                t += MIN
                continue
            if "breakeven" in mg and best >= float(mg["breakeven"]["at_r"]) * risk and (cur - px) * sg < 0:
                cur = px
            if "half_off" in mg and half_px is None and best >= float(mg["half_off"]["at_r"]) * risk:
                half_px = px + sg * float(mg["half_off"]["at_r"]) * risk
            if ("trail_atr" in mg or "trail_swing" in mg) and (t + MIN - t_in) % ((trail_tf if "trail_atr" in mg else tf) * MIN) == 0:
                if "trail_atr" in mg:
                    a = atr(f, t + MIN, trail_tf, D.tz, 14, D.hours)
                    lvl = None if a is None else ((b[3] - float(mg["trail_atr"]["atr_mult"]) * a) if sg == 1 else
                                                  (b[3] + float(mg["trail_atr"]["atr_mult"]) * a))
                else:
                    ttf = TF_MIN[mg["trail_swing"].get("tf") or ir.get("tf", "15m")]
                    bars = [c for x in grid(max(t_in - 20 * ttf * MIN, rolled), t + MIN, ttf, D.tz, D.hours) if (c := candle(f, x, ttf, D.hours))]
                    sh, sl = swing_points(bars, 3)
                    lvl = (bars[sl[-1]][2] if sl else None) if sg == 1 else (bars[sh[-1]][1] if sh else None)
                if lvl is not None and (lvl - cur) * sg > 0:
                    cur = lvl
        t += MIN
    row = {"side": "long" if sg == 1 else "short", "entry_ms": t_in, "exit_ms": None, "conf_ms": p["conf_ms"],
           "entry": f"{px0:.4f}", "stop": None if stop0 is None else f"{stop0:.4f}", "target": None if target0 is None else f"{target0:.4f}",
           **({"level": p["level"]} if p.get("level") else {})}
    if out is None and (D.live_last is not None and t_exit > D.live_last or (hold or long) and _STORE is not None and datetime.fromtimestamp((t_exit - 1) / 1000, D.tz).date()
                        > datetime.fromtimestamp(_STORE.last / 1000, D.tz).date()):  # paper: still open; a held one: the data ends first
        return {**row, "exit": None, "exit_kind": None, "status": "open", "net_pts": None, "skipped": False,
                "stop_now": None if cur is None else f"{cur:.4f}", **({"kept": {**p, **(kept or {})}} if D.live_last is not None else {})}
    if out is None:
        last_in = max((x for x in range(t_in, t_exit, MIN) if x in f), default=t_in)
        out = (t_exit if t_exit in f else last_in, f[t_exit][0] if t_exit in f else f[last_in][3], p["why"])
    t_out, xp, why = out
    if half_px is not None:
        xp = (xp + half_px) / 2
    gross = (xp - px) * sg
    return {**row, "exit_ms": t_out + MIN, "exit": f"{xp:.4f}", "exit_kind": why, "status": "win" if gross > 0 else "loss", "net_pts": f"{gross:.4f}",
            "skipped": False, **({"roll_pts": round(shift, 4), "rolls": n_rolls} if n_rolls else {})}  # entry and exit are of two contracts: roll_pts is the jump between them


def resume(ir: dict, kept: dict, minutes: dict, expiries=None) -> dict:
    """A saved open paper trade followed on over the newest minutes (they reach back to kept["at"], or to the fill): its row as past_ir(live=True)
    gives it. Its entry, stop and target are the ones it opened with, never found again."""
    global _STORE, _EXPIRIES
    from bots.tradegenome_sentinel.strategies import features
    st = features.Store(minutes)
    prev, prev_x, _STORE, _EXPIRIES = _STORE, _EXPIRIES, st, expiries
    try:
        tz = ZoneInfo(ir["tz"])
        D = Day(st.f, datetime.fromtimestamp(kept["entry_ms"] / 1000, tz).date(), ir)
        D.live_last, D.dir, D.signal_tf, D.t = st.last, kept["sg"], kept["tf"], kept["conf_ms"]
        return _follow(D, kept)
    finally:
        _STORE, _EXPIRIES = prev, prev_x


EVENT_BLOCKS = ("candle", "break", "sweep", "structure_shift", "fvg", "ema", "candle_pair", "rsi", "ema_cross", "macd_cross", "supertrend_flip", "bands_break", "trend_line", "structure", "level", "candle_shape", "zone")


def on_tf(ir: dict, tf: str) -> dict:
    """The same rule on another chart: every candle-making (event) step and the signal timeframe on `tf`; window steps
    (box, trend, pullback) keep their clock windows and their own candles."""
    r = json.loads(json.dumps(ir))
    r["tf"] = tf
    for s in r["setup"]:
        if s["block"] in EVENT_BLOCKS:
            p = s.setdefault("params", {})
            if "tfs" in p:
                p["tfs"] = [tf] + [x for x in p["tfs"][1:] if TF_MIN.get(x, 0) > TF_MIN[tf]]
            else:
                p["tf"] = tf
    return r


def net_r_after_fees(x: dict, ir: dict) -> float:
    """A closed trade's R after the bench's fees (strategies/bench.py), the schema's measure of a loss."""
    from bots.tradegenome_sentinel.strategies import bench
    if x.get("stop") is None:  # option legs without a chart stop: R comes from the position (options/position.py)
        return 0.0
    e, s_, xp = float(x["entry"]), float(x["stop"]), float(x["exit"])
    risk = abs(e - s_)
    if risk <= 0:
        return 0.0
    mk = market_of(ir)
    sg = 1 if x["side"] == "long" else -1
    return (sg * (xp - float(x.get("roll_pts") or 0) - e) - (1 + int(x.get("rolls") or 0)) * bench.cost_pts(mk, e, xp, sg)) / risk


def _next_from(D: Day, x: dict | None, ir: dict) -> int:
    """The day's next start closes later than this: the last exit (plus the wait after a stop-out, owner 21 Dec 2026), or, with
    no trade, the end of the order that never filled, or the start that could not be traded."""
    if x is None:
        return D.expired or D.t
    wait = (ir.get("day_limits") or {}).get("wait_after_stop_min") if x.get("exit_kind") == "stop" else 0
    return x["exit_ms"] + int(wait or 0) * MIN


def run_day(f: dict, d: date, ir: dict, live_last: int | None = None, day_cache: dict | None = None, after: int | None = None) -> list[dict]:
    """The day's trades one after another (max_trades_per_day). day_limits (owner 15 Dec 2026, the 'after stop losses'
    piece): max_losses stops the day after that many losing trades, max_loss_r once the day's trades have lost that many R
    after fees in total (one trade's risk = 1R: "Lost 3 × your risk today"), max_wins after that many winning ones (net R > 0 after
    fees; owner 29 Dec 2026, video 84 "once 1:2 is hit, no more trades"), max_consecutive_losses after that many losses in a row (a
    win resets the count), after_losses {count, tf} moves the rest of the day to another chart. A loss = a trade that
    closed with net R < 0 after the bench's fees (a flat or winning trade resets the count in a row); a day stop wins
    over a switch. after: a start counts only when it closes later than this (a long trade that was still open). Only trades count: an order that never fills, or a start that cannot be traded, waits for the next start."""
    lim = ir.get("day_limits") or {}
    out, losses, wins, in_row, cur, cache = [], 0, 0, 0, ir, {}
    day_r = 0.0  # max_loss_r (owner 29 Dec 2026, "Lost 3 × your risk today"): the day's R after fees; one trade's risk is 1R
    switch = lim.get("after_losses") or {}
    if lim.get("skip_expiry") and expiry_today(Day(f, d, ir), lim["skip_expiry"]):
        return out
    while len(out) < int(ir.get("max_trades_per_day", 1)):
        D = Day(f, d, cur)
        # the day's EMA rows, true ranges and levels are the same for every rule and chart: shared through the store
        D.live_last, D.cache = live_last, (day_cache if day_cache is not None else cache.setdefault(id(cur), {}))
        ok = True
        for i, s in enumerate(cur["setup"]):
            D.after = after if i == 0 else None
            if after is not None:
                D.t = max(D.t or after, after)  # never before the last exit (a window step resets the clock otherwise)
            D.level_at = _step_start(D, s)
            if not SETUP[s["block"]](D, s):
                ok = False
                break
        if ok:
            nominal(D)
            _count("starts")
        if ok and D.t is not None and not way(D):  # no box said yes: wait for the next start that day (never the same one)
            if after is not None and D.t <= after:
                break
            after = D.t
            continue
        if not ok or D.dir is None:
            break
        if after is not None and D.t is not None and D.t <= after:
            break
        if lim.get("same_side") and out and D.dir != (1 if out[0]["side"] == "long" else -1):  # re-entry-1 (owner's video 2,
            after = D.t  # 30 Dec 2026: "if stopped out, re-enter … in the original direction"): the other way waits
            continue
        _count("passed")
        D.expired = None
        x = trade(D)
        if x is None:  # no trade, so it does not count as one of the day's (owner 25 Dec 2026): wait for the next start
            if D.t is None:
                break
            after = _next_from(D, x, cur)
            continue
        _count("trades")
        out.append(x)
        if x["status"] in ("pending", "open"):
            break
        after = _next_from(D, x, cur)
        net = net_r_after_fees(x, cur)
        day_r += net
        if lim.get("max_loss_r") and day_r <= -float(lim["max_loss_r"]):
            break
        if net < 0:
            losses, in_row = losses + 1, in_row + 1
        else:  # a win or a flat trade resets the count in a row
            in_row = 0
            wins += net > 0
        if lim.get("max_wins") and wins >= int(lim["max_wins"]):
            break
        if lim.get("max_losses") and losses >= int(lim["max_losses"]):
            break
        if lim.get("max_consecutive_losses") and in_row >= int(lim["max_consecutive_losses"]):
            break
        if switch.get("tf") and switch.get("count") and losses == int(switch["count"]) and cur is ir:
            cur = on_tf(ir, switch["tf"])
    return out


def with_settings(ir: dict, s: dict | None) -> dict:
    """A 'still fails if' variant: {"setup[1].window.to": "10:00", "target.params.kind": "level", ...}."""
    if not s:
        return ir
    r = json.loads(json.dumps(ir))
    for path, v in s.items():
        parts = [int(x) if x.isdigit() else x for x in re.split(r"[.\[\]]+", path) if x]
        cur = r
        for k in parts[:-1]:
            cur = cur[k]
        cur[parts[-1]] = v
    return r


def past_ir(ir: dict, minutes: dict, since_ms: int | None = None, s: dict | None = None, live: bool = False,
            store=None, positions: bool = False, expiries=None, after: int | None = None) -> dict:
    """Every day's trades on the given minutes, in the engines' past() shape. live: the minutes end now (paper), so an
    order still in time is "pending" and a trade before its exit is "open" (never closed at the last minute).
    store: a features.Store of these minutes shared with other rules (past_irs); none = this rule's own.
    expiries: day -> the option chain's listed expiries, for the only-if 'expiry_day' check (the option tests pass it).
    after: starts count only when they close later than this (paper: the last long trade's exit)."""
    global _STORE, _EXPIRIES
    if coverage(ir, positions):
        raise NeedsPerson("; ".join(coverage(ir, positions)))
    if not minutes and store is None:
        return {"setups": []}
    from bots.tradegenome_sentinel.strategies import features
    st = store or features.Store(minutes)
    if not st.f:
        return {"setups": []}
    r = with_settings(ir, s)
    tz = ZoneInfo(r["tz"])
    days = {DAYS[x] for x in r["days"]}
    f = st.f
    d = datetime.fromtimestamp(max(st.first, since_ms or 0) / 1000, tz).date()
    last = datetime.fromtimestamp(st.last / 1000, tz).date() + timedelta(days=1)  # the trading day that began this evening
    st.funnel = {}  # this rule's own count, also when rules share the store (past_irs)
    st.first_day = d.isoformat()  # the first day tested: short EMA history from here on is the warm-up (short_history)
    out = []  # a held position (held_position) lists every day it could start: only its prices say when it closed (options/position.waits)
    one = long_trade(r) and not (r.get("position") or {}).get("legs")
    prev, _STORE = _STORE, st
    prev_x, _EXPIRIES = _EXPIRIES, expiries
    try:
        while d <= last:
            if d.weekday() in days:
                _count("days")
                got = run_day(f, d, r, st.last if live else None, day_cache=st.day((d, r["tz"])))
                if after is not None and got and got[0]["conf_ms"] <= after:  # that start came while the last trade was still open
                    got = run_day(f, d, r, st.last if live else None, day_cache=st.day((d, r["tz"])), after=after)
                out += got
                if one and got and got[-1]["status"] != "pending":  # a chart trade of any length: the next start is one after its exit
                    if got[-1]["exit_ms"] is None:
                        break
                    after = got[-1]["exit_ms"]
                    d = max(d, datetime.fromtimestamp(after / 1000, tz).date() - timedelta(days=1))
            d += timedelta(days=1)
    finally:
        _STORE, _EXPIRIES = prev, prev_x
    return {"setups": out, "short_ema": short_history(st), "funnel": funnel(st)}


def past_irs(irs: list[dict], minutes: dict, since_ms: int | None = None, live: bool = False) -> list[dict]:
    """Many rules (a video's readings, a parameter grid) on one market's minutes in one pass: the minutes are converted
    once and every candle, EMA row and level is computed once for all of them (SB-4 P2). Same answers as past_ir one by
    one. A rule this evaluator cannot run gives {"error": ...} instead of stopping the others."""
    from bots.tradegenome_sentinel.strategies import features
    st = features.Store(minutes)
    out = []
    for ir in irs:
        try:
            out.append(past_ir(ir, minutes, since_ms=since_ms, live=live, store=st))
        except NeedsPerson as e:
            out.append({"setups": [], "error": str(e)})
    return out


SECOND = {"xau": "xag", "xag": "xau", "cl": "natgas", "natgas": "cl", "btc": "eth", "eth": "btc"}


def registry_entries(folder: Path | None = None, taken: set[str] | None = None) -> list[dict]:
    """Approved rule versions as registry-shaped strategies (the newest version per key), for the bench and the
    publisher: engine "ir:<version_id>", status "testing" until the bench has a result. A key already in
    strategies/registry.json is left to that entry."""
    by_key: dict[str, dict] = {}
    for p in sorted((folder or FOLDER).glob("*.v*.json")):
        try:
            e = json.loads(p.read_text(encoding="utf-8"))
        except (OSError, ValueError):
            continue
        ir = e.get("ir") or {}
        k = ir.get("key")
        if k and (k not in by_key or int(e["version_id"]) > int(by_key[k]["version_id"])):
            by_key[k] = e
    return [entry_of(e) for k, e in sorted(by_key.items()) if k not in (taken or set())]


def entry_of(e: dict) -> dict:
    """One approved export as a registry-shaped strategy (engine "ir:<version_id>")."""
    from bots.tradegenome_sentinel.strategies import bench
    ir = e["ir"]
    k = ir["key"]
    mk = market_of(ir)
    if e.get("sheet"):  # the bench owns the costs: Laravel's {fee_pct} / {slip_pct} filled per market tested
        e = {**e, "sheet": {**e["sheet"], "values": {m: {"fee_pct": f"{bench.fee_rate(m) * 100:g}", "slip_pct": f"{bench.SLIP * 100:g}"}
                                                     for m in (mk, SECOND.get(mk)) if m}}}
    src = ir.get("source") or {}
    return {"id": k, "name": ir["name"], "version": f"ir{e['version_id']}", "timeframe": ir.get("tf", "").upper(),
            "engine": f"ir:{e['version_id']}", "idea": (e.get("sheet") or {}).get("idea") or "",
            "source": {"title": src.get("title") or ir["name"], "by": src.get("creator"), "url": src.get("url")} if src.get("url") else None,
            "sheet": e.get("sheet"), "request_id": e.get("request_id"), "ir_hash": e.get("ir_hash"),
            # public only when a visitor's request asked for it (the Truth Lab queue) or the owner marked it public; a
            # builder rule is the owner's own and stays private (owner 11 Dec 2026: nothing public without his "publish")
            "public": bool(e["public"]) if "public" in e else e.get("request_id") is not None,
            "history": [{"version": f"ir{e['version_id']}", "date": str(e.get("approved_at", ""))[:10],
                         "change": "Rules approved from the request's draft", "credit": f"Request #{e['request_id']}" if e.get("request_id") else None}],
            "markets": {mk: {"status": "testing", "request_id": e.get("request_id"), "bench": {"second": SECOND.get(mk)}}},
            "evidence": []}


def on_market(ir: dict, market: str | None) -> dict:
    """The rule as tested on `market` (a Sentinel or vocabulary key): its own market otherwise."""
    if not market or market_of(ir) == MARKET.get(market, market):
        return ir
    back = {v: k for k, v in MARKET.items()}
    return {**ir, "market": back.get(market, market)}


def engine(version_id: int | str, folder: Path | None = None):
    """The bench engine for registry engine "ir:<version_id>"."""
    return engine_of(load(version_id, folder))


def engine_of(exp: dict) -> types.SimpleNamespace:
    """The bench engine of one export, read from its folder or handed in (a single-change check is in no folder)."""
    ir = exp["ir"]
    # a test on another market (owner 23 Dec 2026, "same rule on another market") reads that market's own levels
    return types.SimpleNamespace(past=lambda minutes, since_ms=None, market=None, s=None: past_ir(on_market(ir, market), minutes, since_ms, s),
                                 export=exp, ir=ir, warm_days=warm_days(ir))


# ---- the Story view (doc 89 / doc 102: only the strategy's numbered steps) --------------------------------------------

def _label(block: str) -> str:
    try:
        return json.loads(VOCAB.read_text(encoding="utf-8"))["blocks"][block]["label"]
    except (OSError, ValueError, KeyError):
        return block.replace("_", " ").capitalize()


def _step_start(D: Day, s: dict) -> int | None:
    """When a step starts looking (its window's start, else the step before's time): 'previous' levels end by then."""
    try:
        if s.get("window") or (s.get("within_bars") and D.t is not None):
            lo = D.window(s, 1)[0]
            return max(lo, D.t) if (D.t is not None and not s.get("window")) else lo
    except NeedsPerson:
        pass
    return D.t


def _session_name(sid: str) -> str:
    from bots.tradegenome_sentinel import session_catalog
    try:
        return session_catalog.named_window(sid)["name"]
    except StopIteration:
        return sid


IST = ZoneInfo("Asia/Kolkata")


def _mark(out: dict, name: str, a: int | None, b: int, hi: float, lo: float, until: int) -> None:
    """A marked level on the Story chart (owner 18 Dec 2026: "in chart we can see those marks when market moves"): the
    session as a named box that appears once the session has ended (show_ms, so Play never shows a range before it is
    known), then its high and low as named lines from there on while the market moves (to `until`)."""
    if a is not None:
        out["boxes"].append({"from_ms": a, "to_ms": b, "show_ms": b, "high": hi, "low": lo, "label": name,
                             "tip": f"{name}: high {hi:g}, low {lo:g}"})
    if hi == lo:  # a one-price mark (an open line, a round number): one named line
        out["lines"].append({"kind": "level", "points": [[b, hi], [until, hi]], "label": f"{name} {hi:g}", "dash": True, "tip": f"{name} {hi:g}"})
        return
    out["lines"] += [{"kind": "level", "points": [[b, hi], [until, hi]], "label": f"{name} high {hi:g}", "dash": True,
                      "tip": f"{name} high {hi:g}"},
                     {"kind": "level", "points": [[b, lo], [until, lo]], "label": f"{name} low {lo:g}", "dash": True,
                      "tip": f"{name} low {lo:g}"}]


def _hm(ms: int, tz: ZoneInfo) -> str:
    return datetime.fromtimestamp(ms / 1000, tz).strftime("%H:%M")


def _story_day(ir: dict, f: dict, d, conf_ms: int):
    """(Day, trade, steps done) of the day-d trade whose signal closed at conf_ms, or None."""
    after, cache = None, {}
    while after is None or after < conf_ms:  # starts a box said no to do not use up the day's trades
        D = Day(f, d, ir)
        D.live_last, D.cache = max(f), cache
        done = []
        for i, s in enumerate(ir["setup"]):
            D.after = after if i == 0 else None
            if after is not None:  # as run_day: never before the last exit (a window step resets the clock otherwise)
                D.t = max(D.t or after, after)
            D.level_at = _step_start(D, s)
            if not SETUP[s["block"]](D, s):
                return None
            done.append((s, D.t))
        nominal(D)
        if D.t is not None and not way(D):  # as run_day: no box said yes, so the day waits for its next start
            if after is not None and D.t <= after:
                return None
            after = D.t
            continue
        x = trade(D)
        if D.t == conf_ms:
            break
        if D.t is None or (x is not None and x.get("exit_ms") is None and not long_trade(ir)) or (after is not None and D.t <= after):
            return None
        after = D.t if x is not None and long_trade(ir) else _next_from(D, x, ir)  # an earlier start of a long rule was passed over: one was still open
    else:
        return None
    return D, x, done


def price_words(ir: dict):
    """A price in the market's own format (config/markets.json › display_decimals, the chart's), 2 decimals if unknown."""
    from bots.tradegenome_sentinel import markets
    mk = market_of(ir)
    dp = markets.get(mk).dp if mk in markets.keys() else 2
    return lambda v: f"{float(v):.{dp}f}"


def _days(out: dict) -> None:
    """A trade over more than one IST day names the day of every step ("Fri 18 Dec · 08:59", the Story view's x.when),
    so a Monday exit never reads as if it came before Friday's entry."""
    ms = [int(x["ms"]) for x in out["steps"] if x.get("ms") is not None]
    if not ms or len({datetime.fromtimestamp(m / 1000, IST).date() for m in ms}) < 2:
        return
    for x in out["steps"]:
        if x.get("ms") is not None:
            x["when"] = datetime.fromtimestamp(int(x["ms"]) / 1000, IST).strftime("%a %d %b · %H:%M")


def _grid_words(D: Day) -> dict:
    """Where the chart's candles start, as ms after 00:00 UTC, so a story's chart draws the candles the rule read (grid):
    grid_ms for intraday candles, day_ms for daily ones."""
    if D.hours in INDIA:
        at = (_india_day(D.hours)[0] - IST_MS) % DAY_MS
        return {"grid_ms": at, "day_ms": at}
    day0 = datetime(D.d.year, D.d.month, D.d.day, 18, tzinfo=ZoneInfo("America/New_York"))
    return {"grid_ms": 0, "day_ms": int(day0.timestamp() * 1000) % DAY_MS}


def _tf_name(tfm: int) -> str:
    """A story's timeframe as the chart names it (1M … 15M, 1H, 4H), so it opens on the rule's own timeframe."""
    if tfm == DAY_MIN:
        return "1D"
    return f"{tfm // 60}H" if tfm >= 60 and tfm % 60 == 0 else f"{tfm}M"


def story(ir: dict, minutes: dict, conf_ms: int, kind: str = "irpaper", key: str = "", price=None, words: dict | None = None, expiries=None) -> dict | None:
    """The story of the trade whose signal candle closed at conf_ms: each setup step where it was decided, the order,
    the trade and the result, on the IR's signal timeframe (shape of the engines' story(), alerts/story_phases).
    price: for a rule with option legs, x -> its priced position (options/position.run on the stored chain); the story
    then tells the legs opened, any leg stopped, and the result in rupees after charges, not the chart's order.
    words: step id -> the builder's own plain sentence for that start (Laravel IrRenderer::plainStart, the one writer),
    told in its step instead of the block's label.
    expiries: as past_ir (a held position needs the chain's expiries to know its last day)."""
    global _EXPIRIES
    if not minutes:
        return None
    f = {int(t): tuple(float(x) for x in v) for t, v in minutes.items()}
    tz = ZoneInfo(ir["tz"])
    c_day = datetime.fromtimestamp(conf_ms / 1000, tz).date()
    found, prev_x, _EXPIRIES = None, _EXPIRIES, expiries
    try:
        for d in (c_day, c_day - timedelta(days=1), c_day + timedelta(days=1)):  # sessions cross midnight; a trading day starts the evening before
            found = _story_day(ir, f, d, conf_ms)  # a session window may run past midnight: the trade can belong to the day before
            if found is not None:
                break
    finally:
        _EXPIRIES = prev_x
    if found is None:
        return None
    D, x, done = found
    if x is None:
        return None
    tfm = D.signal_tf
    sd = D.dir
    px = price_words(ir)
    first = min([at for _, at in done] + [m["start_ms"] for s_, _ in done for m in (D.out.get(s_["id"]) or {}).get("marks") or [] if m.get("start_ms") is not None]) - (2 * 3600_000 if tfm < 240 else 4 * DAY_MS)  # 4H / 1D: some candles before it, over a weekend too
    end = x.get("exit_ms") or max(f)
    until = end + 3600_000  # marked levels stay on the chart while the market moves, through the trade and after it
    out = {"strategy": kind, "name": ir["name"], "side": "long" if sd == 1 else "short", "tf": _tf_name(tfm), "tf_ms": tfm * MIN, **_grid_words(D),
           "key": key, "head": f"{'BUY' if sd == 1 else 'SELL'} · {ir['name']}", "frame": {"from_ms": first, "to_ms": end},
           "lines": [], "touches": [], "candles": [], "series": [], "levels": [], "path": [], "checks": [], "facts": [], "now": None,
           "steps": [], "boxes": []}
    city = ir["tz"].split("/")[-1].replace("_", " ")
    for s, at in done:
        o = D.out.get(s["id"]) or {}
        w = s.get("window") or {}
        all_day = w.get("from") == "00:00" and w.get("to") in ("23:59", "24:00") and not w.get("session")
        if w:
            lo_ms, hi_ms = D.window(s, tfm)
        if w and not all_day:
            text = (f"{'After: ' if w.get('part') == 'after' else ''}{_session_name(w['session'])} " if w.get("session") else "") + (f"{_hm(lo_ms, IST)}–{_hm(hi_ms, IST)} IST" if ir["tz"] == "Asia/Kolkata" else f"{_hm(lo_ms, tz)}–{_hm(hi_ms, tz)} {ir['tz'].split('/')[-1].replace('_', ' ')} ({_hm(lo_ms, IST)}–{_hm(hi_ms, IST)} IST)")
        else:
            text = ""
        if s["block"] == "at_time":  # a moment, not a range: its clock time, nothing marked on the chart
            text = f"{_hm(at, tz)} {city} ({_hm(at, IST)} IST)" if ir["tz"] != "Asia/Kolkata" else f"{_hm(at, IST)} IST"
        elif "high" in o and w:
            _mark(out, _session_name(w["session"]) if w.get("session") else _label(s["block"]), lo_ms, hi_ms, o["high"], o["low"], until)
            text += f": high {o['high']:g}, low {o['low']:g}"
        for m in o.get("marks") or []:  # each marked level drawn with its own name (owner 18 Dec 2026)
            if "grid" in m:  # round numbers: only the one a later step used is drawn
                if o.get("used", "").startswith("round number"):
                    lv = float(o["used"].split()[-1])
                    _mark(out, "round number", None, first, lv, lv, until)
                continue
            _mark(out, m["name"], m.get("start_ms"), m["from_ms"] if m.get("start_ms") is not None else first, m["high"], m["low"], until)
            when = "" if m.get("start_ms") is None else f" {_hm(m['start_ms'], tz)}–{_hm(m['from_ms'], tz)} {city} ({_hm(m['start_ms'], IST)}–{_hm(m['from_ms'], IST)} IST)" if m.get("start_ms") is not None else ""
            if "grid" in m:
                continue
            text += ("; " if text else "") + (f"{m['name']} {m['high']:g}" if m["high"] == m["low"] else f"{m['name']}{when}: high {m['high']:g}, low {m['low']:g}")
        if o.get("level_name"):
            text += ("; " if text else "") + f"at {_the(o['level_name'])}"
        if o.get("direction"):
            text += f" → {'up' if o['direction'] == 1 else 'down'}"
        said = (words or {}).get(s["id"])
        # the builder's own sentence is the rule, the same for every trade: kept beside the step; the step tells what happened
        # in THIS trade (owner 30 Dec 2026: a Story teaches why it worked or failed, fixed rules belong on the Strategy page)
        if said and text.strip().startswith("→"):
            text = ""  # only the direction: the trade's side says it
        out["steps"].append({"ms": at, "tf": _tf_name(tfm), "step": _label(s["block"]), "text": text.strip(), **({"rule": said} if said else {})})
    _indicator_story(out, D, done, first, until)
    _trend_line_story(out, D, done, px)
    _structure_story(out, D, done, px)
    _zone_story(out, D, done, until, px)
    _level_story(out, D, done, until, px)
    _candle_story(out, D, done, until, px)
    for told in out["steps"]:
        told["text"] = told["text"] or told.get("rule") or ""  # nothing found to tell: the rule's sentence
    from bots.tradegenome_sentinel.strategies import levels as _levels
    named = {v.partition(".")[0] for b in [*ir["setup"], ir["entry"], ir["stop"], ir["target"]]
             for v in (b.get("params") or {}).values() if isinstance(v, str) and v.startswith("lvl:")}
    for base in sorted(named):  # a global level the rule uses: drawn across the story as a named line
        lv = D.level(base)
        if lv:
            nm = _levels.words(base).removeprefix("the ")
            _mark(out, nm, None, first, lv["high"], lv["low"], until)
    if price is not None and (ir.get("position") or {}).get("instrument") == "options":
        _legs_story(out, ir, x, price(x), tfm, tz, f)
        _days(out)
        from bots.tradegenome_sentinel.alerts import story_phases
        return story_phases.apply(out)
    out["steps"].append({"ms": conf_ms, "tf": _tf_name(tfm), "step": "Order placed",
                         "text": f"{x.get('order', ir['entry']['params']['type'])} at {px(x['entry'])}" + (f", SL {px(x['stop'])}" if x.get("stop") else "")
                         + (f", TP {px(x['target'])}" if x.get("target") else "")})
    lv_from = x.get("entry_ms") or conf_ms
    for kind_, k, name in (("entry", "entry", "Entry"), ("sl", "stop", "SL"), ("tp", "target", "TP")):
        if x.get(k):
            out["levels"].append({"kind": kind_, "price": float(x[k]), "from_ms": lv_from, "to_ms": end, "label": f"{name} {px(x[k])}"})
    if x.get("entry_ms"):
        out["steps"].append({"ms": x["entry_ms"], "tf": _tf_name(tfm), "step": "In the trade", "text": f"entry {px(x['entry'])} at {_hm(x['entry_ms'], tz)} {ir['tz'].split('/')[-1].replace('_', ' ')} ({_hm(x['entry_ms'], IST)} IST)"})
    if x.get("exit_ms"):
        out["steps"].append({"ms": x["exit_ms"] - MIN, "tf": _tf_name(tfm), "step": "Result",
                             "text": f"{x['exit_kind']} at {px(x['exit'])} ({x['status']}, before fees)"})
        out["levels"].append({"kind": "exit", "price": float(x["exit"]), "from_ms": x["exit_ms"] - MIN, "to_ms": x["exit_ms"] + 6 * tfm * MIN,
                              "label": f"Exit {px(x['exit'])}"})
    _days(out)
    from bots.tradegenome_sentinel.alerts import story_phases
    return story_phases.apply(out)


# ---- the rule's own indicators in its story (owner 24 Dec 2026, "Yes, build it" on the picture) ------------------------
# Lines on the price axis (EMA, SMA, Supertrend, bands), one small panel each for MACD / RSI / ADX, and the values that
# decided each step written in it. Read from the day's cached rows (the same library numbers as the test): no new maths.

_PRICE_TONES = ("chart-violet", "chart-sky", "chart-pink", "hold")


def _tf_of(D: Day, b: dict) -> int:
    p = b.get("params") or {}
    blk = b["block"]
    if blk in ("rsi", "rsi_level", "rsi_band"):
        return TF_MIN[p.get("tf") or "1h"]
    if blk in LIB_CHECKS:
        return TF_MIN[p.get("tf") or LIB_TF.get(blk, "15m")]
    if blk in ("ema", "ema_cross"):
        return TF_MIN[p.get("tf") or D.ir.get("tf") or "15m"]
    return TF_MIN[p.get("tf") or "15m"]


def _tf_words(tf: int) -> str:
    return f"{tf // 60}-hour" if tf % 60 == 0 else f"{tf}-minute"


def _at(D: Day, rows: list, at: int, tf: int):
    j = _closed_row(rows, None, at, tf)
    return None if j is None else rows[j]


def _rel(a: float, b: float) -> str:
    return "above" if a > b else "below" if a < b else "at"


def _ind_words(D: Day, b: dict, at: int) -> str | None:
    """The values a block read at `at` (the closed candle of its own timeframe), in words, or None when it reads none."""
    p, blk, tf = b.get("params") or {}, b["block"], _tf_of(D, b)
    _n = price_words(D.ir)
    if blk in ("ema", "price_vs_ema") and p.get("period"):
        r = _at(D, _ema_day(D, tf, int(p["period"]))[0], at, tf)
        return None if not r or r[2] is None else f"close {_n(r[1][3])} {_rel(r[1][3], r[2])} EMA {p['period']} {_n(r[2])}"
    if blk in ("ema_cross", "ema_pair", "price_between_emas"):
        a, c = _at(D, _ema_day(D, tf, int(p["fast"]))[0], at, tf), _at(D, _ema_day(D, tf, int(p["slow"]))[0], at, tf)
        if not a or not c or a[2] is None or c[2] is None:
            return None
        if blk == "price_between_emas":
            return f"close {_n(a[1][3])} between EMA {p['fast']} {_n(a[2])} and EMA {p['slow']} {_n(c[2])}"
        return f"EMA {p['fast']} {_n(a[2])} {_rel(a[2], c[2])} EMA {p['slow']} {_n(c[2])}"
    if blk in ("rsi", "rsi_level", "rsi_band"):
        r = _at(D, _rsi_day(D, tf, int(p.get("period", 14)))[0], at, tf)
        return None if not r or r[2] is None else f"RSI {p.get('period', 14)} {r[2]:.1f}"
    if blk == "atr_level":
        a = atr(D.f, at, tf, D.tz, int(p.get("period", 14)), D.hours)
        return None if a is None else f"ATR {p.get('period', 14)} {_n(a)}"
    if blk == "level":
        o = D.out.get(b.get("id")) or {}
        return None if "level_event" not in o else f"close {_n(o['candle'][3])} {_rel(o['candle'][3], o['line'])} the level {_n(o['line'])}"
    if blk == "bias_side":  # bias-tfs-1: the bias and each voting timeframe's label at the start
        from bots.tradegenome_sentinel.marks import bias
        got = bias.decide_at(market_of(D.ir), at, bias_frames(D, p), p.get("agree", "majority"))
        if got is None:
            return None
        b = bias_read(D, p, at)
        word = {"trending_up": "up", "trending_down": "down", "transition_up": "turning up", "transition_down": "turning down", "ranging": "sideways"}
        tfs = ", ".join(f"{tf} {word.get(lab, lab or 'no label')}" for tf, lab in got["labels"].items())
        how = "not against" if p.get("mode") == "not_against" else "with"
        return f"bias {b} ({tfs}), {how} a {'buy' if D.dir == 1 else 'sell'}"
    if blk == "room_to_level":
        r = D.room
        if not r:
            return None
        need = "" if r["need"] is None else f", needed {r['need']:.1f}R"
        return (f"no level in the way{need}" if r["room"] is None
                else f"room {r['room']:.1f}R to {r['level']} at {_n(r['price'])}{need}")
    if blk == "volume_level":
        r = vol_ratio(D, p, at)
        return None if r is None else f"volume {r:.2f}× the average of the {int(p.get('period', 20))} {_tf_words(tf)} candles before it"
    if blk == "price_vs_vwap":
        got = vwap_now(D, tf, at)
        return None if got is None else f"close {_n(got[0])} {_rel(got[0], got[1])} the day's VWAP {_n(got[1])}"
    if blk == "candle_size":
        got = candle_size(D, p)
        return None if not got else f"the last {_tf_words(tf)} candle is {got[0] / got[1]:.2f} ATR tall"
    if blk == "session_move":
        m = session_moved(D, p)
        name = _session_name(str((p.get("session") or [""])[0]).removeprefix("session:"))
        return None if not m else f"the last {name} went {'up' if m['move'] > 0 else 'down' if m['move'] < 0 else 'nowhere'}, {_n(m['open'])} to {_n(m['close'])}"
    if blk == "candle_side":
        r = _at(D, _side_events(D, tf, p["what"])[0], at, tf)
        side = _want(p["side"], D.dir)
        return None if not r else f"the last {_tf_words(tf)} candle is " + {"engulfing": "an engulfing candle", "rejection": "a rejection candle", "strong": "a strong candle",
                                                                        "inside_break": "a close past the big candle", "turn": "a rejection or engulfing candle", "bald": "a bald candle"}[p["what"]] + f" {'up' if side == 1 else 'down'}, close {_n(r[1][3])}"
    if blk in LIB_CHECKS:
        r = _at(D, _lib_day(D, blk, p, tf), at, tf)
        if not r or r[2] is None:
            return None
        v, c = r[2], float(r[1][3])
        if blk in ("macd_level", "macd_cross"):
            return f"MACD {v[0]:,.2f} {_rel(v[0], v[1])} its signal {v[1]:,.2f}"
        if blk in ("supertrend_side", "supertrend_flip"):
            return f"Supertrend {'up' if v[1] == 1 else 'down'}, its line at {_n(v[0])}"
        if blk == "trend_line_side":
            return f"close {_n(c)}, " + {1: "above a trend line under the lows", -1: "below a trend line over the highs"}.get(v["dir"], "no trend line to one side")
        if blk == "trend_line":
            e = next((x for x in v["events"] if x["kind"] == p.get("what", "break")), None)
            return None if e is None else f"close {_n(c)} {_rel(c, e['price'])} the trend line {_n(e['price'])} ({e['touches']} touches)"
        if blk == "structure_side":
            return {1: "the trend is up", -1: "the trend is down"}.get(v["dir"], "no clear trend") + f" on {_tf_words(tf)} candles"
        if blk == "structure":
            e = next((x for x in v["events"] if x["kind"] == p.get("what", FIRST_WAY[blk])), None)
            return None if e is None else f"close {_n(c)} {_rel(c, e['price'])} the last {'high' if e['side'] == 1 else 'low'} {_n(e['price'])}"
        if blk == "zone_side":
            low, high = ZONE_WORDS[p.get("zone", "sr_zone")]
            return {1: f"price is at {low}", -1: f"price is at {high}"}.get(v["dir"], "price is at no zone") + f" on {_tf_words(tf)} candles"
        if blk == "zone":
            e = next((x for x in v["events"] if x["kind"] == p.get("what", FIRST_WAY[blk])), None)
            return None if e is None else f"close {_n(c)}"
        if blk == "adx_level":
            return f"ADX {v[2]:.1f}"
        if blk in ("bands_side", "bands_break"):
            return f"close {_n(c)}, " + (f"above the upper band {_n(v[2])}" if c > v[2] else f"below the lower band {_n(v[0])}" if c < v[0] else f"inside the bands {_n(v[0])} – {_n(v[2])}")
        return f"close {_n(c)} {_rel(c, v)} SMA {p.get('period', 50)} {_n(v)}"
    return None


def _ind_draw(D: Day, b: dict, lo: int, hi: int, lines: dict, panels: dict) -> None:
    """Adds the block's price lines and panel (deduplicated by what they show) for candles closing in [lo, hi]."""
    p, blk, tf = b.get("params") or {}, b["block"], _tf_of(D, b)
    tw = _tf_words(tf)

    def pts(rows, val):
        return [[t + tf * MIN, round(float(y), 4)] for t, _, v in rows if v is not None and lo <= t + tf * MIN <= hi and (y := val(v)) is not None]

    def line(k, name, rows, val=lambda v: v):
        if k not in lines:
            lines[k] = {"name": name, "points": pts(rows, val)}

    if blk in ("ema", "price_vs_ema") and p.get("period"):
        line(("ema", tf, int(p["period"])), f"EMA {p['period']} ({tw})", _ema_day(D, tf, int(p["period"]))[0])
    elif blk in ("ema_cross", "ema_pair", "price_between_emas"):
        for n in (int(p["fast"]), int(p["slow"])):
            line(("ema", tf, n), f"EMA {n} ({tw})", _ema_day(D, tf, n)[0])
    elif blk in ("supertrend_side", "supertrend_flip"):
        line(("st", tf, p.get("period", 10), p.get("mult", 3)), f"Supertrend ({p.get('period', 10)}, {p.get('mult', 3)})", _lib_day(D, blk, p, tf), lambda v: v[0])
    elif blk in ("bands_side", "bands_break"):
        rows = _lib_day(D, blk, p, tf)
        nm = f"Bollinger ({p.get('period', 20)}, {p.get('std', 2)})"
        line(("bb+", tf, p.get("period", 20), p.get("std", 2)), f"{nm} upper", rows, lambda v: v[2])
        line(("bb-", tf, p.get("period", 20), p.get("std", 2)), f"{nm} lower", rows, lambda v: v[0])
    elif blk == "price_vs_sma":
        line(("sma", tf, p.get("period", 50)), f"SMA {p.get('period', 50)} ({tw})", _lib_day(D, blk, p, tf))
    elif blk in ("macd_level", "macd_cross"):
        k = ("macd", tf, p.get("fast", 12), p.get("slow", 26), p.get("signal", 9))
        if k not in panels:
            rows = _lib_day(D, blk, p, tf)
            panels[k] = {"kind": "prices", "title": f"MACD ({p.get('fast', 12)}, {p.get('slow', 26)}, {p.get('signal', 9)}) on {tw} candles",
                         "series": [{"name": "MACD line", "tone": "accent", "points": pts(rows, lambda v: v[0])},
                                    {"name": "Signal line", "tone": "ink-3", "dash": True, "points": pts(rows, lambda v: v[1])}]}
    elif blk in ("rsi", "rsi_level"):
        n = int(p.get("period", 14))
        k = ("rsi", tf, n)
        if k not in panels:
            panels[k] = {"kind": "prices", "title": f"RSI {n} on {tw} candles", "guides": [],
                         "series": [{"name": f"RSI {n}", "tone": "chart-violet", "points": pts(_rsi_day(D, tf, n)[0], lambda v: v)}]}
        lv = p.get("level") or p.get("above") or p.get("below")
        if lv is not None and all(g["v"] != float(lv) for g in panels[k]["guides"]):
            panels[k]["guides"].append({"v": float(lv), "label": f"{float(lv):g}"})
    elif blk == "adx_level":
        k = ("adx", tf, p.get("period", 14))
        if k not in panels:
            panels[k] = {"kind": "prices", "title": f"ADX {p.get('period', 14)} on {tw} candles", "guides": [],
                         "series": [{"name": f"ADX {p.get('period', 14)}", "tone": "chart-violet", "points": pts(_lib_day(D, blk, p, tf), lambda v: v[2])}]}
        if p.get("level") is not None and all(g["v"] != float(p["level"]) for g in panels[k]["guides"]):
            panels[k]["guides"].append({"v": float(p["level"]), "label": f"{float(p['level']):g}"})


def _indicator_story(out: dict, D: Day, done: list, first: int, until: int) -> None:
    """The rule's own indicators in its story: values in the start steps, a "Which way" line with every check's values,
    price lines on the chart and a panel per oscillator (owner 24 Dec 2026)."""
    keep_t, lines, panels = D.t, {}, {}
    try:
        for (s, at), step in zip(done, out["steps"]):
            w = _ind_words(D, s, at)
            if w:
                step["text"] = (step["text"] + "; " if step["text"] else "") + w
            _ind_draw(D, s, first, until, lines, panels)
        sd = D.dir
        boxes = [w for w in D.ir.get("ways") or [] if w.get("side") == {1: "long", -1: "short"}.get(sd)] + \
                [w for w in D.ir.get("ways") or [] if w.get("side") not in ("long", "short")]
        said = []
        for w in boxes:
            D.t = keep_t
            if not all(ONLY_IF[b["block"]](D, b.get("params") or {}) for b in w.get("all") or []):
                continue  # only the box that said yes is told
            for b in w.get("all") or []:
                v = _ind_words(D, b, keep_t)
                said.append(f"{v} ✓" if v else f"{_label(b['block'])} ✓")
                _ind_draw(D, b, first, until, lines, panels)
            break
        if said:
            out["steps"].append({"ms": keep_t, "tf": out["tf"], "step": "Which way", "text": f"{'buy' if sd == 1 else 'sell'}: " + "; ".join(said)})
    finally:
        D.t = keep_t
    if D.refined:  # mtf-entry-1: the entry timeframe's confirming candle
        r = D.refined
        what = {"close_with": "a candle closed the trade's way", "engulfing": "an engulfing candle", "rejection": "a rejection candle",
                "strong": "a strong candle", "turn": "a rejection or engulfing candle", "choch": "the structure turned (CHoCH)",
                "bos": "the structure broke with the trade (BOS)"}.get(r["confirm"], r["confirm"])
        mins = round((r["at_ms"] - r["from_ms"]) / MIN)
        out["steps"].append({"ms": r["at_ms"] - r["tf"] * MIN, "tf": _tf_name(r["tf"]), "step": f"Entry on {_tf_name(r['tf'])}",
                             "text": f"{mins} min after the start {what} on {_tf_name(r['tf'])}: high {price_words(D.ir)(r['candle'][1])}, "
                                     f"low {price_words(D.ir)(r['candle'][2])}, close {price_words(D.ir)(r['candle'][3])}"})
    for i, ln in enumerate(v for v in lines.values() if v["points"]):
        out["series"].append({**ln, "tone": _PRICE_TONES[i % len(_PRICE_TONES)]})
    out.setdefault("charts", []).extend(c for c in panels.values() if all(x["points"] for x in c["series"]))


def _the(level: str) -> str:
    """A level's name in a sentence: "the previous trading day's high", "today's open"."""
    return level if level.startswith(("today's", "this ")) else f"the {level}"


def _start_candle(out: dict, step: dict, c: tuple, ms: int, tf: int, buy: bool, kind: str, word: str, at: str, px) -> None:
    """The candle a price action start was decided on: its step sits on it and it is outlined with what it did."""
    step.update(at=ms, price=float(c[3]), pos="below" if buy else "above", phase="setup")
    out["candles"].append({"ms": ms, "tf_ms": tf * MIN, "kind": kind, "high": c[1], "low": c[2], "label": f"{'Buy' if buy else 'Sell'}: {word}",
                           "tip": f"closed {px(c[3])}, {at}"})


# owner 24 Dec 2026: several lines on one chart each have their own colour (the design tokens of trendlines.js)
LEVEL_COLORS = ("chart-orange", "chart-sky", "chart-pink", "chart-teal", "chart-violet", "up", "dn", "ink")


def _watched_levels(out: dict, found: list, used: dict, at: int, until: int, px) -> None:
    """Every ticked level known by the start as a named line of its own colour; the one that started the trade is solid."""
    show, seen = [used], {(used["name"], used["price"])}
    for lv in found:
        if lv.get("to") == used.get("to") and lv["from_ms"] < at and not lv["item"].startswith("round:") and (lv["name"], lv["price"]) not in seen:
            show.append(lv)
            seen.add((lv["name"], lv["price"]))
    for n, lv in enumerate(show):
        label = f"{lv['name'][0].upper()}{lv['name'][1:]}" + ("" if lv["item"].startswith("round:") else f" {px(lv['price'])}")
        out["lines"].append({"kind": "level", "points": [[lv["from_ms"], lv["price"]], [until, lv["price"]]], "show_ms": lv["from_ms"], "label": label,
                             "tip": label, "color": LEVEL_COLORS[n % len(LEVEL_COLORS)], "dash": lv is not used})


def _candle_story(out: dict, D: Day, done: list, until: int, px) -> None:
    """The candle shape a trade started from (owner 24 Dec 2026, CD-4): the level or the last high / low it turned at as a
    line, the candle the shape began with as a numbered step, what made the shape in words, the start candle outlined."""
    for (s, at), step in zip(done, list(out["steps"])):
        e = (D.out.get(s["id"]) or {}).get("shape_event")
        if s["block"] != "candle_shape" or not e:
            continue
        p, tf = s.get("params") or {}, _tf_of(D, s)
        what, min_atr = p.get("what", "engulfing"), float(p.get("min_atr") or 0)
        rows, buy = _shape_events(D, tf, what, min_atr)[0], e["side"] == 1
        t0, c0 = rows[e["first"]][:2]
        o, h, lo, c = rows[e["i"]][1][:4]
        body, colour = abs(c - o), "green" if buy else "red"
        if what == "engulfing":
            said, word = f"its body {px(o)} to {px(c)} covers the body before it, {px(c0[0])} to {px(c0[3])}", f"{colour} covers {'red' if buy else 'green'}"
        elif what == "rejection":
            tail = (min(o, c) - lo) if buy else (h - max(o, c))
            said, word = f"its tail {'down' if buy else 'up'} is {tail / body:.1f} times its body", f"long tail {'down' if buy else 'up'}"
        elif what == "strong":
            said, word = f"its body is {100 * body / (h - lo):.0f}% of the candle and at least 1.5 times the body before it", f"strong {colour} candle"
        elif what == "bald":
            said, word = f"it closed at {px(c)}, its {'high' if buy else 'low'} {px(h if buy else lo)}: no wick past the close", f"bald {colour} candle"
        else:
            inside = e["i"] - e["first"] - 1
            said, word = f"closed {'above the high' if buy else 'below the low'} of the big candle, {px(c0[1] if buy else c0[2])}", "closed past the big candle"
            out["steps"].append({"ms": t0 + tf * MIN - MIN, "at": t0, "tf": out["tf"], "step": "Big candle", "phase": "setup", "price": round(c0[1] if buy else c0[2], 4),
                                 "pos": "above" if buy else "below", "text": f"high {px(c0[1])}, low {px(c0[2])}; the next {'candle stays' if inside == 1 else f'{inside} candles stay'} inside it",
                                 "now": "Setup. Waiting for a candle to close past the big candle's high or low."})
            y = c0[1] if buy else c0[2]
            out["lines"].append({"kind": "level", "points": [[t0, y], [rows[e["i"]][0] + tf * MIN, y]], "show_ms": t0 + tf * MIN, "label": f"Big candle's {'high' if buy else 'low'} {px(y)}",
                                 "tip": f"Big candle's {'high' if buy else 'low'} {px(y)}", "color": "chart-violet", "dash": False})
        where, lv = "", e.get("at")
        if lv is not None and p.get("where") == "level":
            _watched_levels(out, _found_levels(D, s, rows, tf), lv, at, until, px)
            where = f"at {_the(lv['name'])}, {px(lv['price'])}"
        elif lv is not None:
            label = f"Last {'low' if buy else 'high'} {px(lv['price'])}"
            out["lines"].append({"kind": "level", "points": [[lv["from_ms"], lv["price"]], [rows[e["i"]][0] + tf * MIN, lv["price"]]], "show_ms": lv["known"], "label": label,
                                 "tip": label, "color": LEVEL_COLORS[0], "dash": False})
            where = f"at {_the(lv['name'])}, {px(lv['price'])}"
        step["text"] = (step["text"] + "; " if step["text"] else "") + said
        _start_candle(out, step, rows[e["i"]][1], rows[e["i"]][0], tf, buy, "confirm", word, where or said, px)
        out["frame"]["from_ms"] = min(out["frame"]["from_ms"], t0 - 2 * tf * MIN, lv["from_ms"] - 2 * tf * MIN if lv is not None and p.get("where") == "swing" else until)


def _level_story(out: dict, D: Day, done: list, until: int, px) -> None:
    """The levels a "level" start watched: each ticked one that was known by the start as a named line of its own colour,
    from when it was known; the one that started the trade is solid. Then the touch or the break before the start as a
    numbered step, and the start candle outlined."""
    for (s, at), step in zip(done, list(out["steps"])):
        e = (D.out.get(s["id"]) or {}).get("level_event")
        if s["block"] != "level" or not e:
            continue
        tf = _tf_of(D, s)
        rows, found, _ = _level_day(D, s, tf)
        used = e.get("poi") or found[e["level"]]  # an untouched zone (poi-1) is not one of the day's levels
        found = found + [used] if e.get("poi") else found
        i, since, y, name, buy = e["i"], e["since"], e["price"], used["name"], e["side"] == 1
        _watched_levels(out, found, used, at, until, px)
        if since < i and e["kind"] != "sweep":
            t0, over = rows[since][0], used["side"] == 1
            if e["kind"] == "bounce":
                out["steps"].append({"ms": t0 + tf * MIN - MIN, "at": t0, "tf": out["tf"], "step": "Level touched", "phase": "setup", "price": y, "pos": "above" if over else "below",
                                     "text": f"price reached {_the(name)} at {px(y)}", "now": "Setup. Price is at the level. Waiting for a candle to close away from it."})
            else:
                out["steps"].append({"ms": t0 + tf * MIN - MIN, "at": t0, "tf": out["tf"], "step": "Level broken", "phase": "setup", "price": y, "pos": "above" if over else "below",
                                     "text": f"a candle closed {'above' if over else 'below'} {_the(name)} at {px(y)}",
                                     "now": "Setup. The level is broken. Waiting for " + ("price to come back to it and hold." if e["kind"] == "retest" else "a second close past it.")})
        out["frame"]["from_ms"] = min(out["frame"]["from_ms"], rows[since][0] - 2 * 3600_000)
        kind, word = {"break": ("break", f"closed {'above' if buy else 'below'}"), "retest": ("return", "came back, held"),
                      "sweep": ("confirm", f"closed back {'above' if buy else 'below'}"), "bounce": ("confirm", "turned away")}[e["kind"]]
        _start_candle(out, step, rows[i][1], rows[i][0], tf, buy, kind, word, f"the level at {px(y)}", px)
        if step.get("rule"):  # told as what price did, not as the block's name and values
            c, past = rows[i][1], [r[1] for r in rows[since:i + 1]]
            far, the = (min(q[2] for q in past) if buy else max(q[1] for q in past)), f"{_the(name)} {px(y)}"
            step["step"], step["text"] = {
                "sweep": (f"Went {'below' if buy else 'above'} the level and came back", f"Price went {'down' if buy else 'up'} to {px(far)}, past {the}, then a {_tf_words(tf)} candle closed back {'above' if buy else 'below'} it at {px(c[3])}"),
                "break": (f"Closed {'above' if buy else 'below'} the level", f"A {_tf_words(tf)} candle closed at {px(c[3])}, {'above' if buy else 'below'} {the}"),
                "retest": ("Came back to the level and held", f"Price came back to {the} and a {_tf_words(tf)} candle closed {'above' if buy else 'below'} it at {px(c[3])}"),
                "bounce": ("Turned away at the level", f"Price turned at {the}: a {_tf_words(tf)} candle closed at {px(c[3])}")}[e["kind"]]


LINE_DAYS = 8  # a story shows at most this much of a trend line's past (its candles are sent minute by minute)


def _trend_line_story(out: dict, D: Day, done: list, px) -> None:
    """The trend line a trade started from (owner 24 Dec 2026, PA-5): the line from its first touch to the start candle,
    each touch as a numbered step on its candle, the break it came back from, and the start candle outlined. The line
    appears when it became known (show_ms), so Play never shows it early."""
    from bots.tradegenome_sentinel.marks import structure
    for (s, at), step in zip(done, list(out["steps"])):
        got = (D.out.get(s["id"]) or {}).get("event")
        if s["block"] != "trend_line" or not got:
            continue
        e, of = got
        ln, times, tf = of["lines"][e["line"]], of["times"], _tf_of(D, s)
        i, side = e["i"], ln["side"]
        old = next((k for k in range(ln["p1"], i + 1) if times[k] >= at - LINE_DAYS * DAY_MS), i)
        name = "falling" if ln["slope"] < 0 else "rising" if ln["slope"] > 0 else "flat"
        where, pos = ("highs", "above") if side == structure.RESISTANCE else ("lows", "below")
        buy = e["side"] == 1
        touches = ln["touches"][:e["touches"]]
        for n, k in enumerate(touches, 1):
            if k < old:
                continue
            y, known = structure.line_at(ln, k), times[min(k + of["swing"], i)] + tf * MIN
            text = f"touch {n} of the {name} line over the highs" if side == structure.RESISTANCE else f"touch {n} of the {name} line under the lows"
            out["steps"].append({"ms": times[k], "at": times[k], "tf": out["tf"], "step": f"Touch {n}", "phase": "forming" if n == 1 else "setup",
                                 "price": round(y, 4), "pos": pos, "text": f"{text}, at {px(y)}; known at {_hm(known, IST)} IST, {of['swing']} candles later",
                                 "now": f"Watching. Price touched {px(y)}." if n == 1 else f"Setup. Touch {n}: the {name} trend line is there. Waiting for price to act on it."})
        if e["kind"] == "retest":
            k = e["since"]
            y = structure.line_at(ln, k)
            out["steps"].append({"ms": times[k] + tf * MIN - MIN, "at": times[k], "tf": out["tf"], "step": "Line broken", "phase": "setup", "price": round(y, 4),
                                 "pos": "above" if buy else "below", "text": f"a candle closed {'above' if buy else 'below'} the line at {px(y)}",
                                 "now": "Setup. The line is broken. Waiting for price to come back to it and hold."})
        # one point a candle of the rule: hours the rule does not read (a weekend on the chart) leave the line level, as in the test
        path = [[times[k], round(structure.line_at(ln, k), 4)] for k in range(old, i + 1)]
        out["lines"].append({"kind": "trend", "points": [path[0], path[-1]], "path": path, "show_ms": times[ln["known"]] + tf * MIN,
                             "label": f"{name.capitalize()} trend line", "tip": f"{name} trend line over {len(touches)} swing {where}, {px(e['price'])} at the start"})
        _start_candle(out, step, D.out[s["id"]]["candle"], times[i], tf, buy, *{"break": ("break", "closed across"),
                      "retest": ("return", "came back, held"), "bounce": ("confirm", "touched, held")}[e["kind"]], f"the line at {px(e['price'])}", px)
        out["frame"]["from_ms"] = min(out["frame"]["from_ms"], times[old])


ZONE_WORDS = {"sr_zone": ("a support zone", "a resistance zone"), "equal_hl": ("equal lows", "equal highs"),
              "channel": ("the lower line of a channel", "the upper line of a channel"),
              "order_block": ("an order block under the market", "an order block over the market"), "supply_demand": ("a demand zone", "a supply zone"), "fib": ("the pullback of the last move up", "the pullback of the last move down"),
              "fvg": ("a fair value gap under the market", "a fair value gap over the market")}


def _given_back(z: dict) -> str:
    """Which part of the move a pullback zone is: "50 to 61.8%"."""
    (a, b), edge = z["move"], z["edges"][0]
    part = sorted(round(abs(b - y) / abs(b - a) * 100, 1) for y in (edge["low"], edge["high"]))
    return f"{part[0]:g} to {part[1]:g}%"


def _pullback_steps(out: dict, z: dict, up: bool, of: dict, tf: int, px) -> None:
    """A Fibonacci pullback's two steps, where the last move started and where it ended, and the move as a line."""
    times, a, b, (start, end) = of["times"], z["from"], z["to"], z["move"]
    way, known = "up" if up else "down", times[z["known"]] + tf * MIN
    out["steps"].append({"ms": times[a], "at": times[a], "tf": out["tf"], "step": "Move starts", "phase": "forming", "price": round(start, 4), "pos": "below" if up else "above",
                         "text": f"the last move {way} starts at {px(start)} (100%)", "now": f"Watching. A {'low' if up else 'high'} at {px(start)}."})
    out["steps"].append({"ms": times[b], "at": times[b], "tf": out["tf"], "step": "Move ends", "phase": "setup", "price": round(end, 4), "pos": "above" if up else "below",
                         "text": f"it ends at {px(end)} (0%); known at {_hm(known, IST)} IST, {of['swing']} candles later",
                         "now": f"Setup. The move {way} ended at {px(end)}. Waiting for price to give back {_given_back(z)} of it."})
    label = f"Last move {way}"
    out["lines"].append({"kind": "trend", "points": [[times[a], round(start, 4)], [times[b], round(end, 4)]], "show_ms": known, "label": label, "color": LEVEL_COLORS[1],
                         "tip": f"{label}, {px(start)} to {px(end)}"})


def _move_zone_steps(out: dict, z: dict, up: bool, of: dict, tf: int, name: str, px) -> None:
    """The two steps that made an order block or a supply / demand zone: its candles, then the strong move; for an order block
    also the high or low that move closed past, as a dashed line."""
    if z["kind"] == "fib":
        return _pullback_steps(out, z, up, of, tf, px)
    times, a, b, i, edge = of["times"], z["from"], z["to"], z["known"], z["edges"][0]
    span, block, colour = f"{px(edge['low'])} to {px(edge['high'])}", z["kind"] == "order_block", "red" if up else "green"
    out["steps"].append({"ms": times[b], "at": times[b], "tf": out["tf"], "step": "Order block" if block else "Small candles", "phase": "forming",
                         "price": round(edge["low" if up else "high"], 4), "pos": "below" if up else "above",
                         "text": f"the last {colour} candle before the {'rise' if up else 'fall'}, {span}; known once the strong move closed" if block else f"{b - a + 1} small candles, {span}; a zone only once the strong move closed",
                         "now": f"Watching. A {colour} candle, {span}." if block else f"Watching. {b - a + 1} small candles, {span}."})
    what = f"last {'high' if up else 'low'}"
    past = f"closed {'above' if up else 'below'} the {what} at {px(z['ref_price'])}" if block else f"closed far {'above' if up else 'below'} them, within {i - b} candle{'s' if i - b > 1 else ''}"
    out["steps"].append({"ms": times[i] + tf * MIN - MIN, "at": times[i], "tf": out["tf"], "step": "Strong move", "phase": "setup", "price": round(of["closes"][i], 4),
                         "pos": "above" if up else "below", "text": past, "now": f"Setup. The price {past}: {name} is there. Waiting for price to come back to it."})
    if block:
        label = f"{what.capitalize()} {px(z['ref_price'])}"
        out["lines"].append({"kind": "level", "points": [[times[z["ref"]], z["ref_price"]], [times[i] + tf * MIN, z["ref_price"]]], "show_ms": times[min(z["ref"] + of["swing"], i)] + tf * MIN,
                             "label": label, "tip": label, "color": LEVEL_COLORS[1], "dash": True})
        out["frame"]["from_ms"] = min(out["frame"]["from_ms"], times[z["ref"]])


def _zone_story(out: dict, D: Day, done: list, until: int, px) -> None:
    """The zone a trade started from (owner 24 Dec 2026, ZN-4): a band (or a channel's two lines) from its first touch, shown
    once it was known, its touches as numbered steps (an order block or supply / demand zone: the candles that made it and the
    strong move), the break a comeback returned to, and the start candle outlined."""
    from bots.tradegenome_sentinel.marks import structure, zones
    for (s, at), step in zip(done, list(out["steps"])):
        got = (D.out.get(s["id"]) or {}).get("event")
        if s["block"] != "zone" or not got:
            continue
        e, of = got
        z, times, tf, i, buy = of["zones"][e["zone"]], of["times"], _tf_of(D, s), e["i"], e["side"] == 1
        kind, edge = z["kind"], z["edges"][e["edge"]]
        first, known = z["touches"][0][0] if z["touches"] else z["from"], times[z["known"]] + tf * MIN
        old = next((k for k in range(first, i + 1) if times[k] >= at - LINE_DAYS * DAY_MS), i)
        name = ZONE_WORDS[kind][edge["side"] == structure.RESISTANCE]
        shown = [(n, *t) for n, t in enumerate(z["touches"][:e["touches"]], 1) if t[0] >= old][-6:]
        for n, k, y, top in shown:
            seen = times[min(k + of["swing"], i)] + tf * MIN
            out["steps"].append({"ms": times[k], "at": times[k], "tf": out["tf"], "step": f"Touch {n}", "phase": "forming" if n == 1 else "setup",
                                 "price": round(y, 4), "pos": "above" if top == 1 else "below", "text": f"swing {'high' if top == 1 else 'low'} at {px(y)}; known at {_hm(seen, IST)} IST, {of['swing']} candles later",
                                 "now": f"Watching. A swing at {px(y)}." if seen < known else f"Setup. Touch {n}: {name} {'are' if kind == 'equal_hl' else 'is'} there. Waiting for price to act on it."})
        low, high = zones.edge_at(edge, i)
        if kind in zones.MOVE_KINDS:
            _move_zone_steps(out, z, edge["side"] == structure.SUPPORT, of, tf, name, px)
        where = f"{name}, {px(low)}" + ("" if px(low) == px(high) else f" to {px(high)}")
        if e["kind"] == "retest":
            k = e["since"]
            y = zones.edge_at(edge, k)[0 if buy else 1]
            out["steps"].append({"ms": times[k] + tf * MIN - MIN, "at": times[k], "tf": out["tf"], "step": {"channel": "Line broken", "equal_hl": "Broken", "order_block": "Block broken", "fib": "Pullback broken"}.get(kind, "Zone broken"),
                                 "phase": "setup", "price": round(y, 4), "pos": "above" if buy else "below", "text": f"a candle closed {'above' if buy else 'below'} {name}",
                                 "now": "Setup. It is broken. Waiting for price to come back to it and hold."})
        if kind == "channel":
            for n, g in enumerate(z["edges"]):
                path = [[times[k], round(zones.edge_at(g, k)[0], 4)] for k in range(old, i + 1)]
                label = f"Channel, {'upper' if g['side'] == structure.RESISTANCE else 'lower'} line"
                out["lines"].append({"kind": "trend", "points": [path[0], path[-1]], "path": path, "show_ms": known, "label": label, "color": LEVEL_COLORS[n],
                                     "tip": f"{label}, {px(path[-1][1])} at the start"})
        else:
            label = {"sr_zone": "Support zone" if edge["side"] == structure.SUPPORT else "Resistance zone",
                     "equal_hl": "Equal lows" if edge["side"] == structure.SUPPORT else "Equal highs", "order_block": "Order block",
                     "supply_demand": "Demand zone" if edge["side"] == structure.SUPPORT else "Supply zone", "fib": z.get("move") and f"{_given_back(z)} pullback",
                         "fvg": "Fair value gap"}[kind]
            out["boxes"].append({"from_ms": times[old], "to_ms": until, "show_ms": known, "high": high, "low": low, "label": label, "tip": f"{label} {px(low)} to {px(high)}" + (f", {e['touches']} touches" if e["touches"] else "")})
        side = "above" if buy else "below"
        said, mark, word = {"bounce": (f"touched {where}, and turned away", "confirm", "touched, turned"), "sweep": (f"went past {where}, and closed back {side}", "confirm", f"closed back {side}"),
                            "retest": (f"came back to the broken {(where.split(' ', 1)[1] if kind != 'equal_hl' else where).replace(' under the market', '').replace(' over the market', '')}, and held", "return", "came back, held"), "break": (f"closed {side} {where}", "break", f"closed {side}")}[e["kind"]]
        step["text"] = f"{step['text']}; {said}" if step["text"] else said
        _start_candle(out, step, D.out[s["id"]]["candle"], times[i], tf, buy, mark, word, where, px)
        out["frame"]["from_ms"] = min(out["frame"]["from_ms"], times[old])


def _structure_story(out: dict, D: Day, done: list, px) -> None:
    """The market structure a trade started from (owner 24 Dec 2026, ST-4): the last highs and lows as numbered steps in
    words (higher high, higher low ...), the high or low price closed past as a line from its own candle, the break a
    comeback returned to, and the start candle outlined. A swing's step comes when its last candle has closed, so Play
    never tells it early."""
    for (s, at), step in zip(done, list(out["steps"])):
        got = (D.out.get(s["id"]) or {}).get("event")
        if s["block"] != "structure" or not got:
            continue
        e, of = got
        times, tf, i, ref, side = of["times"], _tf_of(D, s), e["i"], e["ref"], e["side"]
        back, buy, what = e["kind"].endswith("_back"), side == 1, "high" if side == 1 else "low"
        broke = e["since"] if back else i
        swings = sorted((k, q) for q in (1, -1) for k in of["swings"][q] if k + of["swing"] < broke and k <= ref)
        said, last = [], {1: None, -1: None}
        for k, q in swings[-12:]:
            v = of["high" if q == 1 else "low"][k]
            word = "high" if q == 1 else "low"
            said.append((k, q, v, word.capitalize() if last[q] is None or v == last[q] else f"{'Higher' if v > last[q] else 'Lower'} {word}"))
            last[q] = v
        shown = [x for x in said if x[0] >= ref - 60][-4:]
        for n, (k, q, v, name) in enumerate(shown):
            known = times[min(k + of["swing"], i)] + tf * MIN
            out["steps"].append({"ms": times[k], "at": times[k], "tf": out["tf"], "step": name, "phase": "forming" if n < len(shown) - 1 else "setup", "price": round(v, 4),
                                 "pos": "above" if q == 1 else "below", "text": f"{px(v)}; known at {_hm(known, IST)} IST, {of['swing']} candles later",
                                 "now": f"Setup. The last {what} is {px(v)}. Waiting for a candle to close past it." if n == len(shown) - 1 else f"Watching. {name} at {px(v)}."})
        if back:
            out["steps"].append({"ms": times[broke] + tf * MIN - MIN, "at": times[broke], "tf": out["tf"], "step": f"Last {what} broken", "phase": "setup", "price": round(e["price"], 4),
                                 "pos": "above" if buy else "below", "text": f"a candle closed {'above' if buy else 'below'} the last {what} at {px(e['price'])}",
                                 "now": f"Setup. The last {what} is broken. Waiting for price to come back to it and hold."})
        way, was = ("up", "down") if buy else ("down", "up")
        told = f"the {was} trend turns" if e["kind"].startswith("turn") else {"turn": f"the second close after the turn: the {way} trend is confirmed",
                                                                           "failed_turn": f"the {way} trend goes on"}.get(e["after"], f"the {way} trend goes on")
        step["text"] += f"; {told}"
        if (p := e.get("prev")):  # breaks set the trend, not the look of the swings: say which ones did
            def broke_at(q):
                when = datetime.fromtimestamp(times[q["i"]] / 1000 + tf * 60, IST).strftime("%a %d %b %H:%M IST")
                return f"{when}, closed {'above the high' if q['side'] == 1 else 'below the low'} at {px(q['price'])}"
            if e["after"] == "failed_turn":
                own = f" The {way} trend's last break, {broke_at(p['prev'])}." if p.get("prev") else ""
                step["text"] += (f".{own} One break against it followed, {broke_at(p)}; that is only a first turn, and price closed "
                                 f"{'above the last high' if buy else 'below the last low'} again before a second one could confirm it")
            elif e["after"] == "turn":
                step["text"] += f". The turn before it, {broke_at(p)}"
            else:
                step["text"] += (f". The trend was {'up' if p['side'] == 1 else 'down'}: the last break before this one, {broke_at(p)}" +
                                 ("" if e["kind"].startswith("turn") else f", and no candle has closed {'below the last low' if buy else 'above the last high'} since"))
        label = f"Last {what} {px(e['price'])}"
        out["lines"].append({"kind": "level", "points": [[times[ref], e["price"]], [times[i] + tf * MIN, e["price"]]], "show_ms": times[min(ref + of["swing"], i)] + tf * MIN,
                             "label": label, "tip": label, "color": LEVEL_COLORS[0], "dash": False})
        _start_candle(out, step, D.out[s["id"]]["candle"], times[i], tf, buy, "return" if back else "break",
                      "came back, held" if back else f"closed {'above' if buy else 'below'} the last {what}", f"the last {what} at {px(e['price'])}", px)
        out["frame"]["from_ms"] = min([out["frame"]["from_ms"], times[ref] - 2 * tf * MIN] + [times[x[0]] for x in shown])


def _legs_story(out: dict, ir: dict, x: dict, p: dict, tfm: int, tz, f: dict) -> None:
    """The option-leg part of a story (owner 21 Dec 2026: "historical story view", "ui ux must be easy to understand so
    that analysis why fails"): the legs with their expiry and how the strike was picked, any leg stop, the result in
    rupees after charges with one plain line on why, and "Your money, minute by minute": the money at each stored option
    price with the limits, where a limit was crossed between two stored prices, and a row per price."""
    from bots.tradegenome_sentinel.options import catalog
    pos = ir.get("position") or {}
    name = (catalog.template(pos.get("template") or "") or {}).get("name") or "Options"
    u_ = catalog.underlying(pos.get("underlying") or "") or {}
    und = u_.get("name") or ir.get("market", "").upper()
    fut_chart = bool(u_.get("future_prefix"))  # MCX: the chart is the front-month future itself, there is no index
    idx = und if fut_chart else und.split()[0]
    chart_w = f"{idx} future (chart)" if fut_chart else f"{idx} index"
    city = ir["tz"].split("/")[-1].replace("_", " ")
    z = catalog.size(u_, pos.get("size")) if u_ else {}
    main = (u_.get("sizes") or [{}])[0] if u_ else {}
    out["head"] = f"{z.get('name') or und} · {name}" if fut_chart else f"{name} · {ir['name']}"

    several = len({datetime.fromtimestamp(m / 1000, IST).date() for m in (x["entry_ms"], p.get("exit_ms") or x["entry_ms"])}) > 1

    def clock(ms: int) -> str:  # a trade over more than one day names the day too
        return (f"{datetime.fromtimestamp(ms / 1000, IST):%-d %b} " if several else "") + _hm(ms, IST)

    def when(ms: int) -> str:
        return f"{clock(ms)} IST" if ir["tz"] == "Asia/Kolkata" else f"{_hm(ms, tz)} {city} ({_hm(ms, IST)} IST)"

    def rs(v: float, sign: bool = True) -> str:
        return (("−" if v < 0 else "+") if sign and round(v) else "") + f"₹{abs(v):,.0f}"

    def opt(lg: dict) -> str:
        return "future" if lg["kind"] == "FUT" else f"{lg['strike']:g} {'call' if lg['kind'] == 'CE' else 'put'}"

    def spot(ms: int) -> float | None:
        t = ms - ms % MIN
        for k in range(0, 10):
            c = f.get(t - k * MIN)
            if c:
                return float(c[3])
        return None

    if not p.get("opened"):
        out["steps"].append({"ms": x.get("entry_ms") or x["conf_ms"], "tf": _tf_name(tfm), "step": "No trade", "text": p.get("why") or "the legs could not open"})
        return
    every, t_in = p["legs"], x["entry_ms"]
    from bots.tradegenome_sentinel.strategies import legs_play
    if play := legs_play.build(ir, p, t_in, out["steps"], idx):  # mockup 131: the page plays the legs and the money with the candles
        out["play"] = play
    legs = [lg for lg in every if not lg.get("again")]  # as opened; a leg entered again is one more row with the same n
    d_in = datetime.fromtimestamp(t_in / 1000, IST).date()

    def expires(lg: dict) -> str:
        n = (date.fromisoformat(lg["expiry"]) - d_in).days
        return "expires today" if n == 0 else "expires tomorrow" if n == 1 else f"expires in {n} days ({date.fromisoformat(lg['expiry']):%a %d %b})"

    sold = " and ".join(f"{'sold' if lg['side'] == 'sell' else 'bought'} the {opt(lg)} at ₹{lg['entry']:g}" for lg in legs)
    exp = sorted({expires(lg) for lg in legs})
    text = f"at {when(t_in)}: {sold}; {' / '.join(exp)}."
    ref = next((lg for lg in legs if lg.get("atm_ref")), None)
    s_in = spot(t_in)
    if ref:
        how = str(ref.get("atm_from") or "")
        src_w = (f"{idx} future" if how == "future" else f"{idx} {how}, the one these options settle on" if how.endswith(" future")
                 else "the options' own forward price")
        text += f" At-the-money was picked from the {src_w} ({ref['atm_ref']:,.0f} → {ref['strike']:,.0f})" + (f" while the {chart_w} was at {s_in:,.1f}." if s_in else ".")
    if fut_chart:  # mockup 121 (owner "Do the mcx work my ans is yes", 24 Dec 2026): the lot, the money in or out, the chain
        if ref and len(legs) and u_.get("strike_step"):
            text += f" Strikes are ₹{int(u_['strike_step']):,} apart."
        prem = sum(lg["entry"] * lg["qty"] * (1 if lg["side"] == "sell" else -1) for lg in legs if lg["kind"] != "FUT")
        if z.get("lot_words"):
            text += f" One lot of {z.get('name')} = {z['lot_words']}"
            text += (f", so you took in ₹{prem:,.0f}." if prem > 0 else f", so you paid ₹{-prem:,.0f}." if prem < 0 else ".")
        if z.get("id") and main.get("id") and z["id"] != main["id"]:
            text += f" Priced on the main {u_.get('chain') or main['id']} chain."
    out["steps"].append({"ms": t_in, "tf": _tf_name(tfm), "step": "In the trade", "text": text})
    if s_in:
        out["levels"].append({"kind": "entry", "price": s_in, "from_ms": t_in, "to_ms": p.get("exit_ms") or out["frame"]["to_ms"],
                              "label": f"{idx} at the start {s_in:,.1f}"})
    steps_ = []
    for lg in every:
        if lg.get("again"):
            steps_.append({"ms": lg["entry_ms"], "tf": _tf_name(tfm), "step": "Leg entered again",
                           "text": f"{'sold' if lg['side'] == 'sell' else 'bought'} the {opt(lg)} at ₹{lg['entry']:g} at {when(lg['entry_ms'])}"})
        for part in lg.get("parts") or []:
            what = {"leg_stop": "Leg stop", "at_cost": "Leg back to its price", "half": "Half off", "leg_trail": "Leg trailing stop", "leg_target": "Leg target",
                    "leg_time": "Leg closing time", "leg_close": "Closed with the stopped leg"}.get(part["why"])
            if what:
                steps_.append({"ms": part["ms"], "tf": _tf_name(tfm), "step": what,
                               "text": f"the {opt(lg)} closed at ₹{part['px']:g} ({part['qty']} qty) at {when(part['ms'])}"})
    out["steps"] += sorted(steps_, key=lambda s: s["ms"])
    path = p.get("path") or []
    if not p.get("exit_ms"):
        return
    ends = {"profit_inr": "profit reached", "loss_inr": "loss reached", "profit_pct_of_premium": "profit reached", "loss_pct_of_premium": "loss reached",
            "lock_inr": "profit lock", "lock_pct_of_premium": "profit lock", "leg_stops": "every leg stopped", "leg_close": "one leg's stop closed the others", "legs_done": "every leg closed by its own rule", "before_expiry_days": "before expiry",
            "expiry": "expiry", "time": "time exit"}
    net, t_out = p["net_inr"], p["exit_ms"]
    out["frame"]["to_ms"] = t_out  # the position's own end (a loss limit), not the chart trade's later time exit
    s_out = spot(t_out)
    why = ""
    if s_in and s_out:
        mins = max(round((t_out - t_in) / MIN), 1)
        mv = s_out - s_in
        worst = max(every, key=lambda lg: (lg["exit"] - lg["entry"]) * lg["qty"] * (1 if lg["side"] == "sell" else -1))  # the leg that cost most
        took = f"{mins} min" if mins < 1440 else f"{round(mins / 1440)} day{'s' if mins >= 2160 else ''}"
        moved = f"{idx} hardly moved in {took}" if abs(mv) < 1 else f"{idx} {'rose' if mv > 0 else 'fell'} {abs(mv):,.0f} pts in {took}"
        why = (f"{moved}; the {opt(worst)} went ₹{worst['entry']:g} → ₹{worst['exit']:g}"
               + (" (a sold option rising costs money)" if worst["side"] == "sell" and worst["exit"] > worst["entry"] else ""))
    out["steps"].append({"ms": t_out, "tf": _tf_name(tfm), "step": "Result",
                         "text": f"{ends.get(p['exit_kind'], p['exit_kind'])} at {when(t_out)}: {rs(p['gross_inr'])} on the legs, {rs(p['charges_inr'], False)} in charges, {rs(net)} in all ({p['status']})."
                         + (f" Why: {why}." if why else "")})
    if fut_chart:
        out["head"] += f" · {datetime.fromtimestamp(t_in / 1000, IST):%a %-d %b %Y} · {_hm(t_in, IST)} to {clock(t_out)} IST · {rs(net)} after charges"
    out["result"] = [{"label": "Result", "value": rs(net), "sub": f"after {rs(p['charges_inr'], False)} charges", "tone": 1 if net > 0 else -1 if net < 0 else 0},
                     {"label": "Ended by", "value": ends.get(p["exit_kind"], p["exit_kind"]), "sub": when(t_out), "tone": 0}]
    from bots.tradegenome_sentinel.options import position as _pos
    rows_l = []
    for lg in every:
        sg = 1 if lg["side"] == "sell" else -1
        ex = lg.get("exit")
        pts = None if ex is None else (lg["entry"] - ex) * sg
        try:
            cost = _pos._charges(lg, u_, pos.get("broker"))
        except Exception:  # noqa: BLE001 - a leg without a charges segment: its money stays, charges shown as 0
            cost = 0.0
        inr = None if pts is None else pts * lg["qty"]
        rows_l.append({"tag": "Sell" if sg == 1 else "Buy", "tone": "dn" if sg == 1 else "up", "name": f"{opt(lg)} ×{lg['qty']:g}" + (" again" if lg.get("again") else ""),
                       "open": f"{lg['entry']:g}", "close": "—" if ex is None else f"{ex:g}", "pts": "—" if pts is None else f"{pts:+.2f}",
                       "cost": rs(cost, False), "inr": "—" if inr is None else rs(inr), "tone_v": 0 if not inr else (1 if inr > 0 else -1)})
    out["legs"] = {"title": "Every leg, every price", "rows": rows_l,
                   "total": {"net": f"{len(legs)} legs" + (f", {len(every) - len(legs)} entered again" if len(every) > len(legs) else ""), "pts": f"{sum(float(r['pts']) for r in rows_l if r['pts'] != '—'):+.2f}",
                             "cost": rs(p["charges_inr"], False), "inr": rs(net), "tone_v": 1 if net > 0 else -1 if net < 0 else 0},
                   "note": f"₹ per leg = points × quantity; charges for {sum(1 + len(lg.get('parts') or []) if lg.get('parts') else 2 for lg in every)} orders."}
    if not path:
        return
    exits = pos.get("exits") or []
    prem = sum(lg["entry"] * lg["qty"] * (-1 if lg["side"] == "buy" else 1) for lg in legs if lg["kind"] != "FUT")

    def inr_of(e: dict, v: float) -> float:
        return v if e["kind"].endswith("_inr") else abs(prem) * v / 100

    guides = []
    for e in exits:
        k = e["kind"]
        if k.startswith("loss_"):
            guides.append({"v": -inr_of(e, float(e["value"])), "tone": "stop", "label": f"Loss limit {rs(-inr_of(e, float(e['value'])))}"})
        elif k.startswith("profit_"):
            guides.append({"v": inr_of(e, float(e["value"])), "tone": "go", "label": f"Profit target {rs(inr_of(e, float(e['value'])))}"})
        elif k.startswith("lock_"):
            guides.append({"v": inr_of(e, float(e["value"])), "tone": "go", "label": f"Lock starts {rs(inr_of(e, float(e['value'])))}", "dash": True})
    note = ""
    loss = next((g["v"] for g in guides if g["tone"] == "stop"), None)
    if loss is not None and p["exit_kind"].startswith("loss_"):
        j = next((i for i, r in enumerate(path) if r["gross_inr"] <= loss and r["ms"] > t_in), None)
        if j:
            a, b = path[j - 1], path[j]
            note = (f"Crossed {rs(loss)} between {clock(a['ms'])} ({rs(a['net_inr'])}) and {clock(b['ms'])} ({rs(b['net_inr'])}): "
                    f"prices stored every {round((b['ms'] - a['ms']) / MIN)} min, so the test closed at the next stored price. A live stop would fill near the cross.")
    elif p["exit_kind"].startswith(("profit_", "lock_")) and p.get("check_gap_min"):
        note = f"Prices stored every {p['check_gap_min']} min here: the test closed at the first stored price past the level."
    if not note and path:
        low = min(path, key=lambda r: r["net_inr"])
        note = f"Lowest {rs(low['net_inr'])} at {clock(low['ms'])} IST."
        if loss is not None:
            note += f" The loss limit {rs(loss)} was never reached; the trade ended by {ends.get(p['exit_kind'], p['exit_kind'])}."
    held = {lg["n"]: list(dict.fromkeys(f"{x['strike']:g}" for x in every if x["n"] == lg["n"] and x["kind"] != "FUT")) for lg in legs}
    cols = ["Time", "Money", idx] + [f"{' / '.join(held[lg['n']])} {lg['kind']}" if lg["kind"] != "FUT" else "Future" for lg in legs] + ["To close all"]
    rows = []
    for r in path:
        sp = spot(r["ms"])
        close_all = sum(r["px"].get(lg["n"], 0) * lg["qty"] * (1 if lg["side"] == "sell" else -1) for lg in legs if lg["n"] in r["px"])
        rows.append([clock(r["ms"]) + (" start" if r["ms"] == t_in else ""), rs(r["net_inr"]), f"{sp:,.1f}" if sp else "—"]
                    + [f"{r['px'][lg['n']]:g}" if lg["n"] in r["px"] else "closed" for lg in legs]
                    + [f"pay {rs(close_all, False)}" if close_all >= 0 else f"get {rs(-close_all, False)}"])
    out["charts"] = [{"kind": "pnl_path", "title": "Your money, from start to end" if p.get("path_step_min") else "Your money, minute by minute",
                      "points": [[r["ms"], r["net_inr"]] for r in path], "guides": guides,
                      "close": {"ms": t_out, "v": net, "label": f"Closed {rs(net)}"},
                      "note": note, "foot": (f"A long trade: one price about every {p['path_step_min']} minutes is shown, with the best and the worst moment. " if p.get("path_step_min") else "") + f"A dot = a stored option price ({len(path)} here): your money after charges if you closed everything then, at the price "
                                            "you would get (bid / ask). The first dot is the start: the spread and charges alone. Limits are checked before charges.",
                      "table": {"cols": cols, "rows": rows}}] + out.get("charts", [])
