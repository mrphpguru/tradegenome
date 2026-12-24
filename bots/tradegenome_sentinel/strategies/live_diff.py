"""A live strategy's own indicator maths vs the Mark Library, trade for trade (plan step 4, owner 24 Dec 2026: live
strategies move onto the library one by one, each only after this comparison and the owner's yes).

    python -m bots.tradegenome_sentinel.strategies.live_diff emabuy [--days 120] [--out file.json]

Runs the strategy's own past() three times over the same stored 1-minute bars (strategies/bench.load_minutes, the
canonical series), each with the strategy's own candles and rule:
  own      as it runs live (EMA buy: the library EMA since 24 Dec 2026, ATR = mean high − low of 14 candles);
  lib_ema  the Mark Library EMA (config/marks.json › ema: seeded by the mean of its first candles, used after warm-up);
  lib_all  the library EMA and the library ATR (Wilder, true range: the one ATR).
and lists, per variant, the taken trades, net points, and which trades are the same (return candle, entry, exit) or
differ. Read-only: nothing is written but --out; the live module is patched only inside this process. Run under nice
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


def _run(mod, patches: dict, minutes: dict, settings: dict, days: int) -> list[dict]:
    keep = {k: getattr(mod, k) for k in patches}
    try:
        for k, v in patches.items():
            setattr(mod, k, v)
        rows = mod.past(minutes, settings, days)["setups"]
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
    ap.add_argument("strategy", choices=["emabuy"])
    ap.add_argument("--days", type=int, default=120)
    ap.add_argument("--out")
    a = ap.parse_args(argv)
    from bots.tradegenome_sentinel.alerts import emabuy as mod
    from bots.tradegenome_sentinel.strategies import bench
    now = int(time.time() * 1000)
    warm_days = 10  # 5 × 34 fifteen-minute candles with weekends and breaks, read before the window
    minutes = bench.load_minutes("xau", now - (a.days + warm_days) * DAY_MS, now)
    settings = mod.settings_of(None)
    runs = {name: _run(mod, p, minutes, settings, a.days) for name, p in _variants(mod, mod.LENGTH, mod.ATR_N)}
    out = {"strategy": a.strategy, "market": "xau", "days": a.days, "settings": settings,
           "own": {"trades": len(runs["own"]), "net_pts": compare(runs["own"], runs["own"])["net_pts"]},
           "lib_ema": compare(runs["own"], runs["lib_ema"]), "lib_all": compare(runs["own"], runs["lib_all"])}
    text = json.dumps(out, indent=1, default=str)
    if a.out:
        with open(a.out, "w", encoding="utf-8") as fh:
            fh.write(text)
    print(text)
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
