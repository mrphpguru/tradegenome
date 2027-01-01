"""Test bench for the public lab's backtest queue (doc 113; owner 13 Dec 2026: "Build as planned").

One command tests a strategy the same way every time, by the research lessons (memory strategy-research-lessons):
  * data: the market's CoinDCX 1-minute candles in the database (canonical series, doc 18) from 1 Jan 2026 to the cut
    (one day ago, the public lag);
  * fees first: every trade's net is worked out here from its entry and exit prices, whatever the engine says:
    the venue's fee on both sides (gold 0.01 %, other CoinDCX markets 0.0118 %) plus slippage 0.002 % of the entry;
  * sealed holdout: the last 61 days (about 2 months) are reported on their own; a rule version is benched once
    (a second run of the same version is refused, so the sealed part stays a one-shot test);
  * same-risk random control: 1,000 runs, each trade replaced by a random-time, random-side entry with the same
    stop distance, the same target in R (or the same holding time when it had no target) and the same fees;
    random_beaten_pct = the share of runs that ended below the rule;
  * a second market, when given: the same rule and fees there;
  * results by session and by month.

The strategy is a registry entry (strategies/registry.json) whose "engine" is a module with the live engines' past()
shape (past(minutes, since_ms=..., market=...) -> {"setups": [...]} with side, entry_ms, exit_ms, entry, stop, target,
exit, exit_kind, status, skipped): first looked up as strategies/lab/<engine>.py (queue requests), else a live engine.

    nice -n 19 python -m bots.tradegenome_sentinel.publiclab bench [<id> <market> [--second <market>] [--write]]

Without arguments it benches every registry market with status "testing" not yet benched at its version (the
nightly lab job, like variants). With an id and market it prints; --write also writes. The result goes to
storage/bot-sentinel/public-bench/<id>__<market>.json = {version, baseline (the existing baseline format), public
{verdict, verdict_basis, random_beaten_pct, test}}; the publisher reads it. The registry is never edited by the
bench, and nothing goes on paper or live (doc 81: that is the owner's yes).
"""
from __future__ import annotations

import argparse
import hashlib
import importlib
import json
import sys
import time
from collections import defaultdict
from datetime import datetime, timezone

UTC = timezone.utc
from decimal import Decimal

from bots.tradegenome_sentinel import perp_rules
from bots.tradegenome_sentinel.strategies import trade_context, tracker

FEE = {**perp_rules.fee_by_market(), "nifty": 0.0001}  # crypto fees: config/perp_rules.json (owner 23 Dec 2026)
FEE_OTHER = perp_rules.fee_other()
# Markets the owner may test for himself only (owner 15 Dec 2026: "Nifty data … only the free ones go public"): read from
# the T40's own store, never published (publiclab skips them). Their costs are an ESTIMATE until India charges are modelled.
PRIVATE = {"nifty", "mcx_crude", "mcx_natgas", "mcx_gold", "mcx_silver"}  # MCX (owner 22 Dec 2026): private like NIFTY
SLIP = 0.00002
SEALED_DAYS = 61
RUNS = 1000
DATA_FROM = "2026-01-01"
LAG_MS = 86_400_000
MAX_HOLD_MIN = 3 * 1440
DAY_MS = 86_400_000


def engine(name: str):
    if name.startswith("ir:"):  # a Laravel-approved rule version (contracts/strategy_ir.schema.json)
        from bots.tradegenome_sentinel.strategies import ir_eval
        return ir_eval.engine(name[3:])
    try:
        return importlib.import_module(f"bots.tradegenome_sentinel.strategies.lab.{name}")
    except ModuleNotFoundError:
        if name in tracker.ENGINES:
            return tracker.ENGINES[name]
        raise SystemExit(f"no engine '{name}': add strategies/lab/{name}.py") from None


def front_future(market: str) -> dict | None:
    """The option underlying whose chart is its own front-month future (MCX: no index, no Sentinel viewer), else None."""
    from bots.tradegenome_sentinel.options import catalog
    u = catalog.underlying_of_market(market)
    return u if u and u.get("future_prefix") else None


