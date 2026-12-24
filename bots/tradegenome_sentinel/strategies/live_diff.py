"""A live strategy's own indicator maths vs the Mark Library, trade for trade (plan step 4, owner 24 Dec 2026: live
strategies move onto the library one by one, each only after this comparison and the owner's yes).

    python -m bots.tradegenome_sentinel.strategies.live_diff emabuy|ema5|trend200|asiabo|newsbr|rsi5232 [--days 120] [--out file.json]

Runs the strategy's own past() over the same stored 1-minute bars (strategies/bench.load_minutes, the canonical series)
on every market it runs on, each time with the strategy's own candles and rule:
  own      as it runs live (EMA buy: the library EMA since 24 Dec 2026, its ATR = mean high − low of 14 candles;
           EMA5: EMA 5 of 3M seeded by the first close; EMA200 trendline: EMA 200 / EMA 20 of 15M seeded by the first
           close, ATR 14 = plain mean of the true range);
  lib_ema  the Mark Library EMA (config/marks.json › ema: seeded by the mean of its first candles, used after warm-up);
  lib_all  the library EMA and the library ATR (Wilder, true range: the one ATR, used after 10 × 14 candles); only for
           strategies with an ATR (Asia box: its own Wilder ATR seeded at the first candle read + EMA 200 from the first
           close; news bracket: Wilder ATR over only the last 120 fifteen-minute slots before the release, no EMA).
  lib_line_flat, lib_line  only trend200 (PA-9): its flat line replaced by the Mark Library's trend line, everything
           else as live: once as close to F1's own line as the library goes (flat only, swing size 2), once with the
           settings the charts and the builder use (config/marks.json › trendline: swing size 5, flat and sloping).
rsi5232 compares signals, not option trades (the trades follow the signals): its own 100-candle warm-up vs the
library's (config/marks.json › rsi: 10 × 14), on the 400 days of 1-hour candles the live job reads.
and lists, per market and variant, the taken trades, net points, and which trades are the same (entry minute, entry,
exit minute) or differ. Read-only: nothing is written but --out; the live module is patched only inside this process. Run under nice
in the work copy, never the live one.
"""
from __future__ import annotations

import argparse
import json
import sys
import time
from decimal import Decimal

DAY_MS = 86_400_000


def _library_ema(bars, period: int, own: list[Decimal]) -> list[Decimal]:
    """The library EMA on the strategy's own candles; the strategy's own value while the library one is not warm yet
    (those candles fall before the compared window)."""
    from bots.tradegenome_sentinel.marks import indicators
    lib = indicators.ema_warmed([float(b[1][3]) for b in bars], period)
    return [o if v is None else Decimal(str(round(v, 6))) for v, o in zip(lib, own)]


def _variants(mod, length: int, atr_n: int):
    """(name, patches) for the three runs: each patch replaces a module function inside this process only."""
    from bots.tradegenome_sentinel.marks import indicators
    own_ema, own_scan = mod.ema, mod.scan

    def lib_ema(bars):
        return _library_ema(bars, length, own_ema(bars))

    def lib_scan(bars, em, s, failed=None):
        ready, pending, status = own_scan(bars, em, s, failed)
        a = indicators.atr([float(b[1][1]) for b in bars], [float(b[1][2]) for b in bars], [float(b[1][3]) for b in bars], atr_n)
        idx = {t: i for i, (t, _) in enumerate(bars)}
        out = []
        for r in ready:
            v = a[idx[r["conf_ms"]]]
            out.append(r | ({"atr": Decimal(str(round(v, 6)))} if v else {}))
        return out, pending, status

    return [("own", {}), ("lib_ema", {"ema": lib_ema}), ("lib_all", {"ema": lib_ema, "scan": lib_scan})]


def _ema5_variants(mod):
    own_ema = mod.ema

    def lib_ema(m3, alpha=None):
        own = own_ema(m3, alpha)
        n = int(round(2 / float(alpha or mod.ALPHA) - 1))
        return own if n != 5 else _library_ema(m3, n, own)
    return [("own", {}), ("lib_ema", {"ema": lib_ema})]


def _trend200_variants(mod):
    """prep() builds every array the rule reads; the library runs replace its EMA 200 / EMA 20 (and ATR) arrays on the
    same 15M candles, the own value where the library one is not warm yet (before the compared window)."""
    from bots.tradegenome_sentinel.marks import indicators
    own_prep = mod.prep

    def swap(P, key, lib):
        P[key] = [o if v is None else v for v, o in zip(lib, P[key])]

    def with_lib(atr: bool):
        def prep(minutes):
            P = own_prep(minutes)
            c = P["C15"]
            swap(P, "E15", indicators.ema_warmed(c, mod.EMA_N))
            swap(P, "X20", indicators.ema_warmed(c, mod.FAST_N))
            if atr:
                swap(P, "A15", indicators.atr(P["H15"], P["L15"], c, mod.ATR_N))
            return P
        return prep
    return [("own", {}), ("lib_ema", {"prep": with_lib(False)}), ("lib_all", {"prep": with_lib(True)}),
            ("lib_line_flat", {"signals": _library_lines(slope="flat", swing=mod.PIVOT_N)}), ("lib_line", {"signals": _library_lines()})]


