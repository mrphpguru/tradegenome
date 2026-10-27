"""struct-0.2 internal-break threshold comparison (39_STRUCT_0_2_CHOCH_SPEC.md §4b; owner decision 1 of 2026-10-27).

Runs classify_v2 with m = 2.5 / 2.75 / 3.0 over IDENTICAL series and checks that the outputs differ only in each
internal row's `significance` / `atr_m`, then counts what each m would show. Read-only: prints, writes nothing.

    python -m bots.tradegenome_sentinel.research.struct02_thresholds

Inputs (the documented reconstruction): the gated 1M cache plus the recorded live 1M candles after the gated end, the
canonical candle per minute chosen by the production loader (live/feed.py::LiveCache), merged the way the live source
merges them (gated history wins), built with the lq-0.5 series rules.
"""
from __future__ import annotations

import sys
from collections import Counter
from decimal import Decimal
from pathlib import Path

if __package__ in (None, ""):
    sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel import definition, observer_mtf  # noqa: E402
from bots.tradegenome_sentinel.data import gate  # noqa: E402
from bots.tradegenome_sentinel.data.aggregate import MINUTE  # noqa: E402
from bots.tradegenome_sentinel.data.bars import Timeframe  # noqa: E402
from bots.tradegenome_sentinel.data.loader import load_cache  # noqa: E402
from bots.tradegenome_sentinel.state import structure_events_v2 as se2  # noqa: E402

THRESHOLDS = (Decimal("2.5"), Decimal("2.75"), Decimal("3.0"))
DISPLAY_ONLY = ("significance", "atr_m")


def documented_m1() -> dict:
    from bots.tradegenome_sentinel.live.feed import LiveCache
    from bots.tradegenome_sentinel.live.source import candle_bar
    gated = load_cache(gate.CACHE_1M, Timeframe.M1)
    m1 = dict(gated.bars)
    end = gated.last + MINUTE
    candles, _ = LiveCache().load()
    for c in candles.values():
        b = candle_bar(c)
        if b.opened_at >= end and b.opened_at not in m1:
            m1[b.opened_at] = b
    return m1


def structural(rows: list[dict]) -> list[dict]:
    return [{k: v for k, v in r.items() if k not in DISPLAY_ONLY} for r in rows]


def compare(series: dict) -> dict:
    out = {}
    for tf in observer_mtf.se.TFS:
        rows = {m: [e.to_json() for e in se2.classify_v2(series[tf], m=m)] for m in THRESHOLDS}
        base = structural(rows[THRESHOLDS[0]])
        same = all(structural(r) == base for r in rows.values())
        internal = [r for r in rows[THRESHOLDS[0]] if r["label"] == se2.INTERNAL]
        days = len({r["confirmed_at"][:10] for r in rows[THRESHOLDS[0]]})
        out[tf.label] = {"identical_except_significance": same, "internal": len(internal), "days": days,
                         "breaks": dict(Counter(r["label"] for r in base if r["label"] in ("BOS", "CHoCH", "MSS"))),
                         "by_m": {str(m): dict(Counter(r["significance"] for r in rows[m] if r["label"] == se2.INTERNAL))
                                  for m in THRESHOLDS}}
    return out


def main() -> int:
    if not gate.CACHE_1M.exists():
        print("gated 1M cache not present on this machine")
        return 1
    m1 = documented_m1()
    with definition.active(definition.LQ05):
        series = observer_mtf.all_series(m1, max(m1) + MINUTE)
    print(f"{se2.VERSION} threshold comparison - 1M minutes {len(m1)} - {min(m1):%Y-%m-%d} to {max(m1):%Y-%m-%d %H:%M} UTC")
    res = compare(series)
    ok = True
    for tf, r in res.items():
        ok &= r["identical_except_significance"]
        cells = " | ".join(f"m {m}: {c.get(se2.SIGNIFICANT, 0)} shown ({100 * c.get(se2.SIGNIFICANT, 0) / max(r['internal'], 1):.0f} %, "
                           f"{c.get(se2.SIGNIFICANT, 0) / max(r['days'], 1):.1f}/day)" for m, c in r["by_m"].items())
        unev = r["by_m"][str(THRESHOLDS[0])].get(se2.UNEVALUABLE, 0)
        print(f"{tf:>3} internal {r['internal']:6} (unevaluable {unev}) - breaks {r['breaks']} - {cells} - "
              f"outputs identical except significance: {r['identical_except_significance']}")
    return 0 if ok else 2


if __name__ == "__main__":
    raise SystemExit(main())