def _volumes(conn, market: str, lo: int, hi: int, rows: list) -> dict:
    """{minute: volume} for the minutes read: the market's own stored volume, or for an index (owner 29 Dec 2026: "NIFTY,
    BANKNIFTY will have volume of future") its front-month future's volume of the same minute (config/option_underlyings.json
    volume_from_future + volume_roll_days, options/series.py; None where the future has no minute, before its history)."""
    from bots.tradegenome_sentinel.options import catalog, series
    u = catalog.underlying_of_market(market)
    if not (u and u.get("volume_from_future")):
        return {int(r[0]): r[5] for r in rows}
    fut: dict = {}
    series.front_minutes(conn, {"future_prefix": u["volume_from_future"], "roll_days_before_expiry": u.get("volume_roll_days") or 0},
                         lo, hi, volumes=fut)
    return {int(r[0]): fut.get(int(r[0])) for r in rows}


def load_minutes(market: str, lo: int, hi: int, conn=None) -> dict:
    from bots.tradegenome_sentinel import markets
    from bots.tradegenome_sentinel.marks import volume
    from bots.tradegenome_sentinel.store import db, instrument_bars
    und = front_future(market)
    if und is not None:  # MCX: the main contract's front-month future (options/series.py)
        from bots.tradegenome_sentinel.options import series
        own = conn is None
        conn = conn or db.connect()
        try:
            vols: dict = {}
            got = series.front_minutes(conn, und, lo, hi, volumes=vols)
            volume.remember(market, vols)  # the Mark Library's volume (marks/volume.py); the minutes stay OHLC
            return got
        finally:
            if own:
                conn.close()
    m = markets.get(market)
    if m.venue != "coindcx" and market not in PRIVATE:
        raise SystemExit(f"{market} is on {m.venue}: the bench uses CoinDCX data, and {', '.join(sorted(PRIVATE))} privately")
    own = conn is None
    conn = conn or db.connect()
    try:
        rows = instrument_bars.minutes_sourced(conn, m.pair, lo, hi)
        volume.remember(market, _volumes(conn, market, lo, hi, rows))  # the Mark Library's volume (marks/volume.py); the minutes stay OHLC
    finally:
        if own:
            conn.close()
    return {int(r[0]): tuple(v if isinstance(v, Decimal) else Decimal(str(v)) for v in r[1:5]) for r in rows}


_ROLLS: dict[str, tuple[int, list, int]] = {}  # market -> (UTC day read, [(roll ms, new contract − old contract)], read since)


def rolls(market: str, lo: int, hi: int) -> list[tuple[int, float]]:
    """When the chart of an MCX market moves to its next future in (lo, hi] and how far its price jumps there: both contracts at the
    old one's last minute. Other markets have no roll. Read once a day (a trade held for weeks asks every minute)."""
    und = front_future(market)
    if und is None:
        return []
    day = hi // 86_400_000
    hit = _ROLLS.get(market)
    if hit is None or hit[0] < day or lo < hit[2]:
        from bots.tradegenome_sentinel.options import series
        from bots.tradegenome_sentinel.store import db
        conn = db.connect()
        try:
            since = min(lo, hit[2]) if hit else lo
            hit = _ROLLS[market] = (day, series.rolls(conn, und, since, (day + 1) * 86_400_000), since)
        finally:
            conn.close()
    return [r for r in hit[1] if lo < r[0] <= hi]


def fee_rate(market: str) -> float:
    return FEE.get(market, FEE_OTHER)


SEGMENT = {"nifty": "nse_index_future"}  # a private India market's costs: one lot of its future via the default broker


def cost_pts(market: str, entry: float, exit_: float, side: int = 1, slip: bool = True) -> float:
    """A trade's costs in price points: CoinDCX fee on both sides plus slippage; an India market the full charges of one
    lot of its future (options/charges.py, config/option_charges.json) plus slippage. slip False: the fees alone (cost-1
    adds its own spread and slippage, strategies/costs.py)."""
    und = front_future(market)
    seg = SEGMENT.get(market) or (und or {}).get("futures_charges_segment")
    extra = SLIP * entry if slip else 0.0
    if seg:
        from bots.tradegenome_sentinel.options import catalog, charges
        lot = catalog.per_point(und) if und else (charges.segment(seg, None, charges._cfg().get("default_broker")).get("lots") or {}).get(market, 1)
        return charges.round_trip_pts(seg, entry, exit_, side, lot) + extra
    return fee_rate(market) * (entry + exit_) + extra