def _library_lines(**change):
    """F1's signals() from the Mark Library's trend lines on F1's own 15M candles; its trend, strong-break, stop and
    step rules then read the line's first point, its last touch and its price on the break candle as before."""
    from bots.tradegenome_sentinel.marks import indicators, structure
    st = indicators.settings("trendline")
    kw = {k: st[k] for k in ("swing", "touches", "confirm", "near_atr", "max_age", "retest_bars")} | change

    def signals(P):
        got = structure.trend_lines(list(zip(P["t15"], P["O15"], P["H15"], P["L15"], P["C15"])), **kw)
        out = [{"ei": P["en15"][e["i"]], "side": e["side"], "t": e["i"],
                "line": {"a": e["price"], "anchor": e["since"], "p1": got["lines"][e["line"]]["p1"]}}
               for e in got["events"] if e["kind"] == "break"]
        return sorted(out, key=lambda x: (x["ei"], x["side"], x["t"]))
    return signals


def _gated(v: list, w: int) -> list:
    return [None if i < w - 1 else x for i, x in enumerate(v)]


def _asiabo_variants(mod):
    from bots.tradegenome_sentinel.marks import indicators
    own_prep = mod.prep

    def with_lib(atr: bool):
        def prep(minutes):
            P = own_prep(minutes)
            agg: dict[int, list[float]] = {}
            for t, o, h, lo, c in zip(P["t1"], P["O"], P["H"], P["L"], P["C"]):
                k = t - t % mod.M15
                r = agg.get(k)
                agg[k] = [o, h, lo, c] if r is None else [r[0], max(r[1], h), min(r[2], lo), c]
            bars = [agg[k] for k in sorted(agg)]
            cl = [b[3] for b in bars]
            P["ema15"] = [o if v is None else v for v, o in zip(indicators.ema_warmed(cl, mod.EMA_N), P["ema15"])]
            if atr:
                lib = _gated(indicators.atr([b[1] for b in bars], [b[2] for b in bars], cl, mod.ATR_N), indicators.warm("atr", mod.ATR_N))
                P["atr15"] = [o if v is None else v for v, o in zip(lib, P["atr15"])]
            return P
        return prep
    return [("own", {}), ("lib_ema", {"prep": with_lib(False)}), ("lib_all", {"prep": with_lib(True)})]


