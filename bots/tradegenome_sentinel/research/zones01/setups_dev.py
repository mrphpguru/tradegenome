"""zsu (zone setup, experimental) development measurement (doc 30 Stage 6): the zone rejection setups' outcomes after costs, development period
only. NOT evidence: validation and holdout stay sealed, nothing here is a P7 result, and no file is written unless
`--out` names one (never under storage/ by default).

Inputs, all from data before the development end (DEV_TO): the gated 1M cache truncated there; zone-0.1 + rej-0.1 via
the replay overlay (refused unless its rows equal the accepted G5 artifact); lq-0.5 liquidity facts built on the same
truncated data; regime-0.3 rows on the same data. Each ACTIONABLE assessment with DEV_FROM <= C < DEV_TO becomes a
sim-0.1 `Setup`, simulated by the unchanged P6 simulator (research/simulate.py: CS-4 seal, E-1…E-12 entry, §6.1 walk,
§9 costs, POSITION_OPEN / DAILY_LIMIT gates) with its base variant, both fee models and the P33 slippage rows.

    python -m bots.tradegenome_sentinel.research.zones01.setups_dev [--out PATH]
"""
from __future__ import annotations

import json
import sys
import time
from collections import Counter
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel import definition, observer_mtf
from bots.tradegenome_sentinel.data import gate
from bots.tradegenome_sentinel.data.bars import UTC, Timeframe
from bots.tradegenome_sentinel.data.gate_lq02 import PERIODS
from bots.tradegenome_sentinel.data.loader import load_cache
from bots.tradegenome_sentinel.facts.liquidity import liquidity_facts
from bots.tradegenome_sentinel.instrument import coindcx_xau as cx
from bots.tradegenome_sentinel.live.source import fact_dict
from bots.tradegenome_sentinel.research import metrics as mx
from bots.tradegenome_sentinel.research.simulate import VARIANTS, Minutes, Setup, Simulator
from bots.tradegenome_sentinel.setups import zone_setup as zsu
from bots.tradegenome_sentinel.state.indicators import atr_through
from bots.tradegenome_sentinel.viewer import zones01_overlay as zo

DEV_FROM, DEV_TO = (t.astimezone(UTC) for t in PERIODS["development"])
FEE_MODELS = (("coindcx-fee-1", cx.FEES), ("coindcx-fee-gst-1", cx.FEES_GST))  # as research/p6.py
SLIPPAGE_ROWS = (Decimal("0.00"), Decimal("0.10"), Decimal("0.25"), Decimal("0.50"))  # lq-0.1 P33 (as research/plan.py)
PRIMARY_SLIPPAGE = Decimal("0.10")  # sim-0.1 recheck arithmetic row (as research/plan.py)
STATUS = "development · provisional · not evidence (validation and holdout sealed; no P7 claim)"


def inputs() -> dict:
    t0 = time.perf_counter()
    raw = load_cache(gate.CACHE_1M, Timeframe.M1)
    m1 = {t: b for t, b in raw.bars.items() if t < DEV_TO}  # nothing at or after the development end is read
    ov = zo.replay(raw.bars, zo.accepted_rows_sha256())  # reads only minutes before zo.SCOPE_TO == DEV_TO
    assert zo.SCOPE_TO == DEV_TO
    market = cx.CoinDcxXau()
    with definition.active(definition.LQ05):
        series = observer_mtf.all_series(m1, DEV_TO)
        facts = [fact_dict(f) for f in liquidity_facts({tf: s for tf, s in series.items() if tf is not Timeframe.M30})]
        regime = observer_mtf.compute(series)["regime"]
    ov.add_setups(facts, regime, DEV_TO)
    a15 = atr_through(series[Timeframe.M15])

    def atr15(C):
        upto = series[Timeframe.M15].upto(C)
        return a15.get(upto[-1].closes_at) if upto else None

    return {"overlay": ov, "market": market, "series": series, "atr15": atr15, "data_end": raw.last,
            "seconds": round(time.perf_counter() - t0, 1)}