def real_costs(rows: list[dict], market: str, minutes: dict, eng=None, before: int | None = None) -> dict | None:
    """cost-1: the same trades with real costs (spread + slippage by order type, strategies/costs.py), shown beside the
    result while the simple model is the default: {trades, net_r, win_pct, model}. None once real costs are the default
    (owner 1 Jan 2027): the result itself is then priced so."""
    from bots.tradegenome_sentinel.strategies import costs
    if costs.model() == "real":
        return None
    kind = costs.entry_kind(getattr(eng, "ir", None))
    ts = [t for t in priced(rows, market, minutes=minutes, entry_kind=kind, model="real") if before is None or t["exit_ms"] < before]
    return {**agg(ts), "model": "real"}


def priced(rows: list[dict], market: str, minutes: dict | None = None, entry_kind: str | None = None, model: str | None = None,
           ir: dict | None = None) -> list[dict]:
    """The engine's closed trades with this bench's fees: net in points and R. The cost model (cost-1, config/costs.json
    model, or `model`): simple = fees + a fixed slip on the entry; real = fees + half the spread on every market or stop
    fill + movement slippage (share of the fill minute's range from `minutes`), nothing on a limit target (strategies/costs.py).
    entry_kind: the rule's entry order type (close | stop | limit), or read from `ir`. A paper trade's stamped fill_ranges
    stand in for minutes the window no longer holds."""
    from bots.tradegenome_sentinel.strategies import costs
    real = (model or costs.model()) == "real"
    entry_kind = entry_kind or costs.entry_kind(ir)
    rate, out = fee_rate(market), []
    for x in rows:
        if x.get("skipped") or x.get("status") not in ("win", "loss", "flat") or not x.get("exit_ms"):
            continue
        try:
            e, s, xp = float(x["entry"]), float(x["stop"]), float(x["exit"])
        except (TypeError, ValueError, KeyError):
            continue
        risk = abs(e - s)
        if risk <= 0:
            continue
        sg = 1 if x["side"] in ("long", "buy") else -1
        if real:
            each = costs.trade_pts(market, e, xp, entry_kind, x.get("exit_kind"), int(x["entry_ms"]), int(x["exit_ms"]), minutes, cost_pts(market, e, xp, sg, slip=False),
                                   x.get("fill_ranges"))
        else:
            each = cost_pts(market, e, xp, sg)
        net = sg * (xp - float(x.get("roll_pts") or 0) - e) - (1 + int(x.get("rolls") or 0)) * each  # moved to the next future: sold and bought once more
        tgt = x.get("target")
        more = {"level": x["level"]} if x.get("level") else {}
        if minutes:  # the trade report (phase 1): how far it went your way before it ended, in R
            best = max((sg * ((float(c[1]) if sg == 1 else float(c[2])) - e) for m in range(int(x["entry_ms"]) - int(x["entry_ms"]) % 60_000, int(x["exit_ms"]), 60_000)
                        if (c := minutes.get(m)) is not None), default=None)
            if best is not None:
                more["mfe_r"] = round(max(0.0, best) / risk, 2)
        out.append({**more, "side": "long" if sg == 1 else "short", "entry_ms": int(x["entry_ms"]), "exit_ms": int(x["exit_ms"]),
                    "status": "win" if net > 0 else "loss", "net_pts": f"{net:.4f}", "risk_pts": f"{risk:.4f}",
                    "entry": str(x["entry"]), "stop": str(x["stop"]), "target": None if tgt in (None, "") else str(tgt),
                    "exit": str(x["exit"]), "exit_kind": x.get("exit_kind"), "conf_ms": x.get("conf_ms"),
                    "ses": tracker.session(int(x["entry_ms"])), **({"entry_kind": entry_kind} if real and entry_kind else {}), **({"roll_pts": x["roll_pts"], "rolls": x["rolls"]} if x.get("rolls") else {}),
                    "r": round(net / risk, 4)})
    return sorted(out, key=lambda t: t["entry_ms"])


