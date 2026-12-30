"""Strategy tracker for the /strategies page (49_STRATEGY_TRACKING.md): each tracked strategy measured three times.

  backtest  the live engine's own code run over the stored backtest history (baselines/*.json, built by
            `python -m bots.tradegenome_sentinel.strategies.tracker build <id> <market>`), so live and backtest
            differ only by the market, never by the code;
  paper     the same code on the live recorder's settled minutes after the backtest data ends ("forward"), and from
            the day the version went live ("since live");
  real      the trader's journal executions of that market, linked to the paper trade they follow (same side,
            opened within LINK_MINUTES of the paper entry).

Health compares paper with backtest (is the market still giving what the backtest saw?) and real with paper (is the
trader doing what the rule does?). Descriptive facts only; read-only; nothing here places an order or changes a live
process.
"""
from __future__ import annotations

import hashlib
import json
import math
import re
import sys
import threading
import time
from contextlib import contextmanager
from contextvars import ContextVar
from datetime import UTC, datetime, timedelta
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel.alerts import asiabo, asiafvg, ema5, emabuy, newsbr, ngfvg, rsi5232, trend200

ENGINES = {"ema5": ema5, "emabuy": emabuy, "ngfvg": ngfvg, "trend200": trend200, "asiabo": asiabo, "newsbr": newsbr, "asiafvg": asiafvg}  # registry "engine" → the live engine module (settings_of, past)
WARMUP_DAYS = {"ema5": 0, "emabuy": 7, "ngfvg": ngfvg.WINDOW_DAYS, "trend200": trend200.WINDOW_DAYS, "asiabo": asiabo.WINDOW_DAYS, "newsbr": newsbr.WINDOW_DAYS, "asiafvg": asiafvg.WINDOW_DAYS}  # extra recorded days read before the paper period (EMA 34 / 200 on 15M settle slowly)

ROOT = Path(__file__).resolve().parent
REGISTRY = ROOT / "registry.json"
REPO = ROOT.parents[2]
IST = timedelta(hours=5, minutes=30)
LINK_MINUTES = 6
EARLY = 10  # fewer paper trades than this: every check is "too early to judge"
ROLL = 20
LEVELS = ["ok", "early", "watch", "alert"]


def engine_for(st: dict, market: str):
    """The live engine module, or its per-market view where it has one (ema5, ngfvg: for_market)."""
    eng = ENGINES.get(st["engine"])
    return eng.for_market(market) if eng is not None and hasattr(eng, "for_market") else eng


def settings_for(st: dict, market: str) -> dict:
    """The version's settings on this market: a market with its own values (EMA5 silver, doc 78) lists them."""
    return (st["markets"].get(market) or {}).get("settings") or st["settings"]


def registry() -> dict:
    return json.loads(REGISTRY.read_text(encoding="utf-8"))


def find(sid: str) -> dict | None:
    hit = next((s for s in registry()["strategies"] if s["id"] == sid), None)
    return hit if hit is not None else next((s for s in ir_strategies() if s["id"] == sid), None)


