"""P4 replay driver (12_OPPORTUNITY_ENGINE_ARCHITECTURE.md §7.1, §10 P4, §13): `sweep_reclaim` sr-0.1 and
`breakout_retest` bo-0.1 through one engine over the lq-0.5 snapshot and the gated 1M cache. Files only.

    python -m bots.tradegenome_sentinel.research.replay [--from ISO] [--to ISO] [--out DIR] [--modules 0.2|0.1|0.3|0.4|0.5]

The clock is every open-market session 3M close in (from, to]: the closes of 3M session entries, minus the closed
instants (`SessionCalendar.closed`), so a closure's boundary close (17:00 New York) is never evaluated and the first
instant after a reopen is the first 3M close of the new session. The default period is the development period
(`data/gate_lq02.PERIODS`, 2026-02-19 → 2026-06-24 IST). Nothing is simulated: no entry, exit, cost outcome or metric
(P6). The ledger is append-only JSONL (engine/ledger.py); the summary counts candidates per phase, terminal reasons,
decisions and module-level evaluability.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import sys
import time
from collections import Counter, defaultdict
from datetime import datetime
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel.context import snapshot as snapshot_mod
from bots.tradegenome_sentinel.context.market_context import PROVIDERS
from bots.tradegenome_sentinel.data.gate_lq02 import PERIODS
from bots.tradegenome_sentinel.engine.contracts import ACTIONABLE, TERMINAL
from bots.tradegenome_sentinel.engine.engine import ENGINE_VERSION, Engine
from bots.tradegenome_sentinel.engine.ledger import Ledger, dumps
from bots.tradegenome_sentinel.instrument import coindcx_xau as cx
from bots.tradegenome_sentinel.modules.breakout_retest.module import BreakoutRetest, BreakoutRetest02
from bots.tradegenome_sentinel.modules.sweep_reclaim.module import (SweepReclaim, SweepReclaim02, SweepReclaim03,
                                                                SweepReclaim04, SweepReclaim05)
from bots.tradegenome_sentinel.research.replay_context import ReplayHistory

REPO = Path(__file__).resolve().parents[3]
SNAPSHOT = REPO / "storage/bot-sentinel/observer/0c6c9a4616ea/snapshot_lq-0.5_regime-0.2_dcd2bbfc5e78.json"
OUT = REPO / "storage/bot-sentinel/research"
SLIPPAGE_PER_FILL = Decimal("0.10")  # lq-0.1 P33 primary slippage row (risk display only in P4)
DEVELOPMENT = PERIODS["development"]


# Module sets by version. 0.1 is kept to reproduce the historical run p4_7450d0eebdb9; 0.2 corrects only the 4H
# dealing range to the specified current structure references (12_… §19). Rules are identical.
MODULE_SETS = {"0.1": (SweepReclaim, BreakoutRetest), "0.2": (SweepReclaim02, BreakoutRetest02),
               "0.3": (SweepReclaim03, BreakoutRetest02),  # 0.3: sr-0.3 (13_… §19); not the default
               "0.4": (SweepReclaim04, BreakoutRetest02),  # 0.4: sr-0.4 (13_… §20); not the default, S-10 open
               "0.5": (SweepReclaim05, BreakoutRetest02)}  # 0.5: sr-0.5 (13_… §21) on eng-0.3; not the default
ENGINE_FOR = {"0.5": "eng-0.3"}  # 12_… §23; every other set runs on eng-0.2 (ENGINE_VERSION)
LATEST = "0.2"


def modules(version: str = LATEST):
    return tuple(cls() for cls in MODULE_SETS[version])


def history(market: cx.CoinDcxXau, snapshot_path: Path = SNAPSHOT) -> ReplayHistory:
    src = market.gated_source()
    m1 = src.all_m1()
    series = market.calendar.build_series(m1, src.data_end)
    return ReplayHistory(series, m1, snapshot_mod.load(snapshot_path), PROVIDERS)


def engine(market: cx.CoinDcxXau, hist, ledger: Ledger, mods=None, version: str = ENGINE_VERSION) -> Engine:
    e = Engine(market.spec.instrument_id, market.calendar, market.costs, market.risk_policy, cx.DECISION_DELAY,
               SLIPPAGE_PER_FILL, ledger, hist.versions, version)
    for m in mods if mods is not None else modules():
        e.register(m)
    return e


def instants(hist, calendar, start: datetime, end: datetime):
    """Open-market session 3M closes in (start, end]."""
    for entry in hist._series["3M"].entries:
        t = entry.closes_at
        if t <= start:
            continue
        if t > end:
            break
        if calendar.closed(t) is None:
            yield t


def run(start: datetime, end: datetime, ledger_path: Path | None, hist=None, market=None, mods=None,
        progress=None, engine_version: str = ENGINE_VERSION) -> dict:
    market = market or cx.CoinDcxXau()
    hist = hist or history(market)
    mods = mods if mods is not None else modules()
    ledger = Ledger(ledger_path)
    e = engine(market, hist, ledger, mods, engine_version)
    decisions, reasons, module_u = Counter(), Counter(), Counter()
    u_instants = 0
    n = 0
    clock = time.time()
    for t in instants(hist, market.calendar, start, end):
        ctx = hist.at(t)
        a = e.evaluate(ctx)
        decisions[a.decision] += 1
        reasons[a.reasons[0] if a.reasons else "-"] += 1
        unevaluable = [f"{m.manifest.module_id}:{c}" for m in mods for c in m.unevaluable(ctx)]
        if unevaluable:
            u_instants += 1
            module_u.update(unevaluable)
        n += 1
        if progress and n % 2000 == 0:
            progress(f"{t.isoformat()}  instants={n}  candidates={len(e.candidates())}  {time.time() - clock:.0f}s")
    return summarise(e, ledger, start, end, n, decisions, reasons, module_u, u_instants)


def summarise(e: Engine, ledger: Ledger, start, end, n, decisions, reasons, module_u, u_instants) -> dict:
    by_module: dict[str, dict] = {}
    cands = e.candidates()
    for c in cands:
        m = by_module.setdefault(c.module_id, {"candidates": 0, "reached_phase": Counter(), "final_state": Counter(),
                                               "terminal_reason": Counter(), "direction": Counter(),
                                               "seed_phase": Counter(), "setups": 0})
        m["candidates"] += 1
        m["direction"][c.direction] += 1
        m["seed_phase"][c.history[0].phase] += 1
        for phase in dict.fromkeys(h.phase for h in c.history):
            m["reached_phase"][phase] += 1
        m["final_state"][c.state] += 1
        if c.state in TERMINAL:
            m["terminal_reason"][c.last_reason] += 1
        m["setups"] += sum(1 for h in c.history if h.state == ACTIONABLE and h.reason == "")
    if "sweep_reclaim" in by_module:  # C2: lq-0.1 WATCH = sr phases 3–4
        sr = [c for c in cands if c.module_id == "sweep_reclaim"]
        by_module["sweep_reclaim"]["lq01_watch"] = sum(
            1 for c in sr if any(h.phase in ("htf_confirmed", "ltf_break") for h in c.history))
        by_module["sweep_reclaim"]["confluence"] = confluence_report(sr)
    records = Counter(r["type"] for r in ledger.records)
    refused = Counter(r["code"] for r in ledger.records if r["type"] == "seed_refused")
    exclusion = mutual_exclusion(cands)
    return {
        "period": [start.isoformat(), end.isoformat()], "instants": n, "decisions": dict(decisions),
        "first_reason": dict(reasons.most_common()), "module_unevaluable_instants": u_instants,
        "module_unevaluable_codes": dict(module_u), "records": dict(records), "seed_refused": dict(refused),
        "module_defects": records.get("module_defect", 0), "mutual_exclusion": exclusion,
        "modules": {k: {kk: (dict(vv) if isinstance(vv, Counter) else vv) for kk, vv in v.items()}
                    for k, v in sorted(by_module.items())},
        "versions": e.versions,
    }


def confluence_report(sr) -> dict:
    """O-2 as approved: an absorbed candidate links to the survivor's anchor. Counts how often the survivor had
    already ended when the absorption was recorded (an owner-review item, 12_… §17)."""
    by_anchor = {c.anchors[0]: c for c in sr}
    absorbed = [c for c in sr if c.last_reason == "sr.CONFLUENCE_ABSORBED"]
    into_ended = []
    for c in absorbed:
        link = next(e for e in c.evidence if e.code == "sr.absorbed_into")
        survivor = by_anchor.get(link.fact_ids[0])
        at = c.history[-1].at
        if survivor is None or (survivor.state in TERMINAL and survivor.history[-1].at < at):
            into_ended.append(c.id)
    return {"absorbed": len(absorbed), "into_ended_survivor": len(into_ended)}


def mutual_exclusion(cands) -> dict:
    """sr-0.1 ST-10 / bo-0.1 BT-10: on a shared primary anchor, never both modules past phase 1."""
    seen = defaultdict(dict)
    for c in cands:
        if c.module_id in ("sweep_reclaim", "breakout_retest"):
            seen[c.anchors][c.module_id] = len(dict.fromkeys(h.phase for h in c.history)) > 1
    shared = {k: v for k, v in seen.items() if len(v) == 2}
    both = sorted(a[0] for a, v in shared.items() if all(v.values()))
    return {"shared_anchors": len(shared), "both_past_phase_1": both}


def run_dir(start: datetime, end: datetime, hist, mods=None, engine_version: str = ENGINE_VERSION) -> Path:
    body = json.dumps([engine_version, start.isoformat(), end.isoformat(), dict(hist.versions),
                       [f"{m.manifest.module_id}@{m.manifest.version}" for m in (mods or modules())]], sort_keys=True)
    return OUT / f"p4_{hashlib.sha256(body.encode()).hexdigest()[:12]}"


def main(argv=None) -> int:
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    ap.add_argument("--from", dest="start", default=DEVELOPMENT[0].isoformat())
    ap.add_argument("--to", dest="end", default=DEVELOPMENT[1].isoformat())
    ap.add_argument("--out", default=None)
    ap.add_argument("--modules", default=LATEST, choices=sorted(MODULE_SETS),
                    help="module set: 0.2 (current) or 0.1 (reproduces the historical run)")
    args = ap.parse_args(argv)
    start, end = datetime.fromisoformat(args.start), datetime.fromisoformat(args.end)
    market = cx.CoinDcxXau()
    print("loading the gated cache, series and lq-0.5 snapshot ...", flush=True)
    hist = history(market)
    mods = modules(args.modules)
    version = ENGINE_FOR.get(args.modules, ENGINE_VERSION)
    out = Path(args.out) if args.out else run_dir(start, end, hist, mods, version)
    out.mkdir(parents=True, exist_ok=True)
    began = time.time()
    summary = run(start, end, out / "ledger.jsonl", hist, market, mods, progress=lambda s: print(s, flush=True),
                  engine_version=version)
    summary["seconds"] = round(time.time() - began)
    ledger_bytes = (out / "ledger.jsonl").read_bytes()
    summary["ledger_sha256"] = hashlib.sha256(ledger_bytes).hexdigest()
    (out / "summary.json").write_text(json.dumps(json.loads(dumps(summary)), indent=1, sort_keys=True) + "\n",
                                      encoding="utf-8", newline="\n")
    print(json.dumps({k: summary[k] for k in ("instants", "decisions", "module_defects", "mutual_exclusion")},
                     default=str), flush=True)
    print(f"-> {out}", flush=True)
    return 0


if __name__ == "__main__":
    sys.exit(main())