def agg(ts: list[dict]) -> dict:
    n = len(ts)
    return {"trades": n, "net_r": round(sum(t["r"] for t in ts), 2) if n else 0.0,
            "win_pct": round(100 * sum(t["status"] == "win" for t in ts) / n, 1) if n else None}


def grouped(ts: list[dict], key, name: str) -> list[dict]:
    g = defaultdict(list)
    for t in ts:
        g[key(t["entry_ms"])].append(t)
    return [{name: k, **agg(v)} for k, v in sorted(g.items())]


def luck_minutes(minutes: dict, seed: int) -> dict:
    """A price world with no edge in it (search-luck-1, owner 1 Jan 2027: "work like a data scientist"): every minute is a real
    minute of the same clock time from a random day, chained from the last close, so the hour-by-hour volatility stays and any
    pattern goes. The same seed gives the same world."""
    import random
    keys = sorted(minutes)
    by: dict[int, list[int]] = {}
    for t in keys:
        by.setdefault((t // 60_000) % 1440, []).append(t)
    rng, out = random.Random(seed), {}
    px = float(minutes[keys[0]][0]) if keys else 0.0
    for t in keys:
        o, h, lo, c = (float(x) for x in minutes[rng.choice(by[(t // 60_000) % 1440])][:4])
        k = px / o if o else 1.0
        out[t] = (px, h * k, lo * k, c * k)
        px = c * k
    return out


def random_runs(trades: list[dict], minutes: dict, market: str, runs: int = RUNS, seed: int = 7, progress=None) -> list[float]:
    """Net R of each random run: per trade a random minute and side, the trade's own stop distance, target in R
    (else its holding time) and this bench's fees. Stop first when both are touched in one minute. Plain Python (no
    numpy in the Sentinel venv): each path stops at its first hit."""
    import random
    ks = sorted(minutes)
    h = [float(minutes[k][1]) for k in ks]
    lo = [float(minutes[k][2]) for k in ks]
    c = [float(minutes[k][3]) for k in ks]
    n = len(ks)
    from bots.tradegenome_sentinel.strategies import costs as cm
    real = cm.model() == "real"  # cost-1: the random runs pay the same costs as the rule, or the comparison leans on it
    if market in SEGMENT:  # India charges (mostly per-order and % items): one call a run is fine at 1,000 runs
        def fee(e, xp, side, _m=market):
            return cost_pts(_m, e, xp, side, slip=not real)
    else:
        rate = fee_rate(market)

        def fee(e, xp, side):
            return rate * (e + xp) + (0.0 if real else SLIP * e)
    kind = next((t.get("entry_kind") for t in trades if t.get("entry_kind")), None)

    def cost(e, xp, side, i, j, how):
        if not real:
            return fee(e, xp, side)
        return cm.trade_pts(market, e, xp, kind, how, ks[i], ks[j], minutes, fee(e, xp, side))
    rng = random.Random(seed)
    total = [0.0] * runs
    for done, t in enumerate(trades):
        if progress:
            progress.share(done / len(trades))
        d = float(t["risk_pts"])
        tr = abs(float(t["target"]) - float(t["entry"])) / d if t.get("target") else None
        hold = int(min(max((t["exit_ms"] - t["entry_ms"]) // 60_000, 1), MAX_HOLD_MIN))
        if n <= hold + 2:
            continue
        for k in range(runs):
            i = rng.randrange(0, n - hold - 1)
            e = c[i]
            sd = 1 if rng.random() < 0.5 else -1
            stop, tgt = e - sd * d, (e + sd * d * tr if tr is not None else None)
            move, how, at = None, None, i + hold
            for j in range(i + 1, i + hold + 1):
                if (lo[j] <= stop) if sd == 1 else (h[j] >= stop):
                    move, how, at = -d, "stop", j
                    break
                if tgt is not None and ((h[j] >= tgt) if sd == 1 else (lo[j] <= tgt)):
                    move, how, at = d * tr, "target", j
                    break
            if move is None:
                move = sd * (c[i + hold] - e)
            xp = e + sd * move
            total[k] += (move - cost(e, xp, sd, i, at, how)) / d
    return total


def verdict(full: dict, sealed: dict, random_pct: float | None, second: dict | None) -> tuple[str, str]:
    """The public verdict code (publish.VERDICT_WORDS) and its basis, from past facts only."""
    basis = (f"net after fees {full['net_r']:+g}R, sealed last 2 months {sealed['net_r']:+g}R, "
             + (f"ahead of {random_pct:g} % of random runs" if random_pct is not None else "no random comparison (too few trades)")
             + (f", {second['market_name']} {second['net_r']:+g}R" if second and second.get("net_r") is not None else ""))
    if full["trades"] == 0 or full["net_r"] <= 0 or (random_pct or 0) < 80:
        return "did_not_hold_up", basis
    if (random_pct or 0) >= 95 and sealed["net_r"] > 0:
        return ("only_in" if second and second["net_r"] <= 0 else "held_up"), basis
    return "mixed", basis


def bench(st: dict, market: str, second: str | None = None, now_ms: int | None = None, minutes_of=load_minutes,
          runs: int = RUNS, progress=None) -> dict:
    """Everything the bench measures; nothing written. progress: told the trades and the random runs as they happen."""
    from bots.tradegenome_sentinel import markets
    from bots.tradegenome_sentinel.strategies import costs
    now_ms = now_ms or int(time.time() * 1000)
    eng = st.get("engine_obj") or engine(st["engine"])  # the factory hands an unapproved reading in as an object (SB-4 P3)
    w = windows(now_ms)
    start, cut, sealed_from = w["start"], w["cut"], w["sealed_from"]

    cache: dict = {}
    short: dict = {}
    fun: dict = {}
    raw: dict = {}
    warm = max(2, int(getattr(eng, "warm_days", 2)))  # a builder rule's EMAs read back their warm-up (Mark Library ema)

    def run_on(mk: str, sets: dict | None = None) -> tuple[list[dict], dict]:
        if mk not in cache:
            cache[mk] = minutes_of(mk, start - warm * DAY_MS, cut)
        mins = cache[mk]
        kw = {"since_ms": start}
        if "market" in eng.past.__code__.co_varnames:
            kw["market"] = mk
        if sets is not None:
            kw["s"] = sets
        out = eng.past(mins, **kw)
        short.setdefault(mk, out.get("short_ema") or [])
        fun.setdefault(mk, out.get("funnel"))
        rows = tracker.setups(out, start)
        if sets is None:
            raw[mk] = rows  # cost-1: the same trades priced with real costs beside the result
        ts = [t for t in priced(rows, mk, minutes=mins, ir=getattr(eng, "ir", None)) if t["exit_ms"] < cut]
        return ts, mins

    ts, mins = run_on(market)
    ts = _context(ts, mins, market, eng)
    if not mins:
        raise SystemExit(f"no candles for {market}")
    full = agg(ts)
    if progress:
        progress.trades([(t["entry_ms"], t["r"]) for t in ts])
    rr = random_runs(ts, mins, market, runs, progress=progress) if ts else []
    random_pct = round(100 * sum(x < full["net_r"] for x in rr) / len(rr), 1) if rr else None
    sealed = agg([t for t in ts if t["entry_ms"] >= sealed_from])
    rule_variants = []
    for v in (st["markets"].get(market, {}).get("bench") or {}).get("variants") or []:  # 'still fails if' rule changes
        a_ = agg(run_on(market, v["settings"])[0])
        rule_variants.append({"change": v["label"], "trades": a_["trades"], "net_r": round(a_["net_r"], 1) if a_["trades"] else None,
                              "win_pct": a_["win_pct"], "random_beaten_pct": None})
    stamp = _stamp(mins)
    first = min((t for t in mins if t >= start), default=start)  # the market's real first day of data (gold: 9 Jan 2026), not DATA_FROM
    sec = None
    if second:  # last, with the first market's candles let go: two markets' minutes at once doubled the memory
        cache.clear()
        mins = None
        ts2, _ = run_on(second)
        sec = {"market": second, "market_name": markets.get(second).name, **{k: agg(ts2)[k] for k in ("trades", "net_r")}}
    code, basis = verdict(full, sealed, random_pct, sec)
    test = {"from_ms": max(start, tracker.ist_midnight_ms(_day_of(first))), "to_ms": cut, "sealed_from_ms": sealed_from,
            "data": (f"{market.upper()} 1-minute candles from the T40's own store (private, never published) from {DATA_FROM}; "
                     f"costs = the full charges of one {market.upper()} future lot at Zerodha's published rates (the default broker, config/option_charges.json) plus "
                     + costs.words(market)
                     if market in PRIVATE else
                     f"CoinDCX 1-minute candles from {DATA_FROM}; fees {100 * fee_rate(market):g} % a side " + costs.words(market)),
            "random_runs": runs, "random_beaten_pct": random_pct, "sealed": sealed, "second_market": sec,
            "short_history": short.get(market) or [], "funnel": fun.get(market),
            "by_session": grouped(ts, tracker.session, "label"), "by_month": grouped(ts, tracker.month, "month"),
            "request": ({"id": int(rid)} if (rid := (st["markets"].get(market) or {}).get("request_id") or st.get("request_id")) else None)}
    test["real_costs"] = real_costs(raw.get(market) or [], market, mins, eng, cut)
    return {"trades": ts, "full": full, "test": test, "rule_variants": rule_variants, "verdict": code, "verdict_basis": basis, "stamp": stamp,
            "start": start, "cut": cut}


def _stamp(mins: dict) -> str:
    """The data's fingerprint: the hash of json.dumps([[ms, "o", "h", "l", "c"], …]), fed candle by candle (the whole
    text at once took about as much memory as the candles)."""
    h = hashlib.sha256(b"[")
    for i, k in enumerate(sorted(mins)):
        h.update((", " if i else "").encode() + json.dumps([k, *map(str, mins[k])]).encode())
    h.update(b"]")
    return h.hexdigest()[:16]


def _day_of(ms: int) -> str:
    """The IST calendar day (YYYY-MM-DD) of an instant, the day tracker.ist_midnight_ms counts from."""
    from datetime import UTC, datetime
    return (datetime.fromtimestamp(ms / 1000, UTC) + tracker.IST).strftime("%Y-%m-%d")


def windows(now_ms: int | None = None) -> dict:
    """The official window: data start, the cut (the IST midnight at or before one day ago) and where the sealed months
    begin. Whole IST days, so every test run on one day covers the same days; always rounded down, never into newer data."""
    now_ms = now_ms or int(time.time() * 1000)
    cut = tracker.ist_midnight_ms(_day_of(now_ms - LAG_MS))
    return {"start": tracker.ist_midnight_ms(DATA_FROM), "cut": cut, "sealed_from": cut - SEALED_DAYS * DAY_MS}


def explore(st: dict, market: str, from_ms: int, to_ms: int, minutes_of=load_minutes, runs: int = RUNS,
            now_ms: int | None = None, progress=None) -> dict:
    """An owner's look at a shorter window (Test now, period 3m / 6m / custom): the same engine, fees and random
    control, but it always ends where the sealed months begin and never gives a verdict (the official test does)."""
    w = windows(now_ms)
    lo, hi = max(int(from_ms), w["start"]), min(int(to_ms), w["sealed_from"])
    if hi <= lo:
        raise SystemExit("the window is empty once the sealed months are kept out")
    eng = st.get("engine_obj") or engine(st["engine"])  # the factory hands an unapproved reading in as an object (SB-4 P3)
    mins = minutes_of(market, lo - max(2, int(getattr(eng, "warm_days", 2))) * DAY_MS, hi)
    first = min((t for t in mins if t >= lo), default=lo)
    lo = max(lo, tracker.ist_midnight_ms(_day_of(first)))  # the test period starts where the market's data does
    kw = {"since_ms": lo}
    if "market" in eng.past.__code__.co_varnames:
        kw["market"] = market
    out = eng.past(mins, **kw)
    ts = [t for t in priced(tracker.setups(out, lo), market, minutes=mins, ir=getattr(eng, "ir", None)) if t["exit_ms"] < hi]
    full = agg(ts)
    ts = _context(ts, mins, market, eng)
    real = real_costs(tracker.setups(out, lo), market, mins, eng, hi)
    if progress:
        progress.trades([(t["entry_ms"], t["r"]) for t in ts])
    rr = random_runs(ts, {t: v for t, v in mins.items() if lo <= t < hi}, market, runs, progress=progress) if ts else []
    return {"trades": full["trades"], "net_r": full["net_r"], "win_pct": full["win_pct"],
            "random_beaten_pct": round(100 * sum(x < full["net_r"] for x in rr) / len(rr), 1) if rr else None,
            "sealed": None, "second_market": None, "verdict": None, "verdict_basis": None, "from_ms": lo, "to_ms": hi, "real_costs": real,
            "short_history": out.get("short_ema") or [], "funnel": out.get("funnel"),
            "trade_list": [{k: t.get(k) for k in ("entry_ms", "exit_ms", "conf_ms", "side", "entry", "stop", "target", "exit", "exit_kind",
                                              "status", "r", "ses", "net_pts", "level", "mfe_r", *trade_context.KEYS)} for t in ts]}


def _context(ts: list[dict], mins: dict, market: str, eng) -> list[dict]:
    """trade-context-1: the market around each stored trade (strategies/trade_context.py), for the trade report. A rule
    with no IR (a hand-coded engine) or a failure leaves the trades as they were: the report is never worth a failed test."""
    ir = getattr(eng, "ir", None)
    if not ir or not ts:
        return ts
    try:
        return trade_context.add(ts, mins, market, ir)
    except Exception as e:  # noqa: BLE001
        print(f"trade context skipped: {type(e).__name__}: {e}"[:200], flush=True)
        return ts


def baseline(st: dict, market: str, res: dict) -> dict:
    ts = res["trades"]
    weeks = (res["cut"] - res["start"]) / (7 * DAY_MS)
    unit = (Decimal(1), 4)
    sealed_from = res["test"]["sealed_from_ms"]
    per = {"Development": [t for t in ts if t["entry_ms"] < sealed_from], "Sealed last 2 months": [t for t in ts if t["entry_ms"] >= sealed_from]}
    return {"format": "tg-sentinel-baseline/1", "strategy": st["id"], "version": st["version"], "market": market,
            "settings": {}, "engine": f"{st['engine']} past, priced by strategies/bench.py",
            "built_utc": datetime.now(UTC).strftime("%Y-%m-%dT%H:%M:%SZ"),
            "data": {"file": f"instrument_bars {market} 1M", "sha256": res["stamp"], "from_ms": res["start"], "to_ms": res["cut"]},
            "stats": tracker.stats(ts, weeks, *unit) | {"net_r": res["full"]["net_r"]},
            "periods": {k: tracker.stats(v, None, *unit) | {"net_r": agg(v)["net_r"]} for k, v in per.items()},
            "by_month": tracker.split(ts, tracker.month, *unit), "by_session": tracker.split(ts, tracker.session, *unit),
            "trades": ts}


OUT = tracker.REPO / "storage" / "bot-sentinel" / "public-bench"


def path_of(sid: str, market: str, out=None):
    return (out or OUT) / f"{sid}__{market}.json"


def done(st: dict, market: str, out=None) -> bool:
    """Benched already for this rule version: the sealed months are used (a changed rule is a new version, doc 81)."""
    try:
        b = json.loads(path_of(st["id"], market, out).read_text(encoding="utf-8"))
        same = b.get("version") == str(st["version"]) and b.get("ir_hash") == ir_hash(st)
        return same and (ir_hash(st) is None or b.get("engine", 1) == _engine())
    except (OSError, ValueError):
        return False


def _engine() -> int:
    from bots.tradegenome_sentinel.strategies import ir_eval
    return ir_eval.ENGINE_VERSION


def ir_hash(st: dict) -> str | None:
    """Laravel's hash of an IR version (the sealed one-shot keys on version + hash); None for code engines."""
    if not str(st.get("engine", "")).startswith("ir:"):
        return None
    if st.get("ir_hash"):
        return st["ir_hash"]
    try:
        return engine(st["engine"]).export.get("ir_hash")
    except SystemExit:
        return None


def write(st: dict, market: str, res: dict, out=None):
    """storage/bot-sentinel/public-bench/<id>__<market>.json: the baseline + the public block; the publisher reads it
    for a registry market with status testing/tested and no paper (publish.build)."""
    p = path_of(st["id"], market, out)
    p.parent.mkdir(parents=True, exist_ok=True)
    body = {"version": str(st["version"]), "ir_hash": ir_hash(st), **({"engine": _engine()} if ir_hash(st) else {}), "built_utc": datetime.now(UTC).strftime("%Y-%m-%dT%H:%M:%SZ"),
            "baseline": baseline(st, market, res),
            "public": {"verdict": res["verdict"], "verdict_basis": res["verdict_basis"],
                       "random_beaten_pct": res["test"]["random_beaten_pct"], "test": res["test"],
                       "rule_variants": res.get("rule_variants") or []}}
    tmp = p.with_suffix(".tmp")
    tmp.write_text(json.dumps(body, indent=1), encoding="utf-8")
    tmp.replace(p)
    return p


def with_ir(reg: dict) -> dict:
    """The registry plus the Laravel-approved rule versions (strategies/ir_eval.registry_entries)."""
    from bots.tradegenome_sentinel.strategies import ir_eval
    have = {st["id"] for st in reg["strategies"]}
    return {**reg, "strategies": reg["strategies"] + ir_eval.registry_entries(taken=have)}


def due(registry: dict | None = None, out=None) -> list[tuple[dict, str]]:
    """Registry markets waiting for the bench: status "testing", an engine, not benched at this version."""
    reg = registry or with_ir(tracker.registry())
    return [(st, mk) for st in reg["strategies"] for mk, ms in st["markets"].items()
            if ms.get("status") == "testing" and st.get("engine") and not done(st, mk, out)]


def run(registry: dict | None = None, out=None, minutes_of=load_minutes, now_ms: int | None = None) -> dict:
    """Every due bench (nightly, low priority): python -m bots.tradegenome_sentinel.publiclab bench"""
    ok, failed = [], []
    registry = registry or with_ir(tracker.registry())
    for st, mk in due(registry, out):
        try:
            res = bench(st, mk, (st["markets"][mk].get("bench") or {}).get("second"), now_ms, minutes_of)
        except (SystemExit, Exception) as e:  # noqa: BLE001 - one strategy's failure never stops the others
            failed.append({"key": f"{st['id']}__{mk}", "why": str(e)[:200]})
            continue
        write(st, mk, res, out)
        ok.append({"key": f"{st['id']}__{mk}", "verdict": res["verdict"], "trades": res["full"]["trades"],
                   "net_r": res["full"]["net_r"], "request": (res["test"]["request"] or {}).get("id")})
    return {"benched": ok, "failed": failed}


def main(argv: list[str]) -> int:
    ap = argparse.ArgumentParser(prog="bench")
    ap.add_argument("id", nargs="?")
    ap.add_argument("market", nargs="?")
    ap.add_argument("--second")
    ap.add_argument("--write", action="store_true")
    a = ap.parse_args(argv)
    if not a.id:
        print(json.dumps(run(), indent=1))
        return 0
    st = tracker.find(a.id)
    if not st:
        raise SystemExit(f"{a.id} is not in strategies/registry.json")
    if a.write and done(st, a.market):
        raise SystemExit(f"{a.id} {st['version']} on {a.market} is benched already: the sealed months are used. "
                         "A changed rule is a new version (doc 81).")
    res = bench(st, a.market, a.second or (st["markets"].get(a.market, {}).get("bench") or {}).get("second"))
    print(json.dumps({"full": res["full"], "verdict": res["verdict"], "basis": res["verdict_basis"],
                      "sealed": res["test"]["sealed"], "second": res["test"]["second_market"]}, indent=1))
    if a.write:
        print("wrote", write(st, a.market, res))
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