def _stage_rows() -> list[dict] | None:
    """What Laravel says is on paper or live now (alerts/irpaper.keep_stages); None before the first answer."""
    try:
        return json.loads((IR_PAPER / "stages.json").read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return None


_reading: ContextVar[list | None] = ContextVar("the builder's rules, read once for the answer being made", default=None)


@contextmanager
def one_reading():
    """Inside it the builder's files are read once. The list of strategies looked every rule up four times, each look reading every
    export again: seconds on the T40 with 40 versions (28 Dec 2026)."""
    if _reading.get() is not None:
        yield
        return
    token = _reading.set([])
    try:
        yield
    finally:
        _reading.reset(token)


def ir_strategies() -> list[dict]:
    kept = _reading.get()
    if kept is None:
        return _read_ir_strategies()
    if not kept:
        kept.append(_read_ir_strategies())
    return kept[0]


def _read_ir_strategies() -> list[dict]:
    """Approved block-rule versions (Laravel's export, strategies/ir_eval.py) as strategies of the Strategies page:
    status "paper" while they are on paper, "paused" with a record but no longer running, else "tested" / "testing". A key in
    registry.json keeps that entry. A version on paper is always listed, also when a newer one of the same rule was made since."""
    try:
        from bots.tradegenome_sentinel.strategies import ir_eval
        have = {s["id"] for s in registry()["strategies"]}
        out = ir_eval.registry_entries(taken=have)
    except Exception:  # noqa: BLE001 - the page never fails for them
        return []
    on = _stage_rows()
    listed = {st["engine"] for st in out}
    for r in on or []:
        if f"ir:{r.get('version_id')}" in listed or r.get("ir_key") in have:
            continue
        try:
            st = ir_eval.entry_of(json.loads(Path(r["ir_file"]).read_text(encoding="utf-8")))
        except (OSError, ValueError, KeyError):
            continue
        out.append({**st, "id": f"{st['id']}.v{r['version_id']}"})
    runs = {(int(r["version_id"]), r["market"]): r for r in on or [] if r.get("version_id")}
    for st in out:
        vid = int(st["engine"].split(":", 1)[1])
        for mk, ms in st["markets"].items():
            r = runs.get((vid, mk))
            if r:
                ms |= {"status": "paper" if r.get("stage") == "paper" else "off paper, trade open" if r.get("stage") == "ending" else str(r.get("stage")).replace("_", " "), "since": _ist_text(r.get("since")), "run_id": r.get("run_id")}
                st["number"] = r.get("version_number")
            elif (IR_PAPER / f"v{vid}__{mk}.json").exists():
                ms["status"] = "paper" if on is None else "paused"
            elif (REPO / "storage" / "bot-sentinel" / "public-bench" / f"{st['id']}__{mk}.json").exists():
                ms["status"] = "tested"
    return out


def _ist_text(iso: str | None) -> str | None:
    return (datetime.fromisoformat(iso.replace("Z", "+00:00")).astimezone(UTC) + IST).strftime("%Y-%m-%d %H:%M") if iso else None


def markets_shown(strategies: list[dict] | None = None) -> list[dict]:
    """The registry's markets, then every other market a listed strategy trades (MCX: no Sentinel chart, no registry row)."""
    from bots.tradegenome_sentinel.options import catalog
    out = list(registry()["markets"])
    have = {m["key"] for m in out}
    more = {k for st in (ir_strategies() if strategies is None else strategies) for k in st["markets"]} - have
    for u in catalog.underlyings()["underlyings"]:
        if u.get("market") in more:
            out.append({"key": u["market"], "label": f"{u['name']} MCX", "state": "connected", "note": "MCX futures and options, prices we store every minute"})
    return out


IR_PAPER = REPO / "storage" / "bot-sentinel" / "strategy-paper"
IR_RUNS = REPO / "storage" / "bot-sentinel" / "strategy-test-runs"
INR_UNITS = {"dp": 0, "size": "the strategy's own lots", "qty": 1, "fee": "exchange charges and brokerage", "cur": "₹", "word": "₹"}
_runs: dict[Path, tuple[int, list[dict]]] = {}


def _inr_row(t: dict) -> dict:
    """An option trade of a builder rule as a page row: money in rupees after charges, no points and no R."""
    legs = [lg for lg in t.get("legs") or [] if not lg.get("again")]
    words = {"CE": "call", "PE": "put", "FUT": "future"}
    side = " · ".join(f"{sd} {' + '.join(words.get(lg['kind'], lg['kind']) for lg in legs if lg['side'] == sd)}" for sd in ("sell", "buy") if any(lg["side"] == sd for lg in legs))
    net, now = t.get("net_inr"), t.get("status") == "open"
    ends = [lg.get("exit_ms") for lg in t.get("legs") or [] if lg.get("exit_ms")]
    return {"side": side or "options", "entry_ms": t["entry_ms"], "conf_ms": t.get("conf_ms"), "exit_ms": None if now else max(ends, default=t.get("exit_ms")),
            "status": "open" if now else "win" if net > 0 else "loss", "net_pts": None if now else str(net), "net_usd": None if now else net, "now_inr": net if now else None,
            "skipped": False, "entry": None, "stop": None, "target": None, "exit": None, "risk_pts": None, "exit_kind": t.get("position_exit") or t.get("exit_kind"),
            "legs": [{"role": "sold" if lg["side"] == "sell" else "bought", "strike": lg.get("strike"), "typ": lg["kind"], "expiry": lg.get("expiry"), "open_px": lg.get("entry"),
                      "close_ms": None if now and not lg.get("stopped") else lg.get("exit_ms")} for lg in t.get("legs") or []]}


def _run_trades(run_id: int | None) -> list[dict] | None:
    """The trades of the version's newest finished backtest, read once per file."""
    p = IR_RUNS / f"run-{run_id}.json"
    try:
        mt = p.stat().st_mtime_ns
    except OSError:
        return None
    hit = _runs.get(p)
    if hit is None or hit[0] != mt:
        res = json.loads(p.read_text(encoding="utf-8"))
        hit = _runs[p] = (mt, [_inr_row({**t, "status": "closed"}) for t in res.get("trade_list") or [] if t.get("net_inr") is not None and t.get("entry_ms")])
        while len(_runs) > 40:
            _runs.pop(next(iter(_runs)))
    return hit[1]


def _ir_detail(st: dict, market: str, out: dict) -> dict:
    """A block rule on the Strategies page: its bench result (public-bench) or, for option legs, its newest backtest, and its
    paper record (alerts/irpaper.py)."""
    from bots.tradegenome_sentinel import markets as mk_mod
    lots, dp = Decimal(1), mk_mod.get(market).dp if market in mk_mod.keys() else 2
    out["units"] = {"dp": dp, "size": "1 unit", "qty": 1, "fee": "bench fees", "cur": "$"}
    ms = st["markets"].get(market) or {}
    b = None
    try:
        b = json.loads((REPO / "storage" / "bot-sentinel" / "public-bench" / f"{st['id']}__{market}.json").read_text(encoding="utf-8"))
    except (OSError, ValueError):
        pass
    base = b["baseline"] if b and b.get("version") == str(st["version"]) else None
    vid = st["engine"].split(":", 1)[1]
    try:
        rec = json.loads((IR_PAPER / f"v{vid}__{market}.json").read_text(encoding="utf-8"))
    except (OSError, ValueError):
        rec = None
    inr = (rec or {}).get("unit") == "inr" or bool(ms.get("run_id")) and base is None
    rows: list[dict] = []
    if inr:
        out["units"], dp = INR_UNITS, 0
        ts = _run_trades(ms.get("run_id"))
        if ts:
            base = {"version": st["version"], "settings": None, "engine": "the builder's backtest", "built_utc": None,
                    "data": {"from_ms": ts[0]["entry_ms"], "to_ms": ts[-1]["entry_ms"], "file": f"test {ms['run_id']}", "sha256": ""}, "stats": stats(ts, None, lots, dp),
                    "periods": {}, "by_month": split(ts, month, lots, dp), "by_session": {}, "trades": ts}
        rows = [_inr_row(t) for t in (rec or {}).get("trades") or [] if t.get("net_inr") is not None]
        rows += [_inr_row({**t, "status": "open"}) for t in (rec or {}).get("open") or [] if t.get("legs")]
    elif rec:
        rows = [{**t, "skipped": False} for t in rec.get("trades") or []]
    out["baseline"] = None if base is None else {k: base.get(k) for k in ("version", "settings", "engine", "built_utc", "data", "stats",
                                                                            "periods", "by_month", "by_session")}
    out["backtest_trades"] = tag([t for t in base["trades"] if t.get("entry_ms")], market) if base else []
    fwd = taken(rows)
    since = int(datetime.fromisoformat(rec["since"]).timestamp() * 1000) if rec and rec.get("since") else None
    if rec is None and ms.get("status") != "paper":
        out["paper"] = None
    else:
        weeks = max((out["now_ms"] - (since or out["now_ms"])) / (7 * 86_400_000), 0.01)
        got = stats(fwd, weeks, lots, dp)
        out["paper"] = {"first_ms": since, "after_ms": since or 0, "since_ms": since, "stats": got, "since_live": got, **({"money": rec.get("summary")} if inr and rec else {}),
                        "by_month": split(fwd, month, lots, dp), "by_session": split(fwd, session, lots, dp) if not inr else {}, "setups": tag(rows[::-1], market),
                        "open": sum(x["status"] == "open" for x in rows), "void": 0, "atr_skipped": 0, "skipped": 0}
        out["_raw"] = {"rows": rows, "all_rows": fwd, "bt": base["trades"] if base else [], "since": since, "after": since or 0, "lots": lots, "dp": dp,
                       "fee": None, "ctx": {"market": market, "base_full": base, "strategy": st}, "base_stats": (base or {}).get("stats") or {}, "real": None}
    out["strategy"] = {**st, "rules": [{"step": r["title"], "text": r["text"]} for r in (st.get("sheet") or {}).get("rules") or []]}
    out["by_condition"] = {}
    out["settings"] = {"ok": True, "diffs": [], "live": None}
    out["real"] = None
    out["sessions"] = {"note": "block rule: backtest and paper by session are in the tables above" if not inr else "The backtest and every trade by day are on the version's own page in the builder."}
    out["health"] = health(base["stats"], out["paper"]["stats"], fwd, True, None) if base and out["paper"] and fwd else None
    return out


# ---- trades and their measures --------------------------------------------------------------------------------------

def session(ms: int) -> str:
    """The world session of an instant, from the one session catalog (config/sessions.json, doc 75): Asia, London,
    LDN/NY overlap, NY or After-hours, in each city's local time (daylight saving followed)."""
    from bots.tradegenome_sentinel import session_catalog
    return session_catalog.label(session_catalog.session_of(ms))


def month(ms: int) -> str:
    return (datetime.fromtimestamp(ms / 1000, UTC) + IST).strftime("%Y-%m")


def ist_midnight_ms(day: str) -> int:
    """IST midnight of YYYY-MM-DD, or the IST moment of "YYYY-MM-DD HH:MM" (a strategy that went live mid-day)."""
    date_part, _, clock = day.partition(" ")
    y, m, d = map(int, date_part.split("-"))
    hh, mm = map(int, clock.split(":")) if clock else (0, 0)
    return int((datetime(y, m, d, hh, mm, tzinfo=UTC) - IST).timestamp() * 1000)


def setups(past_out: dict, after_ms: int = 0) -> list[dict]:
    """Every setup of an engine's past result entering after `after_ms`, with its risk; closed, open, skipped, void
    and (EMA buy) ATR-skipped."""
    out = []
    for x in past_out["setups"]:
        if x["entry_ms"] <= after_ms:
            continue
        risk = (abs(Decimal(x["stop"]) - Decimal(x["entry"])) if x.get("stop") and x.get("entry") else None)
        out.append({k: x.get(k) for k in ("side", "entry_ms", "exit_ms", "entry", "stop", "target", "exit", "status",
                                          "net_pts", "net_usd", "skipped", "gap_ms", "ret_ms", "conf_ms", "exit_kind", "ratio")}
                   | {k: x[k] for k in ("r", "level", "why", "strength", "best_r") if k in x}  # EMA200 trendline F1 facts
                   | {"risk_pts": None if risk is None else str(risk)})
    return out


def taken(rows: list[dict]) -> list[dict]:
    """The trades the rule counts: not skipped, closed at the stop or the target."""
    return [x for x in rows if not x["skipped"] and x["status"] in ("win", "loss")]


def stats(trades: list[dict], weeks: float | None = None, lots=None, dp: int = 2) -> dict:
    lots = ema5.LOTS if lots is None else lots
    n = len(trades)
    out = {"trades": n, "weeks": None if weeks is None else round(weeks, 1)}
    if not n:
        return out
    pts = [Decimal(t["net_pts"]) for t in trades]
    wins = [p for t, p in zip(trades, pts) if t["status"] == "win"]
    losses = [p for t, p in zip(trades, pts) if t["status"] != "win"]
    total = sum(pts, Decimal(0))
    mean = total / n
    sd = math.sqrt(sum(float(p - mean) ** 2 for p in pts) / (n - 1)) if n > 1 else 0.0
    eq = peak = dd = Decimal(0)
    streak = worst = 0
    for p in pts:
        eq += p
        peak, dd = max(peak, eq), max(dd, peak - eq)
        streak = streak + 1 if p <= 0 else 0
        worst = max(worst, streak)
    gw, gl = sum((p for p in pts if p > 0), Decimal(0)), -sum((p for p in pts if p <= 0), Decimal(0))
    risks = [Decimal(t["risk_pts"]) for t in trades if t.get("risk_pts")]
    r2 = lambda v: float(round(v, dp))
    money = lambda v: float(round(v, 2))
    out |= {"wins": len(wins), "losses": len(losses), "win_pct": money(Decimal(100 * len(wins)) / n), "net_pts": r2(total),
            "net_usd": money(total * lots), "avg_pts": r2(mean), "sd_pts": round(sd, dp),
            "avg_win_pts": r2(sum(wins, Decimal(0)) / len(wins)) if wins else None,
            "avg_loss_pts": r2(sum(losses, Decimal(0)) / len(losses)) if losses else None,
            "pf": money(gw / gl) if gl else None, "worst_dd_usd": money(dd * lots), "worst_streak": worst,
            "avg_risk_pts": r2(sum(risks, Decimal(0)) / len(risks)) if risks else None,
            "per_week": round(n / weeks, 1) if weeks else None}
    return out


def split(trades: list[dict], by, lots=None, dp: int = 2) -> dict:
    groups: dict[str, list] = {}
    for t in trades:
        groups.setdefault(by(t["entry_ms"]), []).append(t)
    return {k: {kk: v for kk, v in stats(g, None, lots, dp).items() if kk in ("trades", "wins", "win_pct", "net_usd", "avg_pts", "pf")}
            for k, g in sorted(groups.items())}


# ---- conditions (doc 97 §13): what each strategy is split by, declared in the registry -----------------------------
#
# A condition is a fact of the market at the setup, recorded the same way for every record, never a filter (a filter
# is a new version, doc 81). Each strategy lists its conditions in registry.json ("conditions"); each condition has
# one function here that labels a list of trades. "session" exists for the backtest too (baseline.by_session); the
# others are paper-only until the baselines carry them (C3).

CONDITION_LABELS = {"session": "Session", "ema200_15m": "15M EMA200", "bias": "Bias (4H 1H 30M 15M)", "bias_4h": "4H trend",
                    "bias_1d": "1D trend", "vol_1h": "1H volatility"}
BIAS_CONDS = ("bias", "bias_4h", "bias_1d", "vol_1h")  # doc 106: read from market_bias_runs at each entry
LIQ_CONDS = ("liq_flow", "liq_tp", "liq_sl", "liq_last")  # owner 9 Dec 2026: the chart's liquidity at each entry
CONDITION_LABELS.update({"liq_flow": "Liquidity flow (last take)", "liq_tp": "Liquidity toward the TP", "liq_sl": "Liquidity behind the SL",
                         "liq_last": "Last liquidity taken"})


CONDITION_LABELS["grade"] = "Grade (A / B / C)"  # owner 10 Dec 2026: config/setup_grades.json, the card's own grade


_LIQ_CACHE: dict = {}


def trade_values(market: str, trades: list[dict], settings: dict | None = None) -> list[dict | None]:
    """For the Strategies page: each trade's liquidity reading at its entry minute, from its market's chart
    (/api/live/liquidity_at). A trade without an entry price gets its entry minute's open from the bar store; a rule
    with a risk-multiple target (EMA5: 1R) gets that target back. None where nothing could be read.
    Here and not in context/liquidity_context.py (30 Dec 2026): context/ opens no database."""
    import urllib.request

    from bots.tradegenome_sentinel import appmap
    from bots.tradegenome_sentinel.alerts import store
    from bots.tradegenome_sentinel.context import liquidity_context as lq
    m = store.MARKETS[market]
    need = [int(t["entry_ms"]) for t in trades if t.get("entry") in (None, "")]
    opens = {}
    if need:
        from bots.tradegenome_sentinel.store import instrument_bars
        from bots.tradegenome_sentinel.store.db import connect
        conn = connect()
        try:
            iid = instrument_bars.instrument_id(conn, m.pair)
            with conn.cursor() as c:
                for i in range(0, len(need), 400):
                    part = need[i:i + 400]
                    c.execute("SELECT TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', ts_utc) * 1000, open FROM instrument_bars WHERE instrument_id=%s "
                              "AND granularity='m1' AND ts_utc IN (" + ",".join(["%s"] * len(part)) + ")",
                              (iid, *[datetime.fromtimestamp(x / 1000, UTC).strftime("%Y-%m-%d %H:%M:%S") for x in part]))
                    opens.update({int(a): float(b) for a, b in c.fetchall()})
        finally:
            conn.close()
    pts = []
    for t in trades:
        e = float(t["entry"]) if t.get("entry") not in (None, "") else opens.get(int(t["entry_ms"]))
        pts.append(e)
    pics: dict[str, dict] = {}
    q = [f"{int(t['entry_ms'])}:{e}" for t, e in zip(trades, pts) if e is not None]
    for i in range(0, len(q), 200):
        with urllib.request.urlopen(appmap.local_url(m.port, "/api/live/liquidity_at?at=" + ",".join(q[i:i + 200])), timeout=60) as r:
            pics.update(json.loads(r.read().decode("utf-8")).get("at") or {})
    tr_r = Decimal(str((settings or {}).get("target_r") or 0)) if (settings or {}).get("target_mode") == "risk" else None
    out = []
    for t, e in zip(trades, pts):
        pic = pics.get(str(int(t["entry_ms"])))
        if pic is None or e is None or t.get("side") not in ("long", "short"):
            out.append(None)
            continue
        sgn = -1 if t["side"] == "short" else 1
        risk = float(t["risk_pts"]) if t.get("risk_pts") else None
        stop = float(t["stop"]) if t.get("stop") not in (None, "") else (e - sgn * risk if risk else None)
        tp = float(t["target"]) if t.get("target") not in (None, "") else (e + sgn * risk * float(tr_r) if risk and tr_r else None)
        tr = lq.for_trade(pic, t["side"], e, stop, tp)
        last = pic.get("last_taken") or {}
        out.append({"flow": tr["flow"] or "none", "tp": tr["tp"] or "none", "sl": tr["sl"] or "none",
                    "last": f"{last.get('side', 'none')}-{last.get('after', 'none')}"})
    return out


def _liq_vals(trades: list[dict], ctx: dict) -> list[dict | None]:
    key = (ctx["market"], tuple(int(t["entry_ms"]) for t in trades))
    vals = _LIQ_CACHE.get(key)
    if vals is None:
        st = ctx.get("strategy") or {}
        vals = trade_values(ctx["market"], trades, settings_for(st, ctx["market"]) if st else None)
        _LIQ_CACHE.clear() if len(_LIQ_CACHE) > 50 else None
        _LIQ_CACHE[key] = vals
    return vals


GRADE_SNAP_FACTS = {"bias", "trend", "trend_or_bias", "vol"}


def grade_values(trades: list[dict], ctx: dict) -> list[str | None]:
    """Each trade's grade by its strategy × market recipe, with the very function the card uses (context/setup_grade.py),
    from the facts as known at its entry: the bias record, the chart's liquidity, the 15M EMA200 side. "not set" without
    a recipe. Always the current recipe, so a changed recipe re-grades the backtest and paper at once."""
    from bots.tradegenome_sentinel.context import setup_grade as G
    st = ctx.get("strategy") or {}
    r = G.recipe(st.get("engine"), ctx["market"])
    if not r or not r.get("facts"):
        return ["not set"] * len(trades)
    need = {f.get("fact") for f in r["facts"]}
    snaps = {}
    if need & GRADE_SNAP_FACTS:
        from bots.tradegenome_sentinel.alerts import store
        from bots.tradegenome_sentinel.marks import bias as mark_bias
        snaps = mark_bias.snaps_at(store.MARKETS[ctx["market"]].pair, sorted({int(t["entry_ms"]) for t in trades}))
    liq = _liq_vals(trades, ctx) if need & {"liq_flow", "liq_tp"} else [None] * len(trades)
    e200: dict = {}
    if "ema200" in need:
        if ctx.get("ema200_values") is not None:
            e200 = {int(k): v for k, v in ctx["ema200_values"].items()}
        elif ctx.get("ema200_minutes"):
            e200 = ema5.ema200_sides(ctx["ema200_minutes"], [t["entry_ms"] for t in trades])
    out = []
    for t, lv in zip(trades, liq):
        ms = int(t["entry_ms"])
        tr = None if lv is None else {k: (None if lv[k] == "none" else lv[k]) for k in ("flow", "tp")}
        side = e200.get(ms)
        g = G.grade(st.get("engine"), ctx["market"], t.get("side"), ms, float(t["risk_pts"]) if t.get("risk_pts") else None,
                    snaps.get(ms), {"trade": tr} if tr else None, {"side": side} if side else None)
        out.append(g["grade"] if g else None)
    return out


def condition_values(cond: str, trades: list[dict], ctx: dict) -> list[str | None]:
    if cond == "session":
        return [session(t["entry_ms"]) for t in trades]
    if cond == "ema200_15m":
        sides = ema5.ema200_sides(ctx.get("ema200_minutes") or {}, [t["entry_ms"] for t in trades])
        return [sides.get(t["entry_ms"]) for t in trades]
    if cond == "grade":
        return grade_values(trades, ctx)
    if cond in LIQ_CONDS:
        vals = _liq_vals(trades, ctx)
        k = cond[4:]
        return [None if v is None else v[k] for v in vals]
    if cond in BIAS_CONDS:
        from bots.tradegenome_sentinel.alerts import store
        from bots.tradegenome_sentinel.context import bias_record as br
        from bots.tradegenome_sentinel.marks import bias as mark_bias
        snaps = mark_bias.snaps_at(store.MARKETS[ctx["market"]].pair, sorted({int(t["entry_ms"]) for t in trades}))
        def val(t):
            sn = snaps.get(int(t["entry_ms"]))
            if not sn:
                return None
            if cond == "bias":
                return br.relation(t.get("side"), sn) if sn["bias"] is not None else None
            if cond == "vol_1h":
                return sn["vol"].get("1H")
            return br.tf_relation(t.get("side"), sn["labels"].get("4H" if cond == "bias_4h" else "1D"))
        return [val(t) for t in trades]
    raise KeyError(f"unknown condition {cond!r}")


def split_values(trades: list[dict], values: list[str | None], lots=None, dp: int = 2) -> dict:
    groups: dict[str, list] = {}
    for t, v in zip(trades, values):
        groups.setdefault(v or "not known", []).append(t)
    return {k: {kk: v for kk, v in stats(g, None, lots, dp).items() if kk in ("trades", "wins", "win_pct", "net_usd", "avg_pts", "pf")}
            for k, g in sorted(groups.items())}


def conditions_path(st: dict, market: str) -> Path | None:
    rel = (st["markets"].get(market) or {}).get("baseline")
    return ROOT / rel.replace(".json", "_conditions.json") if rel else None


def build_conditions(sid: str, market: str) -> Path:
    """The backtest trades' conditions (doc 97 §13 C3), beside the baseline, never changing it: each declared
    condition that needs market data (now ema200_15m) labelled for every baseline trade from the same minutes the
    baseline was built from, with the same code as the alerts and the paper split."""
    st = find(sid)
    base = baseline(st, market) if st else None
    if not st or base is None:
        raise SystemExit(f"no baseline for {sid} on {market}")
    trades = [t for t in base["trades"] if t.get("entry_ms")]
    values: dict[str, dict[str, str | None]] = {}
    if "ema200_15m" in (st.get("conditions") or []):
        if market == "xau":
            rows = json.loads((REPO / "storage/bot-backtest/xau_usdt_1m.json").read_bytes())["rows"]
            minutes = {int(r["time"]): tuple(Decimal(str(r[k])) for k in ("open", "high", "low", "close")) for r in rows}
        else:
            from bots.tradegenome_sentinel.alerts import store
            from bots.tradegenome_sentinel.store import instrument_bars
            from bots.tradegenome_sentinel.store.db import connect
            conn = connect()
            minutes = {int(t): (Decimal(str(o)), Decimal(str(h)), Decimal(str(lo)), Decimal(str(x)))
                       for t, o, h, lo, x in instrument_bars.minutes(conn, store.MARKETS[market].pair, 0, base["data"]["to_ms"])}
            conn.close()
        sides = ema5.ema200_sides(minutes, [t["entry_ms"] for t in trades])
        values["ema200_15m"] = {str(t["entry_ms"]): sides.get(t["entry_ms"]) for t in trades}
    p = conditions_path(st, market)
    p.write_text(json.dumps({"format": "tg-sentinel-conditions/1", "strategy": sid, "version": st["version"], "market": market,
                             "baseline_sha256": base["data"].get("sha256"), "built_utc": datetime.now(UTC).strftime("%Y-%m-%dT%H:%M:%SZ"),
                             "values": values}, indent=1), encoding="utf-8")
    return p


def backtest_by(cond: str, st: dict, market: str, base_full: dict | None, lots=None, dp: int = 2) -> dict | None:
    """The backtest split by a condition: session from the baseline itself; others from the conditions file, only
    when it was built from this very baseline (same data stamp)."""
    if base_full is None:
        return None
    trades = taken([{**t, "skipped": False} for t in base_full["trades"] if t.get("entry_ms")])
    if cond == "session":
        return split(trades, session, lots, dp)
    if cond in BIAS_CONDS or cond in LIQ_CONDS:
        return split_values(trades, condition_values(cond, trades, {"market": market, "strategy": st}), lots, dp)
    if cond == "grade":
        return split_values(trades, grade_values(trades, {"market": market, "strategy": st,
                                                          "ema200_values": _file_values(st, market, base_full).get("ema200_15m") or {}}), lots, dp)
    p = conditions_path(st, market)
    if p is None or not p.exists():
        return None
    got = json.loads(p.read_text(encoding="utf-8"))
    if got.get("baseline_sha256") != base_full["data"].get("sha256") or cond not in got.get("values", {}):
        return None
    vals = got["values"][cond]
    return split_values(trades, [vals.get(str(t["entry_ms"])) for t in trades], lots, dp)


def real_by(cond: str, candidates: list[dict], links: dict, ctx: dict) -> dict:
    """Your closed real trades that follow a rule trade (doc 97 §13 C4), grouped by that rule trade's condition: the
    condition is the market's at the setup, so a real trade gets its paper twin's label. Money is the journal's."""
    pairs = [(p, links[p["entry_ms"]]) for p in candidates if p["entry_ms"] in links and links[p["entry_ms"]]["status"] == "closed"]
    vals = condition_values(cond, [p for p, _ in pairs], ctx) if pairs else []
    groups: dict[str, list] = {}
    for (_, r), v in zip(pairs, vals):
        groups.setdefault(v or "not known", []).append(r)
    out = {}
    for k, rs in sorted(groups.items()):
        pnl = sum((Decimal(str(r["realized_pnl"])) for r in rs if r.get("realized_pnl") is not None), Decimal(0))
        wins = sum(1 for r in rs if r.get("realized_pnl") is not None and Decimal(str(r["realized_pnl"])) > 0)
        out[k] = {"trades": len(rs), "wins": wins, "win_pct": round(100 * wins / len(rs), 2), "net_usd": float(round(pnl, 2))}
    return out


def by_condition(st: dict, paper: list[dict], base: dict | None, ctx: dict, lots=None, dp: int = 2) -> dict:
    """Every declared condition: the paper trades split by it, and the backtest where the baseline carries it."""
    out = {}
    for cond in st.get("conditions") or []:
        try:
            bt = (backtest_by(cond, st, ctx["market"], ctx.get("base_full"), lots, dp) if ctx.get("market")
                  else (base or {}).get("by_session") if cond == "session" else None)
            out[cond] = {"label": CONDITION_LABELS.get(cond, cond),
                         "paper": split_values(paper, condition_values(cond, paper, ctx), lots, dp),
                         "backtest": bt}
        except Exception as e:  # noqa: BLE001 - one condition failing never hides the others or the page
            out[cond] = {"label": CONDITION_LABELS.get(cond, cond), "error": f"{type(e).__name__}: {e}"[:160]}
    return out


# ---- every trade's own labels (owner 6 Dec 2026: "every trade or number must be analysed and open in story") -----------
#
# The page's tables count trades by month, session, trading day and condition; each trade carries the same labels, made
# by the same functions as those tables, so a tap on any number shows exactly the trades behind it (strategies.js).

def tag(rows: list[dict], market: str, key: str = "entry_ms", conds: dict | None = None) -> list[dict]:
    """Copies of the rows with ses (the session label of the market's set, as the session table), tday (the market's
    trading day, as the period card's day by day) and c (condition → value, as by_condition) added."""
    from bots.tradegenome_sentinel import session_catalog as sc
    from bots.tradegenome_sentinel.strategies import periods
    out = []
    for x in rows:
        ms = x.get(key)
        extra = {} if ms is None else {"ses": sc.label(sc.session_of(int(ms), market)), "tday": periods.trading_day(int(ms), market).isoformat()}
        c = {k: v[str(ms)] if str(ms) in v else v.get(ms) for k, v in (conds or {}).items() if ms is not None and (str(ms) in v or ms in v)}
        out.append({**x, **extra, **({"c": c} if c else {})})
    return out


def _file_values(st: dict, market: str, base_full: dict | None) -> dict:
    """condition → {entry_ms: value} from the conditions file, only when built from this very baseline."""
    p = conditions_path(st, market)
    if base_full is None or p is None or not p.exists():
        return {}
    got = json.loads(p.read_text(encoding="utf-8"))
    return dict(got.get("values", {})) if got.get("baseline_sha256") == base_full["data"].get("sha256") else {}


def backtest_conds(st: dict, market: str, base_full: dict | None) -> dict:
    """condition → {entry_ms: value} for the backtest trades, from the conditions file built from this very baseline."""
    out = _file_values(st, market, base_full)
    if base_full is not None:
        trades = [t for t in base_full["trades"] if t.get("entry_ms")]
        for cond in [c for c in st.get("conditions") or [] if c in BIAS_CONDS or c in LIQ_CONDS]:
            try:
                out[cond] = {str(t["entry_ms"]): v for t, v in zip(trades, condition_values(cond, trades, {"market": market, "strategy": st}))}
            except Exception:  # noqa: BLE001 - the store may be away: those trades stay unlabelled
                pass
        if "grade" in (st.get("conditions") or []):
            try:
                out["grade"] = {str(t["entry_ms"]): v for t, v in zip(trades, grade_values(
                    trades, {"market": market, "strategy": st, "ema200_values": out.get("ema200_15m") or {}}))}
            except Exception:  # noqa: BLE001
                pass
    return out


def paper_conds(st: dict, rows: list[dict], ctx: dict) -> dict:
    """condition → {entry_ms: value} for the paper rows, by the same condition_values as by_condition."""
    out = {}
    for cond in st.get("conditions") or []:
        if cond == "session":
            continue
        try:
            out[cond] = {x["entry_ms"]: v for x, v in zip(rows, condition_values(cond, rows, ctx))}
        except Exception:  # noqa: BLE001 - a condition that cannot be read leaves its trades unlabelled
            pass
    return out


# ---- baseline (backtest through the live engine) --------------------------------------------------------------------

def build_baseline(sid: str, market: str) -> Path:
    """Run the live engine over the stored backtest history from the development start; write the baseline file."""
    from bots.tradegenome_sentinel.instrument import profile as ip

    st = find(sid)
    if st and st["engine"] == "rsi5232":
        return _build_rsi5232_baseline(st, market)
    if st and st["engine"] == "ngfvg" and market in ngfvg.MARKETS:
        return _build_ngfvg_baseline(st, market)
    if st and st["engine"] == "trend200" and market == "xau":
        return _build_trend200_baseline(st, market)
    if st and st["engine"] == "asiabo" and market == "xau":
        return _build_asiabo_baseline(st, market)
    if st and st["engine"] == "asiafvg" and market == "xau":
        return _build_asiafvg_baseline(st, market)
    if st and st["engine"] == "newsbr" and market in newsbr.MARKETS:
        return _build_newsbr_baseline(st, market)
    if st and st["engine"] == "ema5" and market != "xau" and market in ema5.UNITS:
        return _build_ema5_market_baseline(st, market)
    if not st or st["engine"] not in ENGINES or market != "xau":
        raise SystemExit(f"no baseline builder for {sid} on {market}")
    eng = ENGINES[st["engine"]]
    src = REPO / "storage/bot-backtest/xau_usdt_1m.json"
    raw = src.read_bytes()
    rows = json.loads(raw)["rows"]
    minutes = {int(r["time"]): tuple(Decimal(str(r[k])) for k in ("open", "high", "low", "close")) for r in rows}
    settings = eng.settings_of(st["settings"])
    periods = ip.get(market).periods
    start = int(periods["development"][0].timestamp() * 1000)
    rows_all = setups(eng.past(minutes, settings, 10_000), start)
    end_ms = max(minutes) + 60_000
    weeks = (end_ms - start) / (7 * 86_400_000)
    bounds = [("development", periods["development"]), ("validation", periods["validation"]), ("holdout", periods["holdout"])]
    tk = taken(rows_all)
    per = {}
    for name, (a, b) in bounds:
        lo, hi = int(a.timestamp() * 1000), int(b.timestamp() * 1000) if b else end_ms
        part = [t for t in tk if lo <= t["entry_ms"] < hi]
        per[name] = stats(part, (hi - lo) / (7 * 86_400_000)) | {"from_ms": lo, "to_ms": hi}
    out = {"format": "tg-sentinel-baseline/1", "strategy": sid, "version": st["version"], "market": market,
           "settings": settings, "engine": f"alerts/{st['engine']}.py past (the live engine's code)",
           "built_utc": datetime.now(UTC).strftime("%Y-%m-%dT%H:%M:%SZ"),
           "data": {"file": "storage/bot-backtest/xau_usdt_1m.json", "sha256": hashlib.sha256(raw).hexdigest()[:16],
                    "from_ms": start, "to_ms": end_ms},
           "stats": stats(tk, weeks), "periods": per, "by_month": split(tk, month), "by_session": split(tk, session),
           "trades": [{k: t[k] for k in ("side", "entry_ms", "exit_ms", "status", "net_pts", "risk_pts")} for t in tk]}
    p = ROOT / st["markets"][market]["baseline"]
    p.write_text(json.dumps(out, indent=1), encoding="utf-8")
    return p


# ---- RSI 52/32 NIFTY options (doc 104): an options position, not a price setup --------------------------------------
#
# The paper record is the alert loop's own (alerts/rsi5232_live.py fills at live Kotak bid / ask): one row per closed
# position, entered at its signal, exited at the opposite signal, with the net points of every leg (rolls included)
# after NSE charges. There is no stop, so no risk and no R. The baseline is the research backtest at NSE closing
# prices (its signals are the live engine's, 172 of 173 identical; doc 104 §5). Money is rupees for 1 lot.

RSI5232_UNITS = {"dp": 2, "size": "1 lot (65)", "qty": 65, "fee": "NSE charges", "cur": "₹"}
RSI5232_DEV_END = "2025-01-01"  # PREREGISTRATION.md: development to 31 Dec 2024, confirmation after


def rsi5232_row(t: dict) -> dict:
    net = t.get("net_pts")
    return {"side": f"sell {t['side']}", "entry_ms": t["since_ms"], "exit_ms": t.get("until_ms"),
            "status": ("open" if net is None else "win" if net > 0 else "loss"), "net_pts": None if net is None else str(net),
            "net_usd": None, "skipped": False, "entry": None, "stop": None, "target": None, "exit": None, "risk_pts": None,
            "joined": bool(t.get("joined")), "legs": t.get("legs"), "why": t.get("why"), "key": t.get("key")}


def rsi5232_state_key(st: dict) -> str:
    """The alert store key of a version's paper record (alerts/rsi5232.VERSIONS): 0.1 'rsi5232', 0.2 'rsi5232_v02'."""
    return next((v["state"] for v in rsi5232.VERSIONS if v["version"] == st["version"]), "rsi5232")


def _rsi5232_paper(market: str, state_key: str = "rsi5232") -> list[dict]:
    from bots.tradegenome_sentinel.alerts import store  # noqa: PLC0415
    m = store.MARKETS.get(market)
    r = ((store.load_state(m) or {}).get(state_key) or {}) if m else {}
    rows = [rsi5232_row(t) for t in r.get("trades") or []]
    if r.get("pos"):
        p = r["pos"]
        rows.append(rsi5232_row({"side": p["side"], "since_ms": p["since_ms"], "joined": p.get("joined"),
                                 "legs": p.get("closed", []) + p.get("legs", []), "net_pts": None, "key": p.get("key")}))
    return rows


def _rsi5232_detail(st: dict, market: str, out: dict, base: dict | None, paper_rows=None) -> dict:
    lots, dp = rsi5232.LOT, 2
    out["units"] = RSI5232_UNITS
    rows = _rsi5232_paper(market, rsi5232_state_key(st)) if paper_rows is None else paper_rows
    ms = st["markets"].get(market) or {}
    since = ist_midnight_ms(ms["since"]) if ms.get("since") else None
    first = min((x["entry_ms"] for x in rows), default=None)
    fwd = taken(rows)
    weeks = (out["now_ms"] - (first or out["now_ms"])) / (7 * 86_400_000)
    out["paper"] = {"first_ms": first, "after_ms": since or 0, "since_ms": since, "stats": stats(fwd, weeks or None, lots, dp),
                    "since_live": stats(fwd, weeks or None, lots, dp), "by_month": split(fwd, month, lots, dp), "by_session": {},
                    "setups": rows[::-1], "open": sum(x["status"] == "open" for x in rows), "void": 0, "atr_skipped": 0,
                    "skipped": 0, "joined": sum(x["joined"] for x in rows)}
    ctx = {"market": market, "base_full": base, "strategy": st}
    out["_raw"] = {"rows": rows, "all_rows": fwd, "bt": [], "since": since, "after": since or 0, "lots": lots, "dp": dp,
                   "fee": None, "ctx": ctx, "base_stats": (base or {}).get("stats") or {}, "real": None}
    out["by_condition"] = {}
    out["settings"] = {"ok": True, "diffs": [], "live": None}
    out["real"] = None
    out["sessions"] = {"note": "NSE has one session (09:15–15:30): no session table"}
    out["health"] = health(base["stats"], out["paper"]["stats"], fwd, True, None) if base else None
    if base:  # every backtest trade with its number: the Strategies page opens its Story view (doc 104 §3)
        bt = "bt" if st["version"] == "0.1" else f"bt{st['version']}"  # story ids: rsi5232|bt|n (0.1), rsi5232|bt0.2|n
        out["backtest_trades"] = tag([{**t, "n": i + 1, "story": f"rsi5232|{bt}|{i + 1}"} for i, t in enumerate(base["trades"])], market)
    out["paper"]["setups"] = tag(out["paper"]["setups"], market)
    return out


def rsi5232_backtest_csv(st: dict, market: str) -> Path:
    """The research backtest the baseline is built from (one row per leg, NSE closing prices): the version's own file
    (`backtest_csv` in its registry market) or the 0.1 study's results/backtest_d30.csv."""
    ms = st["markets"][market]
    if ms.get("backtest_csv"):
        return REPO / "docs/AiBot/TradeGenomeSentinel" / ms["backtest_csv"]
    return REPO / "docs/AiBot/TradeGenomeSentinel" / ms["research"] / "results/backtest_d30.csv"


def rsi5232_backtest_rows(market: str, version: str = "0.1") -> dict[int, list[dict]]:
    """The backtest's legs by trade number (the CSV's `trade`; baseline trades are the same, in entry order) — the Story
    view tells one of them (alerts/rsi5232.story). `version`: the registry entry of that RSI 52/32 version."""
    import csv  # noqa: PLC0415
    st = next(s for s in registry()["strategies"] if s["engine"] == "rsi5232" and s["version"] == version)
    by: dict[int, list[dict]] = {}
    for r in csv.DictReader(rsi5232_backtest_csv(st, market).read_text(encoding="utf-8").splitlines()):
        by.setdefault(int(r["trade"]), []).append(r)
    return by


def _build_rsi5232_baseline(st: dict, market: str) -> Path:
    """The research backtest's trades (strategy_library/entries/rsi-5232-nifty/research/…/results/backtest_d30.csv:
    one row per leg, NSE closing prices) as the baseline; costs = today's charges (config/option_charges.json) + slippage. A trade enters at its signal day's 15:30
    close and exits at the close of its last leg's day."""
    import csv  # noqa: PLC0415
    ms = st["markets"][market]
    src = rsi5232_backtest_csv(st, market)
    raw = src.read_bytes()
    close_ms = lambda d: int((datetime.fromisoformat(d + "T15:30:00+05:30")).timestamp() * 1000)  # noqa: E731
    by: dict[str, dict] = {}
    rows: dict[str, list[dict]] = {}
    for r in csv.DictReader(raw.decode("utf-8").splitlines()):
        rows.setdefault(r["trade"], []).append(r)
        t = by.setdefault(r["trade"], {"side": r["side"], "entry_ms": close_ms(r["open_day"]), "exit_ms": 0, "net": Decimal(0)})
        t["entry_ms"] = min(t["entry_ms"], close_ms(r["open_day"]))
        t["exit_ms"] = max(t["exit_ms"], close_ms(r["close_day"]))
    for n, t in by.items():  # costs = today's NSE option charges (options/charges.py) + the backtest slippage, as the story
        t["net"] = sum((Decimal(str(lg["net_pts"])) for lg in rsi5232.backtest_legs(rows[n])), Decimal(0))
    trades = sorted(({"side": f"sell {t['side']}", "entry_ms": t["entry_ms"], "exit_ms": t["exit_ms"],
                      "status": "win" if t["net"] > 0 else "loss", "net_pts": str(round(t["net"], 2)), "risk_pts": None,
                      "skipped": False} for t in by.values()), key=lambda x: x["entry_ms"])
    lots = rsi5232.LOT
    split_ms = int(datetime.fromisoformat(RSI5232_DEV_END + "T00:00:00+05:30").timestamp() * 1000)
    lo, hi = trades[0]["entry_ms"], trades[-1]["exit_ms"]
    wk = lambda a, b: (b - a) / (7 * 86_400_000)  # noqa: E731
    dev = [t for t in trades if t["entry_ms"] < split_ms]
    conf = [t for t in trades if t["entry_ms"] >= split_ms]
    out = {"format": "tg-sentinel-baseline/1", "strategy": st["id"], "version": st["version"], "market": market,
           "settings": st["settings"], "engine": "research scripts/backtest.py rule d30 (NSE closes; signals = alerts/rsi5232.py)",
           "charges": __import__("bots.tradegenome_sentinel.options.charges", fromlist=["x"]).current()["id"],
           "built_utc": datetime.now(UTC).strftime("%Y-%m-%dT%H:%M:%SZ"),
           "data": {"file": str(src.relative_to(REPO)), "sha256": hashlib.sha256(raw).hexdigest()[:16], "from_ms": lo, "to_ms": hi},
           "stats": stats(trades, wk(lo, hi), lots), "periods": {
               "development (2021–24, rule picked)": stats(dev, wk(lo, split_ms), lots) | {"from_ms": lo, "to_ms": split_ms},
               "confirmation (2025–26)": stats(conf, wk(split_ms, hi), lots) | {"from_ms": split_ms, "to_ms": hi}},
           "by_month": split(trades, month, lots), "by_session": {}, "trades": trades}
    p = ROOT / ms["baseline"]
    p.write_text(json.dumps(out, indent=1), encoding="utf-8")
    return p


def _build_ema5_market_baseline(st: dict, market: str) -> Path:
    """EMA5 on a market other than gold (doc 78): the live engine in that market's values over its archived minutes in
    the database, from the development start to the day its live recorder starts (`backtest_to` in the registry);
    the recordings after it are the paper record."""
    from bots.tradegenome_sentinel.alerts import store
    from bots.tradegenome_sentinel.instrument import profile as ip
    from bots.tradegenome_sentinel.store.db import connect

    mk = st["markets"][market]
    eng = ema5.for_market(market)
    ms = lambda d: int(datetime.fromisoformat(d).replace(tzinfo=UTC).timestamp() * 1000)  # noqa: E731
    end_ms = ms(mk["backtest_to"])
    conn = connect()
    from bots.tradegenome_sentinel.store import instrument_bars
    minutes = {int(t): (Decimal(str(o)), Decimal(str(h)), Decimal(str(lo)), Decimal(str(x)))
               for t, o, h, lo, x in instrument_bars.minutes(conn, store.MARKETS[market].pair, 0, end_ms)}
    conn.close()
    settings = eng.settings_of(settings_for(st, market))
    periods = {k: v for k, v in ip.get(market).periods.items() if k != "warm-up"}
    start = int(periods["development"][0].timestamp() * 1000)
    tk = taken(setups(eng.past(minutes, settings, 10_000), start))
    unit = (eng.LOTS, eng.PTS_DP)
    per = {}
    for name, (a, b) in periods.items():
        lo, hi = int(a.timestamp() * 1000), min(int(b.timestamp() * 1000) if b else end_ms, end_ms)
        per[name] = stats([t for t in tk if lo <= t["entry_ms"] < hi], (hi - lo) / (7 * 86_400_000), *unit) | {"from_ms": lo, "to_ms": hi}
    stamp = hashlib.sha256(json.dumps([[t, *map(str, v)] for t, v in sorted(minutes.items())]).encode()).hexdigest()[:16]
    out = {"format": "tg-sentinel-baseline/1", "strategy": st["id"], "version": st["version"], "market": market,
           "settings": settings, "engine": "alerts/ema5.py past (the live engine's code, this market's values)",
           "built_utc": datetime.now(UTC).strftime("%Y-%m-%dT%H:%M:%SZ"),
           "data": {"file": f"instrument_bars {store.MARKETS[market].pair}", "sha256": stamp, "from_ms": start, "to_ms": end_ms},
           "stats": stats(tk, (end_ms - start) / (7 * 86_400_000), *unit), "periods": per,
           "by_month": split(tk, month, *unit), "by_session": split(tk, session, *unit),
           "trades": [{k: t[k] for k in ("side", "entry_ms", "exit_ms", "status", "net_pts", "risk_pts")} for t in tk]}
    p = ROOT / mk["baseline"]
    p.write_text(json.dumps(out, indent=1), encoding="utf-8")
    return p


def _build_ngfvg_baseline(st: dict, market: str) -> Path:
    """FVG after CHoCH: the live engine over the market's archived minutes in the database."""
    from bots.tradegenome_sentinel.instrument import profile as ip

    eng = ngfvg.for_market(market)
    minutes = eng.history_minutes()
    periods = ip.get(market).periods
    start = int(periods["development"][0].timestamp() * 1000)
    end_ms = max(minutes) + 60_000
    rows_all = setups(eng.past(minutes))
    tk = taken(rows_all)
    unit = (eng.LOTS, eng.PTS_DP)
    per = {}
    for name, (a, b) in periods.items():
        lo, hi = int(a.timestamp() * 1000), int(b.timestamp() * 1000) if b else end_ms
        per[name] = stats([t for t in tk if lo <= t["entry_ms"] < hi], (hi - lo) / (7 * 86_400_000), *unit) | {"from_ms": lo, "to_ms": hi}
    stamp = hashlib.sha256(json.dumps([[t, *map(str, v)] for t, v in sorted(minutes.items())]).encode()).hexdigest()[:16]
    out = {"format": "tg-sentinel-baseline/1", "strategy": st["id"], "version": st["version"], "market": market, "settings": ngfvg.settings_of(),
           "engine": "alerts/ngfvg.py past (the live engine's code)", "built_utc": datetime.now(UTC).strftime("%Y-%m-%dT%H:%M:%SZ"),
           "data": {"file": f"instrument_bars {eng.pair}", "sha256": stamp, "from_ms": start, "to_ms": end_ms},
           "stats": stats(tk, (end_ms - start) / (7 * 86_400_000), *unit), "periods": per, "by_month": split(tk, month, *unit), "by_session": split(tk, session, *unit),
           "trades": [{k: t[k] for k in ("side", "entry_ms", "exit_ms", "status", "net_pts", "net_usd", "risk_pts", "entry", "stop", "target", "exit", "exit_kind", "conf_ms")} for t in tk]}
    p = ROOT / st["markets"][market]["baseline"]
    p.write_text(json.dumps(out, indent=1), encoding="utf-8")
    return p


ASIABO_PERIODS = {"Development 19 Feb – 23 Jun": ("2026-02-19", "2026-06-24"), "Validation 24 Jun – 16 Aug": ("2026-06-24", "2026-08-17"),
                  "Holdout 17 Aug – 8 Dec": ("2026-08-17", "2026-12-09")}


def _build_asiabo_baseline(st: dict, market: str, minutes: dict | None = None) -> Path:
    """Asia box breakout 1.0 (doc 105): the live engine over gold's archived minutes in the database (warm-up from 19 Jan),
    London days from 19 Feb to the go-live day (`backtest_to`, IST midnight); the research's 124 trades / +51.9R."""
    mk = st["markets"][market]
    start, end_ms = ist_midnight_ms("2026-02-19"), ist_midnight_ms(mk["backtest_to"])
    if minutes is None:
        minutes = asiabo.history_minutes(ist_midnight_ms("2026-01-19"), end_ms)
    minutes = {t: v for t, v in minutes.items() if t < end_ms}
    tk = taken(setups(asiabo.past(minutes, since_ms=start)))
    unit = (asiabo.LOTS, asiabo.PTS_DP)
    per = {}
    for name, (a, b) in ASIABO_PERIODS.items():
        lo, hi = ist_midnight_ms(a), min(ist_midnight_ms(b), end_ms)
        per[name] = stats([t for t in tk if lo <= t["entry_ms"] < hi], (hi - lo) / (7 * 86_400_000), *unit) | {"from_ms": lo, "to_ms": hi,
                    "net_r": round(sum(float(t["r"]) for t in tk if lo <= t["entry_ms"] < hi), 2)}
    stamp = hashlib.sha256(json.dumps([[t, *map(str, v)] for t, v in sorted(minutes.items())]).encode()).hexdigest()[:16]
    keep = ("side", "entry_ms", "exit_ms", "status", "net_pts", "net_usd", "risk_pts", "entry", "stop", "target", "exit", "exit_kind", "conf_ms")
    out = {"format": "tg-sentinel-baseline/1", "strategy": st["id"], "version": st["version"], "market": market,
           "settings": asiabo.settings_of(), "engine": "alerts/asiabo.py past (the live engine's code)",
           "built_utc": datetime.now(UTC).strftime("%Y-%m-%dT%H:%M:%SZ"),
           "data": {"file": f"instrument_bars {asiabo.PAIR}", "sha256": stamp, "from_ms": start, "to_ms": end_ms},
           "stats": stats(tk, (end_ms - start) / (7 * 86_400_000), *unit) | {"net_r": round(sum(float(t["r"]) for t in tk), 2)},
           "periods": per, "by_month": split(tk, month, *unit), "by_session": split(tk, session, *unit),
           "trades": [{k: t[k] for k in keep} | {"r": t["r"]} for t in tk]}
    p = ROOT / mk["baseline"]
    p.write_text(json.dumps(out, indent=1), encoding="utf-8")
    return p


ASIAFVG_PERIODS = {"Jan – Jun 2026 (first half)": ("2026-01-11", "2026-06-26"), "Jun – go-live 2026 (second half)": ("2026-06-26", None)}


def _build_asiafvg_baseline(st: dict, market: str, minutes: dict | None = None) -> Path:
    """Asia sweep FVG 5M 1.0 (doc 112): the live engine over gold's minutes in the database, sessions from 11 Jan to the
    go-live day (`backtest_to`, IST midnight); the research's 48 trades / +21.95R (PREREGISTRATION_10)."""
    mk = st["markets"][market]
    start, end_ms = ist_midnight_ms("2026-01-11"), ist_midnight_ms(mk["backtest_to"])
    if minutes is None:
        minutes = asiafvg.history_minutes(ist_midnight_ms("2026-01-09"), end_ms)
    minutes = {t: v for t, v in minutes.items() if t < end_ms}
    tk = taken(setups(asiafvg.past(minutes, since_ms=start)))
    unit = (asiafvg.LOTS, asiafvg.PTS_DP)
    per = {}
    for name, (a, b) in ASIAFVG_PERIODS.items():
        lo, hi = ist_midnight_ms(a), min(ist_midnight_ms(b), end_ms) if b else end_ms
        per[name] = stats([t for t in tk if lo <= t["entry_ms"] < hi], (hi - lo) / (7 * 86_400_000), *unit) | {"from_ms": lo, "to_ms": hi,
                    "net_r": round(sum(float(t["r"]) for t in tk if lo <= t["entry_ms"] < hi), 2)}
    stamp = hashlib.sha256(json.dumps([[t, *map(str, v)] for t, v in sorted(minutes.items())]).encode()).hexdigest()[:16]
    keep = ("side", "entry_ms", "exit_ms", "status", "net_pts", "net_usd", "risk_pts", "entry", "stop", "target", "exit", "exit_kind", "conf_ms")
    out = {"format": "tg-sentinel-baseline/1", "strategy": st["id"], "version": st["version"], "market": market,
           "settings": asiafvg.settings_of(), "engine": "alerts/asiafvg.py past (the live engine's code)",
           "built_utc": datetime.now(UTC).strftime("%Y-%m-%dT%H:%M:%SZ"),
           "data": {"file": f"instrument_bars {asiafvg.PAIR}", "sha256": stamp, "from_ms": start, "to_ms": end_ms},
           "stats": stats(tk, (end_ms - start) / (7 * 86_400_000), *unit) | {"net_r": round(sum(float(t["r"]) for t in tk), 2)},
           "periods": per, "by_month": split(tk, month, *unit), "by_session": split(tk, session, *unit),
           "trades": [{k: t[k] for k in keep} | {"r": t["r"]} for t in tk]}
    p = ROOT / mk["baseline"]
    p.write_text(json.dumps(out, indent=1), encoding="utf-8")
    return p


NEWSBR_PERIODS = {"Jan – Jun 2026": ("2026-01-01", "2026-07-01"), "Jul – go-live 2026": ("2026-07-01", None)}


def _build_newsbr_baseline(st: dict, market: str, minutes: dict | None = None) -> Path:
    """News bracket 1.0 (doc 107): the live engine over the market's archived minutes in the database, every Fed / CPI /
    jobs release up to the go-live moment (`backtest_to`, IST); research gold 29 + the 6 Nov jobs report = 30 trades."""
    mk = st["markets"][market]
    start, end_ms = ist_midnight_ms("2026-01-01"), ist_midnight_ms(mk["backtest_to"])
    if minutes is None:
        minutes = newsbr.history_minutes(market, ist_midnight_ms("2025-12-28"), end_ms)
    minutes = {t: v for t, v in minutes.items() if t < end_ms}
    evs = [e for e in newsbr.events() if e[0] < end_ms]
    tk = taken(setups(newsbr.past(minutes, since_ms=start, market=market, evs=evs)))
    unit = (newsbr.unit(market)["lots"], newsbr.unit(market)["dp"])
    per = {}
    for name, (a, b) in NEWSBR_PERIODS.items():
        lo, hi = ist_midnight_ms(a), (ist_midnight_ms(b) if b else end_ms)
        rows = [t for t in tk if lo <= t["entry_ms"] < hi]
        per[name] = stats(rows, (hi - lo) / (7 * 86_400_000), *unit) | {"from_ms": lo, "to_ms": hi,
                                                                       "net_r": round(sum(float(t["r"]) for t in rows), 2)}
    stamp = hashlib.sha256(json.dumps([[t, *map(str, v)] for t, v in sorted(minutes.items())]).encode()).hexdigest()[:16]
    keep = ("side", "entry_ms", "exit_ms", "status", "net_pts", "net_usd", "risk_pts", "entry", "stop", "target", "exit",
            "exit_kind", "conf_ms", "event", "both_sides")
    out = {"format": "tg-sentinel-baseline/1", "strategy": st["id"], "version": st["version"], "market": market,
           "settings": newsbr.settings_of(), "engine": "alerts/newsbr.py past (the live engine's code)",
           "built_utc": datetime.now(UTC).strftime("%Y-%m-%dT%H:%M:%SZ"),
           "data": {"file": f"instrument_bars {newsbr.unit(market)['pair']}", "sha256": stamp, "from_ms": start, "to_ms": end_ms,
                    "releases": len(evs)},
           "stats": stats(tk, (end_ms - start) / (7 * 86_400_000), *unit) | {"net_r": round(sum(float(t["r"]) for t in tk), 2)},
           "periods": per, "by_month": split(tk, month, *unit), "by_session": split(tk, session, *unit),
           "trades": [{k: t.get(k) for k in keep} | {"r": t["r"]} for t in tk]}
    p = ROOT / mk["baseline"]
    p.write_text(json.dumps(out, indent=1), encoding="utf-8")
    return p


TREND200_PERIODS = {"Jan – Jul 2026": ("2026-01-09", "2026-08-01"), "Aug – 8 Nov 2026": ("2026-08-01", "2026-11-09")}
TREND200_TO = "2026-11-09"  # the research data ended 8 Nov 23:59 UTC; paper (forward) starts here


def _build_trend200_baseline(st: dict, market: str) -> Path:
    """EMA200 trendline F1: the live engine over gold's archived minutes in the database, to the end of the research data."""
    ms = lambda d: int(datetime.fromisoformat(d).replace(tzinfo=UTC).timestamp() * 1000)  # noqa: E731
    end_ms = ms(TREND200_TO)
    minutes = trend200.history_minutes(0, end_ms)
    start = min(minutes)
    rows_all = setups(trend200.past(minutes))
    tk = taken(rows_all)
    unit = (trend200.LOTS, trend200.PTS_DP)
    per = {}
    for name, (a, b) in TREND200_PERIODS.items():
        lo, hi = max(ms(a), start), ms(b)
        per[name] = stats([t for t in tk if lo <= t["entry_ms"] < hi], (hi - lo) / (7 * 86_400_000), *unit) | {"from_ms": lo, "to_ms": hi}
    stamp = hashlib.sha256(json.dumps([[t, *map(str, v)] for t, v in sorted(minutes.items())]).encode()).hexdigest()[:16]
    keep = ("side", "entry_ms", "exit_ms", "status", "net_pts", "net_usd", "risk_pts", "entry", "stop", "target", "exit", "exit_kind", "conf_ms")
    out = {"format": "tg-sentinel-baseline/1", "strategy": st["id"], "version": st["version"], "market": market,
           "settings": trend200.settings_of(), "engine": "alerts/trend200.py past (the live engine's code)",
           "built_utc": datetime.now(UTC).strftime("%Y-%m-%dT%H:%M:%SZ"),
           "data": {"file": f"instrument_bars {trend200.PAIR}", "sha256": stamp, "from_ms": start, "to_ms": end_ms},
           "stats": stats(tk, (end_ms - start) / (7 * 86_400_000), *unit) | {"net_r": round(sum(float(t["r"]) for t in tk), 2)},
           "periods": per, "by_month": split(tk, month, *unit), "by_session": split(tk, session, *unit),
           "trades": [{k: t[k] for k in keep} | {"r": t["r"], "level": t["level"]} for t in tk],
           "no_trade": {"weak": sum(x["why"] == "weak" for x in rows_all), "stop": sum(x["why"] == "stop" for x in rows_all),
                        "busy": sum(bool(x["skipped"]) for x in rows_all)}}
    p = ROOT / st["markets"][market]["baseline"]
    p.write_text(json.dumps(out, indent=1), encoding="utf-8")
    return p


def sessions_baseline_path(st: dict, market: str) -> Path | None:
    rel = (st["markets"].get(market) or {}).get("baseline")
    return None if not rel else ROOT / rel.replace(".json", "_sessions.json")


def build_sessions_baseline(sid: str, market: str, out: Path | None = None) -> Path:
    """Doc 76: a rule with its own time window (engine HAS_WINDOW) gets an all-session baseline for its session table —
    the live engine's past_all over the same history as its baseline. Other rules' baselines already cover every hour."""
    st = find(sid)
    if not st or st["engine"] != "ngfvg" or market not in ngfvg.MARKETS:
        raise SystemExit(f"{sid} on {market}: no time window, its baseline already covers every session")
    base = baseline(st, market)
    eng = ngfvg.for_market(market)
    minutes = {t: v for t, v in eng.history_minutes().items() if t < base["data"]["to_ms"]}
    tk = taken(setups(eng.past_all(minutes), base["data"]["from_ms"]))
    keep = ("side", "entry_ms", "exit_ms", "status", "net_pts", "net_usd", "risk_pts", "entry", "stop", "target", "exit", "exit_kind", "conf_ms")
    body = {"format": "tg-sentinel-sessions-baseline/1", "strategy": sid, "version": st["version"], "market": market,
            "rule": "every signal its own trade at any hour (past_all), rule otherwise unchanged",
            "built_utc": datetime.now(UTC).strftime("%Y-%m-%dT%H:%M:%SZ"), "data": base["data"],
            "trades": [{k: t[k] for k in keep} for t in tk]}
    p = out or sessions_baseline_path(st, market)
    p.write_text(json.dumps(body, indent=1), encoding="utf-8")
    return p


def baseline(st: dict, market: str) -> dict | None:
    rel = (st["markets"].get(market) or {}).get("baseline")
    if not rel:
        return None
    try:
        return json.loads((ROOT / rel).read_text(encoding="utf-8"))
    except OSError:
        return None


# ---- real trades (journal) ------------------------------------------------------------------------------------------

def _avg(legs, side):
    q = sum((Decimal(l["quantity"]) for l in legs if l["side"] == side), Decimal(0))
    if not q:
        return None, Decimal(0)
    return sum((Decimal(l["quantity"]) * Decimal(l["price"]) for l in legs if l["side"] == side), Decimal(0)) / q, q


def real_trade(j: dict) -> dict:
    short = j["direction"] == "short"
    legs = [l for l in j["legs"] if l.get("price") and l.get("quantity")]
    entry, qty = _avg(legs, "sell" if short else "buy")
    exit_, _ = _avg(legs, "buy" if short else "sell")
    pts = None if entry is None or exit_ is None or j["status"] != "closed" else ((entry - exit_) if short else (exit_ - entry))
    return {"id": j["id"], "side": "short" if short else "long", "opened_ms": j["opened_ms"], "closed_ms": j["closed_ms"],
            "status": j["status"], "entry": None if entry is None else str(round(entry, 2)),
            "exit": None if exit_ is None else str(round(exit_, 2)), "quantity": str(qty), "gross_pts": None if pts is None else str(round(pts, 2)),
            "realized_pnl": j["realized_pnl"], "currency": j["currency"], "strategy": j["strategy"], "url": j["journal_url"],
            "how": j.get("opened_by") or "hand"}


def link(paper: list[dict], real: list[dict]) -> tuple[dict, list[dict]]:
    """paper entry_ms → real trade (same side, opened within LINK_MINUTES of the paper entry, nearest first, each real
    trade used once); and the real trades that follow no paper trade."""
    used, out = set(), {}
    win = LINK_MINUTES * 60_000
    for p in sorted(paper, key=lambda x: x["entry_ms"]):
        best = min((r for r in real if r["id"] not in used and r["side"] == p["side"] and r["opened_ms"] is not None
                    and abs(r["opened_ms"] - p["entry_ms"]) <= win), key=lambda r: abs(r["opened_ms"] - p["entry_ms"]), default=None)
        if best:
            used.add(best["id"])
            out[p["entry_ms"]] = best
    return out, [r for r in real if r["id"] not in used]


def execution_gap(paper: list[dict], links: dict, fee=None, lots=None, dp: int = 2) -> dict:
    """Linked pairs: entry slippage (points against the trader: + = worse than the paper entry) and the result gap."""
    pairs = [(p, links[p["entry_ms"]]) for p in paper if p["entry_ms"] in links]
    slips, gaps = [], []
    for p, r in pairs:
        if r["entry"] and p["entry"]:
            d = Decimal(r["entry"]) - Decimal(p["entry"])
            slips.append(-d if p["side"] == "short" else d)
        if r["gross_pts"] is not None and p["status"] in ("win", "loss"):
            paper_gross = Decimal(p["net_pts"]) + (Decimal(p["entry"]) + Decimal(p["exit"])) * (ema5.FEE if fee is None else fee)
            gaps.append(Decimal(r["gross_pts"]) - paper_gross)
    avg = lambda xs: float(round(sum(xs, Decimal(0)) / len(xs), dp)) if xs else None
    return {"signals": len(paper), "taken": len(pairs), "skipped": len(paper) - len(pairs),
            "taken_pct": round(100 * len(pairs) / len(paper), 1) if paper else None,
            "avg_entry_slip_pts": avg(slips), "avg_result_gap_pts": avg(gaps),
            "result_gap_usd": float(round(sum(gaps, Decimal(0)) * (ema5.LOTS if lots is None else lots), 2)) if gaps else None}


# ---- doc 101 §3: facts only (owner 30 Nov 2026) ---------------------------------------------------------------------
MIN_N = 20  # below this a number is shown as "too early", never judged
HOWS = ("hand", "one_click", "auto")


def _paper_gross(p: dict, fee) -> Decimal:
    return Decimal(p["net_pts"]) + (Decimal(p["entry"]) + Decimal(p["exit"])) * (ema5.FEE if fee is None else fee)


def gap_by_how(paper: list[dict], links: dict, fee=None) -> dict:
    """Q2 · what execution costs, on the SAME setups: real − paper result in R (before fees) and the entry slippage in
    R, per how the trade was taken (hand · one_click · auto). R = the paper setup's own risk."""
    out = {}
    for how in HOWS:
        gaps, slips = [], []
        for p in paper:
            r = links.get(p["entry_ms"])
            if not r or r.get("how", "hand") != how or not p.get("risk_pts") or Decimal(p["risk_pts"]) <= 0:
                continue
            risk = Decimal(p["risk_pts"])
            if r["entry"] and p["entry"]:
                d = Decimal(r["entry"]) - Decimal(p["entry"])
                slips.append((-d if p["side"] == "short" else d) / risk)
            if r["gross_pts"] is not None and p["status"] in ("win", "loss"):
                gaps.append((Decimal(r["gross_pts"]) - _paper_gross(p, fee)) / risk)
        n = len(gaps)
        avg = lambda xs: float(round(sum(xs, Decimal(0)) / len(xs), 3)) if xs else None  # noqa: E731
        out[how] = {"trades": n, "early": n < MIN_N, "gap_r": avg(gaps), "gap_r_total": float(round(sum(gaps, Decimal(0)), 2)) if gaps else None,
                    "slip_r": avg(slips)}
    return out


def _same(a, b) -> bool:
    try:
        return a is not None and b is not None and Decimal(str(a)) == Decimal(str(b))
    except Exception:  # noqa: BLE001
        return False


def _iso_ms(v) -> int | None:
    try:
        return int(datetime.fromisoformat(str(v).replace("Z", "+00:00")).timestamp() * 1000)
    except (TypeError, ValueError):
        return None


def missed(paper: list[dict], links: dict, engine: str, market: str, decisions: list[dict], auto_rows: list[dict],
           offers: dict) -> dict:
    """Q3 · every paper trade with no real trade, with ONE reason worked out from the records (doc 101 §5) and what it
    made on paper (R); summed per reason. Nothing is typed by hand."""
    # one record explains one setup: each decision / Left goes to the FIRST setup at or after it (same side + entry)
    open_ = sorted((p for p in paper if p["entry_ms"] not in links), key=lambda p: p["entry_ms"])

    def assign(items, ok, at_of, within_ms) -> dict:
        out = {}
        for at, it in sorted(((at_of(x), x) for x in items), key=lambda t: t[0] or 0):
            if at is None:
                continue
            p = next((p for p in open_ if p["entry_ms"] not in out and at <= p["entry_ms"] <= at + within_ms and ok(it, p)), None)
            if p is not None:
                out[p["entry_ms"]] = it
        return out

    by_auto = assign([a for a in auto_rows if a.get("market") == market and (a.get("signal") or {}).get("engine") == engine],
                     lambda a, p: a["signal"].get("side") == p["side"] and _same(a["signal"].get("entry"), p["entry"]),
                     lambda a: int(a["signal"].get("at_ms") or 0) or None, 86_400_000)
    side_of = lambda v: {"sell": "short", "buy": "long"}.get(str(v or "").lower(), str(v or "").lower())  # noqa: E731 - cards say SELL / BUY
    by_left = assign([d for d in decisions if d.get("market") == market and d.get("engine") == engine],
                     lambda d, p: side_of(d.get("side")) == p["side"], lambda d: _iso_ms(d.get("at")), 6 * 3_600_000)

    def reason(p: dict) -> tuple[str, str | None]:
        a = by_auto.get(p["entry_ms"])
        if a is not None:
            if a.get("outcome") == "skip":
                failed = [g["name"] for g in a.get("gates") or [] if g.get("ok") is False and g.get("level") == "hard"]
                if "tested window" in failed:
                    return "outside_window", None
                return (f"check:{failed[0]}", a.get("why")) if failed else ("check:size", a.get("why"))
            o = offers.get(str(a.get("hash", ""))[:12]) or {}
            st = o.get("state")
            if st == "expired":
                return "offer_expired", None
            if st in ("refused", "failed", "cancelled"):
                return f"{'not_filled' if st == 'cancelled' else 'refused'}", o.get("note")
            return "offered_not_placed", None
        d = by_left.get(p["entry_ms"])  # the setup's Telegram card: what you answered on it
        if d is not None:
            note = "; ".join(n["text"] for n in d.get("notes") or [])[:120] or None
            if d.get("action") == "left":
                return "left", note
            if d.get("action") == "took":
                return "took_unlinked", note  # you said Took, but no journal trade on that side within 6 min of the entry
            return "no_answer", note
        return "unknown", None

    rows, by = [], {}
    for p in paper:
        if p["entry_ms"] in links or p["status"] not in ("win", "loss") or not p.get("risk_pts") or Decimal(p["risk_pts"]) <= 0:
            continue
        code, note = reason(p)
        r = Decimal(p["net_pts"]) / Decimal(p["risk_pts"])
        rows.append({"entry_ms": p["entry_ms"], "side": p["side"], "entry": p["entry"], "reason": code, "note": note,
                     "paper_r": float(round(r, 2))})
        k = code.split(":")[0] if code.startswith("refused") else code
        b = by.setdefault(k, {"setups": 0, "paper_r": Decimal(0)})
        b["setups"] += 1
        b["paper_r"] += r
    return {"setups": len(rows), "early": len(rows) < MIN_N,
            "by_reason": {k: {"setups": v["setups"], "paper_r": float(round(v["paper_r"], 2))} for k, v in sorted(by.items(), key=lambda kv: -kv[1]["setups"])},
            "rows": rows[::-1]}


def _records() -> tuple[list[dict], list[dict], dict]:
    """The decisions (Left / Took), the auto job's log and its offers: read-only, each from its owner."""
    from bots.tradegenome_sentinel.auto import offers as O  # noqa: PLC0415
    from bots.tradegenome_sentinel.auto.log import read  # noqa: PLC0415
    from bots.tradegenome_sentinel.decisions import core as decisions  # noqa: PLC0415
    try:
        dec = decisions.trades()
    except Exception:  # noqa: BLE001
        dec = []
    return dec, read(), O.load()


# ---- report periods (owner 5 Dec 2026: yesterday, this week, last month, a day range …) -----------------------------
#
# A period is cut from the rows the cached answer was built from, so every card in a period uses the same code as the
# full page: stats(), sessions.table(), by_condition(), execution_gap(), gap_by_how(), missed(). The backtest is not
# cut: it stays the yardstick, and "expected" is the backtest's range for the period's number of trades.

def expected(base_stats: dict, n: int, lots=None, dp: int = 2) -> dict | None:
    """What n trades of the backtest add up to: mean ± 1.96 sd √n points (the health check's range, summed)."""
    if not n or base_stats.get("avg_pts") is None or base_stats.get("sd_pts") is None:
        return None
    lots = ema5.LOTS if lots is None else lots
    mid, half = Decimal(str(base_stats["avg_pts"])) * n, Decimal(str(base_stats["sd_pts"])) * Decimal(str(1.96 * math.sqrt(n)))
    r = lambda v: float(round(v, dp))  # noqa: E731
    m = lambda v: float(round(v * Decimal(str(lots)), 2))  # noqa: E731
    return {"trades": n, "mid_pts": r(mid), "low_pts": r(mid - half), "high_pts": r(mid + half),
            "mid_usd": m(mid), "low_usd": m(mid - half), "high_usd": m(mid + half)}


def period_view(st: dict, market: str, out: dict, raw: dict | None, per) -> dict:
    from bots.tradegenome_sentinel.strategies import periods  # noqa: PLC0415
    from bots.tradegenome_sentinel.strategies import sessions as sess_mod  # noqa: PLC0415
    view = per.as_dict()
    if raw is None:
        return view | {"error": "no live record on this market"}
    lots, dp, since, after = raw["lots"], raw["dp"], raw["since"], raw["after"]
    rows = [x for x in raw["rows"] if per.holds(x["entry_ms"])]
    fwd = taken(rows)
    days = (per.last - per.first).days + 1
    s = stats(fwd, days / 7 if days >= 7 else None, lots, dp)
    rc = sess_mod.cell(fwd, lots)
    s |= {"total_r": rc.get("total_r"), "avg_r": rc.get("avg_r"),
          "open": sum(x["status"] in ("waiting", "open") and not x["skipped"] for x in rows),
          "skipped": sum(bool(x["skipped"]) for x in rows)}
    exp = expected(raw["base_stats"], len(fwd), lots, dp)
    if exp and s.get("net_pts") is not None:
        got = Decimal(str(s["net_pts"]))
        exp["where"] = "below" if got < Decimal(str(exp["low_pts"])) else "above" if got > Decimal(str(exp["high_pts"])) else "within"
    by_day: dict[str, list] = {}
    for t in fwd:
        by_day.setdefault(periods.trading_day(t["entry_ms"], market).isoformat(), []).append(t)
    view |= {"paper_from_ms": after, "since_ms": since, "early": len(fwd) < EARLY, "stats": s, "expected": exp,
             "by_day": {d: sess_mod.cell(ts, lots) for d, ts in sorted(by_day.items())},
             "setup_ms": [x["entry_ms"] for x in rows]}
    real_all = raw.get("real")
    real_in = [r for r in real_all or [] if per.holds(r.get("opened_ms"))]
    all_in = [x for x in raw["all_rows"] if per.holds(x["entry_ms"])]
    try:
        view["sessions"] = sess_mod.table(market, raw["bt"] or [], all_in, [x for x in all_in if since and x["entry_ms"] >= since],
                                          real_in if real_all is not None else None, lots)
    except Exception as e:  # noqa: BLE001
        view["sessions"] = {"error": f"{type(e).__name__}: {e}"[:200]}
    view["by_condition"] = by_condition(st, fwd, out.get("baseline"), raw["ctx"], lots, dp)
    if real_all is not None:
        links, cands = raw["links"], [x for x in raw["candidates"] if per.holds(x["entry_ms"])]
        view["real"] = {"trades": len(real_in), "result": sess_mod.real_cell(real_in), "linked": sum(x["entry_ms"] in links for x in cands),
                        "off_rule": tag([r for r in raw["off"] if per.holds(r.get("opened_ms"))], market, "opened_ms"),
                        "gap": execution_gap(cands, links, raw["fee"], lots, dp), "by_how": gap_by_how(cands, links, raw["fee"])}
        dec, auto_rows, book = raw["records"]
        view["missed"] = missed([x for x in cands if since and x["entry_ms"] >= since], links, st["engine"], market, dec, auto_rows, book)
        for cond, v in view["by_condition"].items():
            if "error" not in v:
                try:
                    v["real"] = real_by(cond, cands, links, raw["ctx"])
                except Exception as e:  # noqa: BLE001
                    v["real_error"] = f"{type(e).__name__}: {e}"[:160]
    else:
        view["real"] = out.get("real")
    return view


# ---- health ---------------------------------------------------------------------------------------------------------

GRADE_MIN = 10  # paper trades in a grade before its record is judged against the backtest's same grade


def grade_checks(g: dict | None) -> list[dict]:
    """Owner 10 Dec 2026: each grade's paper record against its own benchmark (the backtest's same grade), and the order
    of the grades; a check that turns watch / alert is pushed by Lens (grade watch) with what to do."""
    out = []
    if not g or g.get("error"):
        return out
    paper, bt = g.get("paper") or {}, g.get("backtest") or {}
    rec = lambda x: f"{x['trades']} · {x['win_pct']:.0f} % won · ${x['net_usd']:+.2f}"
    for k in ("A", "B", "C"):
        x, y = paper.get(k), bt.get(k)
        if not x or not y or not y.get("trades"):
            continue
        n = x["trades"]
        if n < GRADE_MIN:
            out.append({"key": f"grade_{k}", "level": "early", "text": f"Grade {k}: {rec(x)} on paper, fewer than {GRADE_MIN}; backtest {rec(y)}.",
                        "short": f"Grade {k}: too few to judge"})
            continue
        p0 = y["win_pct"] / 100
        lo = 100 * (p0 - 1.96 * math.sqrt(p0 * (1 - p0) / n))
        low_win, lost = x["win_pct"] < lo, (y.get("net_usd") or 0) > 0 and (x.get("net_usd") or 0) < 0
        level = "alert" if low_win and lost else "watch" if low_win or lost else "ok"
        what = (" Wins below the backtest range and losing money where the backtest made money." if level == "alert"
                else " Wins below the backtest range." if low_win else " Losing money where the backtest made money." if lost else "")
        out.append({"key": f"grade_{k}", "level": level,
                    "text": f"Grade {k}: paper {rec(x)}; benchmark (backtest grade {k}) {rec(y)}, wins expected ≥ {max(lo, 0):.0f} % for {n} trades.{what}",
                    "short": f"📉 Grade {k} off its benchmark" if level != "ok" else f"Grade {k} as benchmark"})
    a, c = paper.get("A"), paper.get("C")
    if a and c and a["trades"] >= GRADE_MIN and c["trades"] >= GRADE_MIN and (a.get("avg_pts") or 0) < (c.get("avg_pts") or 0):
        out.append({"key": "grade_order", "level": "watch", "text": f"Grade C ({rec(c)}) is doing better per trade than grade A ({rec(a)}) on paper: "
                    "the grade is not sorting the trades.", "short": "🔀 Grade C beating grade A"})
    return out


def health(base: dict, live: dict, live_trades: list[dict], settings_ok: bool, gap: dict | None, grades: dict | None = None) -> dict:
    """Checks of paper against backtest (and real against paper), each ok / early / watch / alert with a plain fact and a
    short label for small screens (Lens, Telegram; owner 25 Nov 2026: readable at a glance)."""
    checks = []
    add = lambda key, level, text, short: checks.append({"key": key, "level": level, "text": text, "short": short})
    if not settings_ok:
        add("settings", "alert", "The live engine is not running this version's settings: its signals are not this strategy.",
            "⚙️ Live settings differ from this version")
    n = live.get("trades", 0)
    if base.get("trades"):
        p0, mu, sd = base["win_pct"] / 100, base["avg_pts"], base["sd_pts"]
        if not n:
            add("sample", "early", "No closed paper trade yet.", "No paper trade yet")
        else:
            early = n < EARLY
            lo, hi = 100 * (p0 - 1.96 * math.sqrt(p0 * (1 - p0) / n)), 100 * (p0 + 1.96 * math.sqrt(p0 * (1 - p0) / n))
            w = live["win_pct"]
            lvl = "early" if early else "alert" if w < lo else "ok"
            add("win_pct", lvl, f"Won {w} % of {n} trades; the backtest won {base['win_pct']} % "
                f"(expected range for {n} trades: {max(lo, 0):.0f}–{min(hi, 100):.0f} %)."
                + (" Below the range." if w < lo else " Above the range." if w > hi else ""),
                "📉 Wins below the backtest range" if w < lo else "📈 Wins above the backtest range" if w > hi else "Win rate as backtest")
            m_lo = mu - 1.96 * sd / math.sqrt(n)
            lvl = "early" if early else "alert" if live["avg_pts"] < m_lo else "ok"
            add("avg_pts", lvl, f"Average {live['avg_pts']:+} pts per trade after fees; backtest {mu:+} "
                f"(range for {n} trades: {m_lo:+.2f} to {mu + 1.96 * sd / math.sqrt(n):+.2f}).",
                "📉 Per trade below the backtest range" if live["avg_pts"] < m_lo else "Per trade as backtest")
            if live.get("worst_dd_usd") is not None:
                r = live["worst_dd_usd"] / base["worst_dd_usd"] if base["worst_dd_usd"] else 0
                add("drawdown", "alert" if r > 1.5 else "watch" if r > 1 else "ok",
                    f"Worst drawdown ${live['worst_dd_usd']:.2f}; the backtest's worst in {base['trades']} trades was "
                    f"${base['worst_dd_usd']:.2f} ({r:.0%} of it).",
                    f"💸 Drawdown {r:.0%} of the backtest's worst" if r > 1 else "Drawdown within the backtest's")
            add("streak", "watch" if live["worst_streak"] > base["worst_streak"] else "ok",
                f"Longest losing run {live['worst_streak']}; backtest longest {base['worst_streak']}.",
                f"🔁 Losing run {live['worst_streak']}, backtest {base['worst_streak']}" if live["worst_streak"] > base["worst_streak"]
                else "Losing runs as backtest")
            if live.get("per_week") is not None and base.get("per_week") and (live.get("weeks") or 0) >= 1:
                r = live["per_week"] / base["per_week"]
                add("frequency", "watch" if r < 0.5 or r > 1.5 else "ok",
                    f"{live['per_week']} trades a week; backtest {base['per_week']} ({r:.0%}).",
                    "📅 Fewer trades a week than the backtest" if r < 0.5 else "📅 More trades a week than the backtest" if r > 1.5
                    else "Trades a week as backtest")
            if live.get("avg_risk_pts") and base.get("avg_risk_pts"):
                r = live["avg_risk_pts"] / base["avg_risk_pts"]
                add("stop_size", "watch" if r < 0.7 or r > 1.3 else "ok",
                    f"Average stop {live['avg_risk_pts']} pts; backtest {base['avg_risk_pts']} pts ({r:.0%}): "
                    + ("candles are bigger than in the backtest." if r > 1.3 else "candles are smaller than in the backtest." if r < 0.7
                       else "candle size is like the backtest."),
                    "📏 Stops bigger than in the backtest" if r > 1.3 else "📏 Stops smaller than in the backtest" if r < 0.7
                    else "Stops as backtest")
            if len(live_trades) >= ROLL:
                last = stats(live_trades[-ROLL:])
                add("last_20", "watch" if last["avg_pts"] < m_lo else "ok",
                    f"Last {ROLL} trades: won {last['win_pct']} %, {last['avg_pts']:+} pts a trade, ${last['net_usd']:+.2f}.",
                    f"📉 Last {ROLL} trades below the backtest range" if last["avg_pts"] < m_lo else f"Last {ROLL} as backtest")
    if gap and gap["taken"]:
        few = gap["taken"] < 5
        s = gap["avg_entry_slip_pts"]
        if s is not None:
            add("slippage", "early" if few else "watch" if s > 0.5 else "ok", f"Your entries average {abs(s)} pts {'worse' if s > 0 else 'better'} than the rule's entry "
                f"({gap['taken']} linked trade{'s' if gap['taken'] != 1 else ''}).",
                f"🎯 Your entries {abs(s)} pts {'worse' if s > 0 else 'better'} than the rule's")
        if gap["avg_result_gap_pts"] is not None:
            g = gap["avg_result_gap_pts"]
            add("result_gap", "early" if few else "watch" if g < -1 else "ok", f"Your linked trades made {g:+} pts a trade compared with the rule's paper trade "
                f"(${gap['result_gap_usd']:+.2f} at 0.40 lots).",
                f"👤 You {g:+} pts a trade vs the rule")
    checks += grade_checks(grades)
    worst = max((LEVELS.index(c["level"]) for c in checks if c["level"] != "early"), default=0)
    if worst == LEVELS.index("ok") and n < EARLY:
        worst = LEVELS.index("early")
    words = {"ok": "In line with the backtest", "early": "Too early to judge", "watch": "Watch: something differs from the backtest",
             "alert": "Outside the backtest range: stop and review"}
    return {"level": LEVELS[worst], "text": words[LEVELS[worst]], "checks": checks}


# ---- views ----------------------------------------------------------------------------------------------------------

def _settings_diff(want: dict, live: dict | None) -> list[str]:
    if live is None:
        return ["the live engine has no settings on this market"]
    return [f"{k}: live {live.get(k)} · version {v}" for k, v in want.items() if str(live.get(k)) != str(v)]


def detail(sid: str, market: str, now: datetime, live_dir: Path | None, live_all: dict | None, journal=None) -> dict:
    """live_all: the market's alert settings (alerts/store.py load), each engine's under its own key."""
    st = find(sid)
    if not st:
        raise KeyError(sid)
    live_settings = (live_all or {}).get(st["engine"])
    mk = next((m for m in markets_shown() if m["key"] == market), None)
    if mk is None:
        raise KeyError(market)
    ms = st["markets"].get(market) or {"status": "not tested"}
    out = {"strategy": st, "market": mk, "market_status": ms, "now_ms": int(now.timestamp() * 1000)}
    base = baseline(st, market)
    out["baseline"] = None if base is None else {k: base[k] for k in ("version", "settings", "engine", "built_utc", "data", "stats",
                                                                      "periods", "by_month", "by_session")}
    if st["engine"] == "rsi5232":
        return _rsi5232_detail(st, market, out, base)
    if str(st["engine"]).startswith("ir:"):
        return _ir_detail(st, market, out)
    if base is not None:  # stored baselines grouped by the old UTC hours: regrouped by the catalog's sessions (doc 75)
        u = engine_for(st, market) if st["engine"] in ENGINES else None
        out["baseline"]["by_session"] = split(taken([{**t, "skipped": False} for t in base["trades"] if t.get("entry_ms")]), session,
                                              getattr(u, "LOTS", None), getattr(u, "PTS_DP", 2))
    if base is not None:  # every engine's backtest trades, each labelled as the tables count them (6 Dec 2026)
        out["backtest_trades"] = tag([t for t in base["trades"] if t.get("entry_ms")], market, conds=backtest_conds(st, market, base))
    if base is None or live_dir is None or st["engine"] not in ENGINES:
        out["paper"] = None
        return out
    eng = engine_for(st, market)
    lots, dp = getattr(eng, "LOTS", None), getattr(eng, "PTS_DP", 2)
    if hasattr(eng, "UNITS"):
        out["units"] = eng.UNITS
    diffs = _settings_diff(settings_for(st, market), live_settings)
    after = base["data"]["to_ms"]
    days = max(3, (now - datetime.fromtimestamp(after / 1000, UTC)).days + 3) + WARMUP_DAYS[st["engine"]]
    minutes = eng.minutes(now, days) if hasattr(eng, "minutes") else ema5.recent_minutes(now, days=days, root=live_dir)
    rows = setups(eng.past(minutes, eng.settings_of(settings_for(st, market)), 10_000), after) if minutes else []
    first_ms = min(minutes) if minutes else None
    weeks = (out["now_ms"] - max(after, first_ms or after)) / (7 * 86_400_000)
    since = ist_midnight_ms(ms["since"]) if ms.get("since") else None
    fwd = taken(rows)
    live_rows = [x for x in rows if since and x["entry_ms"] >= since]
    out["paper"] = {"first_ms": first_ms, "after_ms": after, "since_ms": since, "stats": stats(fwd, weeks, lots, dp),
                    "since_live": stats(taken(live_rows), max((out["now_ms"] - since) / (7 * 86_400_000), 0.01) if since else None, lots, dp),
                    "by_month": split(fwd, month, lots, dp), "by_session": split(fwd, session, lots, dp), "setups": rows[::-1],
                    "open": sum(not x["skipped"] and x["status"] in ("waiting", "open") for x in rows),
                    "void": sum(not x["skipped"] and x["status"] == "void" for x in rows),
                    "atr_skipped": sum(not x["skipped"] and x["status"] == "skip" for x in rows),
                    "skipped": sum(x["skipped"] for x in rows)}
    ctx = {"market": market, "base_full": base, "strategy": st}
    raw = {"rows": rows, "all_rows": fwd, "bt": base["trades"], "since": since, "after": after, "lots": lots, "dp": dp,
           "fee": getattr(eng, "FEE_RATE", None), "ctx": ctx, "base_stats": base["stats"], "real": None}
    out["_raw"] = raw  # kept beside the cached answer (never sent): report periods are cut from it (periods.py)
    if "ema200_15m" in (st.get("conditions") or []) and live_dir is not None:
        ctx["ema200_minutes"] = ema5.recent_minutes(now, days=days + ema5.EMA200_DAYS, root=live_dir)
    out["by_condition"] = by_condition(st, fwd, out["baseline"], ctx, lots, dp)
    from bots.tradegenome_sentinel.context import setup_grade
    out["grade_recipe"] = setup_grade.recipe(st["engine"], market)
    out["paper"]["setups"] = tag(out["paper"]["setups"], market, conds=paper_conds(st, taken(rows), ctx))
    out["settings"] = {"ok": not diffs, "diffs": diffs, "live": live_settings}
    real, gap, links, off = None, None, {}, []
    if journal is not None:
        try:
            start = datetime.fromtimestamp((first_ms or after) / 1000, UTC)
            real = [real_trade(j) for j in journal(market, start, now)]
            candidates = [x for x in rows if not x["skipped"] and x["entry"] is not None and x["status"] not in ("void", "skip")]
            links, off = link(candidates, real)
            gap = execution_gap(candidates, links, getattr(eng, "FEE_RATE", None), lots, dp)
            out["real"] = {"trades": len(real), "linked": len(links), "off_rule": tag(off, market, "opened_ms"), "gap": gap,
                           "by_how": gap_by_how(candidates, links, getattr(eng, "FEE_RATE", None))}
            dec, auto_rows, book = _records()
            live_cands = [x for x in candidates if since and x["entry_ms"] >= since]
            out["missed"] = missed(live_cands, links, st["engine"], market, dec, auto_rows, book)
            raw |= {"real": real, "candidates": candidates, "links": links, "off": off, "records": (dec, auto_rows, book)}
            for x in out["paper"]["setups"]:
                x["real"] = links.get(x["entry_ms"])
        except Exception as e:  # the journal database may be off; the page still shows backtest vs paper
            out["real"] = {"error": f"journal not reachable: {type(e).__name__}"}
    else:
        out["real"] = None
    if links:
        for cond, v in out["by_condition"].items():
            if "error" not in v:
                try:
                    v["real"] = real_by(cond, candidates, links, ctx)
                except Exception as e:  # noqa: BLE001
                    v["real_error"] = f"{type(e).__name__}: {e}"[:160]
    out["health"] = health(base["stats"], out["paper"]["stats"], fwd, not diffs, gap, (out.get("by_condition") or {}).get("grade"))
    # doc 76: the session table, the same for every strategy (backtest · paper · live · your trades by session)
    try:
        from bots.tradegenome_sentinel.strategies import sessions as sess_mod
        bt = base["trades"]
        if getattr(eng, "HAS_WINDOW", False):
            sp = sessions_baseline_path(st, market)
            bt = json.loads(sp.read_text(encoding="utf-8"))["trades"] if sp and sp.exists() else None
            all_rows = taken(setups(eng.past_all(minutes), after)) if minutes else []
        else:
            all_rows = fwd
        real_all = None
        if journal is not None and isinstance(out.get("real"), dict) and "error" not in out["real"]:
            real_all = real
        raw |= {"bt": bt, "all_rows": all_rows}
        out["sessions"] = sess_mod.table(market, bt or [], all_rows, [x for x in all_rows if since and x["entry_ms"] >= since],
                                         real_all, lots) | {"backtest_note": None if bt is not None else "all-session backtest not built yet"}
    except Exception as e:  # noqa: BLE001 - the rest of the page never depends on it
        out["sessions"] = {"error": f"{type(e).__name__}: {e}"[:200]}
    return out


# ---- cache (the page answers from memory; the work runs off the request) --------------------------------------------
#
# Inside the viewer a detail costs seconds (its background threads share the CPU), so every strategy × market answer is
# kept and served at once. Older than CACHE_SECONDS: the kept answer is still served and a background thread computes
# a fresh one. The key holds the live settings of the strategy's engine and the registry / baseline file times, so a
# settings change or a new version computes at once instead of serving the old answer.

CACHE_SECONDS = 600  # owner 10 Dec 2026 "every page is slow": at 60 s every Strategies / home call recomputed every
# strategy × market in the gold viewer (half its CPU, py-spy); the numbers move with closed trades, a few a day
_cache: dict = {}
_refreshing: set = set()
_first: dict = {}  # key → Event while the first answer is being computed (a second request waits for it)
_lock = threading.Lock()
_raws: dict = {}  # id(cached answer) → the rows it was built from (report periods are cut from them)


def _key(st: dict, market: str, live_dir: Path | None, live_all: dict | None, journal) -> tuple:
    rel = (st["markets"].get(market) or {}).get("baseline")
    from bots.tradegenome_sentinel.context import setup_grade  # a grade recipe change re-grades the page (owner 10 Dec 2026)
    files = [REGISTRY, setup_grade.CONFIG] + ([ROOT / rel] if rel else [])
    stamp = tuple(f.stat().st_mtime_ns if f.exists() else 0 for f in files)
    return (st["id"], market, str(live_dir), json.dumps((live_all or {}).get(st["engine"]), sort_keys=True, default=str),
            stamp, journal is not None)


def _compute(key: tuple, sid: str, market: str, live_dir, live_all, journal) -> dict:
    out = detail(sid, market, datetime.now(UTC), live_dir, live_all, journal)
    raw = out.pop("_raw", None)
    out["computed_ms"] = int(time.time() * 1000)
    with _lock:
        _cache[key] = (time.time(), out)
        _raws[id(out)] = raw
        for k in [k for k in _raws if k not in {id(v[1]) for v in _cache.values()}]:
            _raws.pop(k, None)
    return out


def _refresh(key: tuple, *args) -> None:
    try:
        _compute(key, *args)
    except Exception:  # a failed refresh keeps the last answer; the next request tries again
        pass
    finally:
        with _lock:
            _refreshing.discard(key)


def detail_cached(sid: str, market: str, live_dir: Path | None, live_all: dict | None, journal=None, period=None) -> dict:
    """detail() through the cache: fresh → kept answer; stale → kept answer + a refresh in the background; none → now.
    period (periods.Period): the answer plus "period", that window cut from the same rows."""
    with one_reading():
        out = _detail_cached(sid, market, live_dir, live_all, journal)
    ir = str((out.get("strategy") or {}).get("engine")).startswith("ir:")
    own = out.pop("_raw", None) if ir else None  # a builder rule: worked out here from its own files
    if period is None:
        return out
    if ir:
        raw = own
    elif SOURCE == "job":
        raw = _raw_from_job(sid, market)
    else:
        with _lock:
            raw = _raws.get(id(out))
    return out | {"period": period_view(find(sid), market, out, raw, period)}


# ---- answers from the strategy-stats job (doc 110 §4, speed rule) ---------------------------------------------------
#
# SOURCE "job": a viewer, the home or any request only READS the answer the strategy-stats job wrote
# (strategies/stats_job.py, systemd sentinel@strategy-stats); it never replays history itself. The job recomputes a
# strategy × market only when its trades, settings, baseline, journal or decisions change (and once a day).
# SOURCE "inline": computed in this process through the cache above (the job itself, tests, the command line).

SOURCE = "job"
STATS_DIR = ROOT.parents[2] / "storage/bot-sentinel/stats"
_files: dict = {}  # (sid, market) → (mtime_ns, answer)


class NotReady(Exception):
    """The strategy-stats job has not written this answer yet."""


def stats_path(sid: str, market: str, root: Path | None = None) -> Path:
    return (root or STATS_DIR) / f"{sid}__{market}.pickle"


def _from_job(sid: str, market: str) -> dict:
    import pickle  # noqa: PLC0415 - written only by our own job, never from outside
    p = stats_path(sid, market)
    try:
        mt = p.stat().st_mtime_ns
    except FileNotFoundError:
        raise NotReady(f"{sid} on {market}: the strategy-stats job is still computing it") from None
    with _lock:
        hit = _files.get((sid, market))
        if hit and hit[0] == mt:
            return hit[1]
    out = pickle.loads(p.read_bytes())["out"]
    # only the answer stays in memory: the rows it was built from (every trade of every strategy × market) are read
    # from the same file again when a report period asks for them (_raw_from_job). Keeping them made a chart page
    # grow 33 → 219 MB on the T40 (doc 96 §7, 11 Dec 2026).
    with _lock:
        _files[(sid, market)] = (mt, out)
    return out


_heads: dict = {}  # (sid, market) → (mtime_ns, the few numbers)


def headline(sid: str, market: str) -> dict | None:
    """The few numbers the Strategies page of a market shows: paper since it went live beside its backtest, in the strategy's own money.
    Read from the job's answer once per change; the answer itself is not kept (it holds every trade). None: not written yet."""
    import pickle  # noqa: PLC0415 - written only by our own job, never from outside
    p = stats_path(sid, market)
    try:
        mt = p.stat().st_mtime_ns
    except FileNotFoundError:
        return None
    hit = _heads.get((sid, market))
    if hit is None or hit[0] != mt:
        out = pickle.loads(p.read_bytes())["out"]
        paper, base = out.get("paper") or {}, (out.get("baseline") or {}).get("stats") or {}
        s = paper.get("since_live") or paper.get("stats") or {}
        weak = next((c for c in (out.get("health") or {}).get("checks") or [] if c["key"] == "last_20" and c["level"] in ("watch", "alert")), None)
        won = weak and re.search(r"won ([\d.]+) %", weak["text"])
        hit = _heads[(sid, market)] = (mt, {
            "since_ms": paper.get("since_ms"), "n": s.get("trades") or 0, "won": s.get("wins") or 0, "net": s.get("net_usd"), "fall": s.get("worst_dd_usd"),
            "last20": round(float(won.group(1)) * ROLL / 100) if won else None,
            "test": {"n": base["trades"], "won": base.get("win_pct"), "avg": base["net_usd"] / base["trades"], "fall": base.get("worst_dd_usd")} if base.get("trades") and base.get("net_usd") is not None else None})
    return hit[1]


def _raw_from_job(sid: str, market: str):
    import pickle  # noqa: PLC0415 - written only by our own job, never from outside
    try:
        return pickle.loads(stats_path(sid, market).read_bytes()).get("raw")
    except FileNotFoundError:
        return None


def _detail_cached(sid: str, market: str, live_dir: Path | None, live_all: dict | None, journal=None) -> dict:
    st = find(sid)
    if not st:
        raise KeyError(sid)
    if not any(m["key"] == market for m in markets_shown()):
        raise KeyError(market)
    if str(st["engine"]).startswith("ir:"):  # a block rule: two small files read, no job and no cache needed
        return detail(sid, market, datetime.now(UTC), live_dir, live_all, journal)
    if SOURCE == "job":
        return _from_job(sid, market)
    key = _key(st, market, live_dir, live_all, journal)
    args = (sid, market, live_dir, live_all, journal)
    with _lock:
        hit = _cache.get(key)
        stale = hit is not None and time.time() - hit[0] >= CACHE_SECONDS
        start = stale and key not in _refreshing
        if start:
            _refreshing.add(key)
        wait, mine = (_first.get(key), None) if hit is None else (None, None)
        if hit is None and wait is None:
            mine = _first[key] = threading.Event()
    if wait is not None:  # the same answer is already being computed (the start-up warm-up): wait for it
        wait.wait(120)
        with _lock:
            hit = _cache.get(key)
        if hit is not None:
            return hit[1]
    if hit is None:
        try:
            return _compute(key, *args)
        finally:
            if mine is not None:
                mine.set()
                with _lock:
                    _first.pop(key, None)
    if start:
        threading.Thread(target=_refresh, args=(key, *args), daemon=True).start()
    return hit[1]


def warm(markets_live: dict, journal=None) -> None:
    """Fill the cache for every strategy × market with a baseline (inline only; with SOURCE "job" the job does it)."""
    if SOURCE == "job":
        return
    for st in registry()["strategies"]:
        for key, ms in st["markets"].items():
            if ms.get("baseline"):
                live_dir, live_all = markets_live.get(key, (None, None))
                try:
                    detail_cached(st["id"], key, live_dir, live_all, journal)
                except Exception:
                    pass


def overview(now: datetime, markets_live: dict, journal=None, period=None) -> dict:
    with one_reading():
        return _overview(now, markets_live, journal, period)


def _overview(now: datetime, markets_live: dict, journal, period) -> dict:
    """Every strategy × market: status, health and the three headline numbers. markets_live: key → (live_dir, the
    market's alert settings with each engine's under its key)."""
    reg = registry()
    built = [st for st in ir_strategies() if any(ms["status"] != "testing" for ms in st["markets"].values())]  # + the builder's rules (SB-3); one never on paper stays in the drafts list
    built.sort(key=lambda st: not any(ms["status"] not in ("tested", "paused") for ms in st["markets"].values()))
    reg = {**reg, "strategies": reg["strategies"] + built}
    reg["markets"] = markets_shown(reg["strategies"])
    cards = []
    for st in reg["strategies"]:
        for mk in reg["markets"]:
            ms = st["markets"].get(mk["key"]) or {"status": "not tested"}
            card = {"id": st["id"], "name": st["name"], "version": st["version"], "timeframe": st["timeframe"], "market": mk,
                    "status": ms["status"], "since": ms.get("since")}
            if st["engine"] == "rsi5232":
                card["cur"] = RSI5232_UNITS["cur"]  # money in rupees (every other strategy: dollars)
            live_dir, live_settings = markets_live.get(mk["key"], (None, None))
            if ms.get("baseline") or (str(st["engine"]).startswith("ir:") and mk["key"] in st["markets"]):
                try:
                    per = period(mk["key"]) if period else None
                    d = detail_cached(st["id"], mk["key"], live_dir, live_settings, journal, per)
                    if d.get("units", {}).get("word"):
                        card |= {"cur": d["units"]["cur"], "word": d["units"]["word"]}
                    card |= {"backtest": d["baseline"]["stats"] if d["baseline"] else None,
                             "paper": d["paper"]["stats"] if d.get("paper") else None,
                             "since_live": d["paper"]["since_live"] if d.get("paper") else None,
                             "real": d.get("real"), "health": d.get("health")}
                    if "period" in d:
                        pv = d["period"]
                        card["period"] = {k: pv.get(k) for k in ("key", "label", "first", "last", "day_end", "early", "stats", "expected", "error")} | {
                            "real": {k: (pv.get("real") or {}).get(k) for k in ("trades", "linked")}}
                except NotReady as e:
                    card["pending"] = str(e)
                except Exception as e:
                    card["error"] = f"{type(e).__name__}: {e}"[:200]
            cards.append(card)
    return {"markets": reg["markets"], "strategies": [{k: s.get(k) for k in ("id", "name", "version", "timeframe", "idea", "verdict",
                                                                         "history", "conditions", "number")}
                                                      for s in reg["strategies"]], "cards": cards}


if __name__ == "__main__":
    if len(sys.argv) in (4, 5) and sys.argv[1] == "build-sessions":
        print(build_sessions_baseline(sys.argv[2], sys.argv[3], Path(sys.argv[4]) if len(sys.argv) == 5 else None))
        raise SystemExit(0)
    if len(sys.argv) == 4 and sys.argv[1] == "conditions":
        p = build_conditions(sys.argv[2], sys.argv[3])
        got = json.loads(p.read_text(encoding="utf-8"))["values"]
        print("written", p, {k: {s: sum(1 for x in v.values() if x == s) for s in ("above", "below", None)} for k, v in got.items()})
        raise SystemExit(0)
    if len(sys.argv) == 4 and sys.argv[1] == "build":
        sys.stdout.reconfigure(encoding="utf-8")
        p = build_baseline(sys.argv[2], sys.argv[3])
        b = json.loads(p.read_text(encoding="utf-8"))
        print("written", p, json.dumps(b["stats"]), json.dumps({k: (v["trades"], v.get("net_usd")) for k, v in b["periods"].items()}))
    else:
        raise SystemExit("usage: python -m bots.tradegenome_sentinel.strategies.tracker build|conditions <strategy> <market>")