def setups(ov: zo.Overlay, first_only: bool = False) -> list[Setup]:
    zones = {k.zone.key: k.zone for rows in ov.view.zones.values() for k in rows}
    out = []
    for key, rs in sorted(ov.setups.items()):
        for a in rs:
            if a.status != "ACTIONABLE" or not (DEV_FROM <= a.at < DEV_TO) or (first_only and a.rejection_n != 1):
                continue
            q = zones[key]
            out.append(Setup(
                candidate=f"{key}#{a.rejection_n}", module=f"zone_setup@{zsu.VERSION}", module_id="zone_setup",
                params_hash=zo.z.params_hash(), direction=a.side, C=a.at, ledger_seq=len(out),
                entry_ref=a.entry_ref, stop=a.stop, stop_basis="zone far edge ± P30 buffer",
                target=Decimal(a.target["price"]), target_basis=a.target["id"], levels={}, risk_at_c=a.risk or {},
                rank_position=0, same_instant=(), decision_fact_ids=(a.target["id"],),
                labels={"zone_tf": q.tf, "zone_kind": q.kind, "bias": a.bias, "direction": a.side}))
    return out


def summarise(records: list[dict]) -> dict:
    closed = [r for r in records if r["kind"] == "trade"]
    rows = {f"{fee}|{slip}": mx.outcome_row(closed, fee, slip) for fee, _ in FEE_MODELS for slip in SLIPPAGE_ROWS}
    short = {k: {x: v[x] for x in ("n", "wins", "losses", "win_rate", "expectancy_r", "sum_net_r", "profit_factor_r",
                                   "max_drawdown_r", "max_losing_streak")} for k, v in rows.items()}
    by = lambda key: {lab: mx.outcome_row([r for r in closed if r["labels"][key] == lab], "coindcx-fee-1",
                                          Decimal("0.25"))["display"]
                      for lab in sorted({r["labels"][key] for r in closed})}
    return {"funnel": mx.funnel(records), "gross": mx.gross_block(closed), "net": short,
            "by_zone_tf": by("zone_tf"), "by_kind": by("zone_kind"), "by_direction": by("direction"),
            "by_bias": by("bias")}


def run() -> dict:
    inp = inputs()
    ov, market = inp["overlay"], inp["market"]
    sim = Simulator(Minutes(inp["series"][Timeframe.M1], DEV_TO, inp["data_end"]), market.calendar,
                    market.risk_policy, inp["atr15"], market.spec.tick_size, FEE_MODELS, SLIPPAGE_ROWS,
                    cx.DECISION_DELAY, PRIMARY_SLIPPAGE)
    base = VARIANTS[0]
    assessments = [a for rs in ov.setups.values() for a in rs if DEV_FROM <= a.at < DEV_TO]
    out = {"status": STATUS, "contract": zsu.contract(), "sim_version": "sim-0.1", "variant": base.id,
           "period": [DEV_FROM.isoformat(), DEV_TO.isoformat()], "rows_sha256": ov.rows_sha256,
           "assessments": {"total": len(assessments), "by_status": dict(Counter(a.status for a in assessments)),
                           "block_codes": dict(Counter(c for a in assessments for c in a.codes))},
           "build_seconds": inp["seconds"], "books": {}}
    for name, first in (("all_rejections", False), ("first_rejection_only", True)):
        ss = setups(ov, first)
        recs = sim.run_book(f"book:zone_setup:{name}", ss, base)
        out["books"][name] = {"setups": len(ss), **summarise(recs)}
    return out


if __name__ == "__main__":
    result = run()
    text = json.dumps(result, indent=1, default=str)
    if "--out" in sys.argv[1:]:
        Path(sys.argv[sys.argv.index("--out") + 1]).write_text(text, encoding="utf-8")
    print(text)