def _newsbr_variants(mod):
    """The library Wilder ATR over every 15M candle read, closed before the release (own: only the last 120 slots)."""
    import bisect

    from bots.tradegenome_sentinel.marks import indicators
    memo: dict = {}

    def atr15(b, t0, n=mod.ATR_N):
        if memo.get("id") is not b:
            agg: dict[int, list[float]] = {}
            for t in sorted(b):
                o, h, lo, c = b[t][:4]
                k = t - t % mod.M15
                r = agg.get(k)
                agg[k] = [o, h, lo, c] if r is None else [r[0], max(r[1], h), min(r[2], lo), c]
            ks = sorted(agg)
            bars = [agg[k] for k in ks]
            memo.update(id=b, ks=ks, atr=_gated(indicators.atr([x[1] for x in bars], [x[2] for x in bars], [x[3] for x in bars], n),
                                                indicators.warm("atr", n)))
        j = bisect.bisect_left(memo["ks"], (t0 // mod.M15) * mod.M15) - 1  # the newest candle that closed before t0
        return memo["atr"][j] if j >= 0 else None
    return [("own", {}), ("lib_all", {"atr15": atr15})]


def rsi5232_diff(days: int) -> dict:
    """Signals of the RSI 52/32 rule (ms, side) in the last `days` days: own 100-candle warm-up vs the library's."""
    from bots.tradegenome_sentinel.alerts import rsi5232 as R
    from bots.tradegenome_sentinel.data import nse_calendar
    from bots.tradegenome_sentinel.marks import indicators
    from bots.tradegenome_sentinel.store import db
    from bots.tradegenome_sentinel.strategies import bench
    now = int(time.time() * 1000)
    conn = db.connect()
    try:
        cal = nse_calendar.from_db(conn)
        minutes = bench.load_minutes("nifty", now - R.WARM_DAYS * DAY_MS, now, conn)
    finally:
        conn.close()
    bars = R.final(R.hourly({t: (float(v[3]),) for t, v in minutes.items()}, cal), now)
    since = now - days * DAY_MS
    w = indicators.warm("rsi", R.RSI_LEN)
    own = [x for x in R.signals(bars) if x["ms"] >= since]
    lib = [x for x in R.signals(bars, warm=w) if x["ms"] >= since]
    k = lambda x: (x["ms"], x["side"])  # noqa: E731
    a, b = {k(x) for x in own}, {k(x) for x in lib}
    return {"strategy": "rsi5232", "days": days, "hourly_candles": len(bars), "own_warm": 100, "lib_warm": w,
            "own": {"signals": len(own)}, "lib_warm_run": {"signals": len(lib), "same": len(a & b),
                                                           "only_own": sorted(a - b), "only_this": sorted(b - a)}}


# strategy → (module, markets, variants, warm-up days read before the window, past(mod, minutes, settings, days, market))
STRATEGIES = {
    "emabuy": ("emabuy", ["xau"], lambda mod: _variants(mod, mod.LENGTH, mod.ATR_N), 10,
               lambda mod, m, s, d, k: mod.past(m, s, d)),
    "ema5": ("ema5", ["xau", "xag", "cl"], _ema5_variants, 3,
             lambda mod, m, s, d, k: mod.past(m, s, d, k)),
    "trend200": ("trend200", ["xau"], _trend200_variants, 21,  # its WINDOW_DAYS: 5 × 200 fifteen-minute candles and more
                 lambda mod, m, s, d, k: mod.past(m, s, d)),
    "asiabo": ("asiabo", ["xau"], _asiabo_variants, 21,
               lambda mod, m, s, d, k: mod.past(m, s, d)),
    "newsbr": ("newsbr", ["xau", "xag"], _newsbr_variants, 10,
               lambda mod, m, s, d, k: mod.past(m, s, d, market=k)),
}


def _settings(mod, market: str) -> dict:
    try:
        return mod.settings_of(None, market)
    except TypeError:
        return mod.settings_of(None)


def _run(mod, patches: dict, minutes: dict, settings: dict, days: int, market: str | None = None, past=None) -> list[dict]:
    keep = {k: getattr(mod, k) for k in patches}
    try:
        for k, v in patches.items():
            setattr(mod, k, v)
        rows = (past(mod, minutes, settings, days, market) if past else mod.past(minutes, settings, days))["setups"]
    finally:
        for k, v in keep.items():
            setattr(mod, k, v)
    return [x for x in rows if not x["skipped"] and x["status"] in ("win", "loss")]


def compare(own: list[dict], other: list[dict]) -> dict:
    key = lambda x: (x["entry_ms"], x["entry"], x["exit_ms"])  # noqa: E731
    a, b = {key(x): x for x in own}, {key(x): x for x in other}
    pts = lambda xs: str(round(sum((Decimal(str(x["net_pts"])) for x in xs), Decimal(0)), 2))  # noqa: E731
    gone, new = [a[k] for k in a if k not in b], [b[k] for k in b if k not in a]
    row = lambda x: {"ret_ms": x["ret_ms"], "entry_ms": x["entry_ms"], "entry": x["entry"], "exit": x["exit"], "net_pts": x["net_pts"]}  # noqa: E731
    return {"trades": len(other), "net_pts": pts(other), "wins": sum(x["status"] == "win" for x in other), "same": len(set(a) & set(b)), "only_own": [row(x) for x in gone],
            "only_this": [row(x) for x in new]}


def main(argv: list[str]) -> int:
    ap = argparse.ArgumentParser(prog="live_diff")
    ap.add_argument("strategy", choices=sorted(STRATEGIES) + ["rsi5232"])
    ap.add_argument("--days", type=int, default=120)
    ap.add_argument("--market", help="one market only (default: every market the strategy runs on)")
    ap.add_argument("--out")
    a = ap.parse_args(argv)
    import importlib
    if a.strategy == "rsi5232":
        return _emit(rsi5232_diff(a.days), a.out)

    from bots.tradegenome_sentinel.strategies import bench
    name, markets, variants, warm_days, past = STRATEGIES[a.strategy]
    mod = importlib.import_module(f"bots.tradegenome_sentinel.alerts.{name}")
    now = int(time.time() * 1000)
    out = {"strategy": a.strategy, "days": a.days, "markets": {}}
    for market in [a.market] if a.market else markets:
        minutes = bench.load_minutes(market, now - (a.days + warm_days) * DAY_MS, now)
        settings = _settings(mod, market)
        runs = {n: _run(mod, p, minutes, settings, a.days, market, past) for n, p in variants(mod)}
        out["markets"][market] = {"settings": settings,
                                  "own": {"trades": len(runs["own"]), "net_pts": compare(runs["own"], runs["own"])["net_pts"]},
                                  **{n: compare(runs["own"], r) for n, r in runs.items() if n != "own"}}
    return _emit(out, a.out)


def _emit(out: dict, path: str | None) -> int:
    text = json.dumps(out, indent=1, default=str)
    if path:
        with open(path, "w", encoding="utf-8") as fh:
            fh.write(text)
    print(text)
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
