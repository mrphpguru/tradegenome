"""A live strategy's own indicator maths vs the Mark Library, trade for trade (plan step 4, owner 24 Dec 2026: live
strategies move onto the library one by one, each only after this comparison and the owner's yes).

    python -m bots.tradegenome_sentinel.strategies.live_diff emabuy|ema5|trend200 [--days 120] [--out file.json]

Runs the strategy's own past() over the same stored 1-minute bars (strategies/bench.load_minutes, the canonical series)
on every market it runs on, each time with the strategy's own candles and rule:
  own      as it runs live (EMA buy: the library EMA since 24 Dec 2026, its ATR = mean high − low of 14 candles;
           EMA5: EMA 5 of 3M seeded by the first close; EMA200 trendline: EMA 200 / EMA 20 of 15M seeded by the first
           close, ATR 14 = plain mean of the true range);
  lib_ema  the Mark Library EMA (config/marks.json › ema: seeded by the mean of its first candles, used after warm-up);
  lib_all  the library EMA and the library ATR (Wilder, true range: the one ATR); only for strategies with an ATR.
and lists, per market and variant, the taken trades, net points, and which trades are the same (return candle or
second swing, entry, exit) or differ. Read-only: nothing is written but --out; the live module is patched only inside this process. Run under nice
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
    return [("own", {}), ("lib_ema", {"prep": with_lib(False)}), ("lib_all", {"prep": with_lib(True)})]


# strategy → (module, markets, variants, warm-up days read before the window, past(mod, minutes, settings, days, market))
STRATEGIES = {
    "emabuy": ("emabuy", ["xau"], lambda mod: _variants(mod, mod.LENGTH, mod.ATR_N), 10,
               lambda mod, m, s, d, k: mod.past(m, s, d)),
    "ema5": ("ema5", ["xau", "xag", "cl"], _ema5_variants, 3,
             lambda mod, m, s, d, k: mod.past(m, s, d, k)),
    "trend200": ("trend200", ["xau"], _trend200_variants, 21,  # its WINDOW_DAYS: 5 × 200 fifteen-minute candles and more
                 lambda mod, m, s, d, k: mod.past(m, s, d)),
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
    key = lambda x: (x["ret_ms"], x["entry"], x["exit_ms"])  # noqa: E731
    a, b = {key(x): x for x in own}, {key(x): x for x in other}
    pts = lambda xs: str(round(sum((Decimal(x["net_pts"]) for x in xs), Decimal(0)), 2))  # noqa: E731
    gone, new = [a[k] for k in a if k not in b], [b[k] for k in b if k not in a]
    row = lambda x: {"ret_ms": x["ret_ms"], "entry_ms": x["entry_ms"], "entry": x["entry"], "exit": x["exit"], "net_pts": x["net_pts"]}  # noqa: E731
    return {"trades": len(other), "net_pts": pts(other), "same": len(set(a) & set(b)), "only_own": [row(x) for x in gone],
            "only_this": [row(x) for x in new]}


def main(argv: list[str]) -> int:
    ap = argparse.ArgumentParser(prog="live_diff")
    ap.add_argument("strategy", choices=sorted(STRATEGIES))
    ap.add_argument("--days", type=int, default=120)
    ap.add_argument("--market", help="one market only (default: every market the strategy runs on)")
    ap.add_argument("--out")
    a = ap.parse_args(argv)
    import importlib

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
    text = json.dumps(out, indent=1, default=str)
    if a.out:
        with open(a.out, "w", encoding="utf-8") as fh:
            fh.write(text)
    print(text)
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
