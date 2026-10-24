"""P6 research plan (15_P6_SIMULATION_SPEC_SIM_0_1.md §2, §11.1): every input identity, rule constant and reporting
choice of a simulation run, hashed. A run is refused when its plan, or any input it names, differs.
"""
from __future__ import annotations

import hashlib
import json
from datetime import datetime, timedelta
from decimal import Decimal, getcontext
from pathlib import Path

from bots.tradegenome_sentinel.engine.ledger import dumps, jsonable
from bots.tradegenome_sentinel.research.simulate import SIM_VERSION, VARIANTS

REPO = Path(__file__).resolve().parents[3]
RESEARCH = REPO / "storage/bot-sentinel/research"
LEDGER_RUN = "p4_fbb36b5102a1"  # arch §18 "P5 close-out", Decision 1 (authoritative)
LEDGER_SHA256 = "232fc39cc2733df3f282a626802f0eb2d80be84d2a7e64572496760eb17f4345"
SNAPSHOT = REPO / "storage/bot-sentinel/observer/0c6c9a4616ea/snapshot_lq-0.5_regime-0.2_dcd2bbfc5e78.json"
MODULES = {"sweep_reclaim@sr-0.2": "e1d1ace3149f3a95", "breakout_retest@bo-0.2": "a3a5f0c1973dbcf1"}
ENGINE = "eng-0.2"
# Input profiles: the default is the authoritative run above and reproduces its plan exactly. Other profiles name a
# research ledger (e.g. the sr-0.3 validation run, 21_SR_0_3_FIX_PLAN.md §5); choosing one never changes the default.
DEFAULT_PROFILE = "sr-0.2"
PROFILES = {"sr-0.2": {"ledger_run": LEDGER_RUN, "ledger_sha256": LEDGER_SHA256, "modules": MODULES},
            # experimental sr-0.3 validation run (R-1 … R-7 and O-1 … O-5 passed 2026-10-16); not authoritative (S-10)
            "sr-0.3": {"ledger_run": "p4_e09d8d6df46b",
                       "ledger_sha256": "24201c8b1862ac93aca0f5c37a05047a5719977c9167a3994ae2dcca548101bd",
                       "modules": {"sweep_reclaim@sr-0.3": "87fd7a15e1d14082",
                                   "breakout_retest@bo-0.2": "a3a5f0c1973dbcf1"}},
            # experimental sr-0.4 validation run (13_… §20, CTO decision 2026-10-17); not authoritative (S-10 open)
            "sr-0.4": {"ledger_run": "p4_960ed0f706a1",
                       "ledger_sha256": "8620654f22239becc030c330014a15529c6444296d56b7d63bd7e9d078fa597b",
                       "modules": {"sweep_reclaim@sr-0.4": "e0058178aa557cbf",
                                   "breakout_retest@bo-0.2": "a3a5f0c1973dbcf1"}},
            # sr-0.5 on eng-0.3 (13_… §21, 12_… §23; acceptance in sr05_validation); not authoritative, not the default
            "sr-0.5": {"ledger_run": "p4_7ac915c02603",
                       "ledger_sha256": "50e6cb754bafdb3249586fa54b467b076e75115deff9b2ab91fb529e9736df12",
                       "engine": "eng-0.3",
                       "modules": {"sweep_reclaim@sr-0.5": "487932def4df119b",
                                   "breakout_retest@bo-0.2": "a3a5f0c1973dbcf1"}}}
DATASET_ID, PERIODS_ID = "0c6c9a4616ea", "ef5d6df58cda"
SLIPPAGE_ROWS = (Decimal("0.00"), Decimal("0.10"), Decimal("0.25"), Decimal("0.50"))  # lq-0.1 P33
PRIMARY_SLIPPAGE = Decimal("0.10")  # the P4 engine's risk-display row; recheck arithmetic only (no outcome use)
BOOKS = ("book:sweep_reclaim", "book:breakout_retest", "book:combined",
         "baseline:mirror:sweep_reclaim", "baseline:mirror:breakout_retest")
BOOTSTRAP = {"B": 10000, "method": "percentile", "unit": "closed trade, iid, with replacement",
             "seed": 20261015, "rng": "random.Random(int(sha256(f'{seed}|{book}|{fee_model}|{slippage}')[:16], 16))",
             "bounds": "sorted means at floor(0.05*B) and ceil(0.95*B)-1", "variants": ["base"]}
SUBPERIODS_IST = (("SP1", "2026-02-19", "2026-03-24"), ("SP2", "2026-03-24", "2026-05-09"),
                  ("SP3", "2026-05-09", "2026-06-24"))  # G-20: lq-0.1 boundaries kept after D1
SLICES = ("direction", "subperiod", "setup_class", "h4_state", "context_type", "anchor_tf", "target_tf")
STATUS = "development · provisional · not evidence"  # G-27
REQUIREMENTS = (
    "SIM-IN-1", "SIM-IN-2", "SIM-IN-3", "SIM-EL-1", "SIM-EL-2", "SIM-BK-1", "SIM-BK-2", "SIM-BK-3", "SIM-BK-4",
    "SIM-BK-5", "SIM-BK-6", "SIM-EN-1", "SIM-EN-2", "SIM-EN-3", "SIM-EN-4", "SIM-EN-5", "SIM-EN-6", "SIM-PX-1",
    "SIM-PX-2", "SIM-PX-3", "SIM-PX-4", "SIM-PX-5", "SIM-PX-6", "SIM-PX-7", "SIM-PX-8", "SIM-PX-9", "SIM-CO-1",
    "SIM-CO-2", "SIM-CO-3", "SIM-CO-4", "SIM-CO-5", "SIM-ME-1", "SIM-ME-2", "SIM-ME-3", "SIM-ME-4", "SIM-ME-5",
    "SIM-ME-6", "SIM-ME-7", "SIM-ME-8", "SIM-ME-9", "SIM-ME-10", "SIM-DT-1", "SIM-DT-2", "SIM-DT-3", "SIM-DT-4",
    "SIM-DT-5", "SIM-DT-6", "SIM-OR-1", "SIM-OR-2", "SIM-OW-1", "SIM-OW-2")


class PlanRefused(RuntimeError):
    pass


def sha256_file(path: Path) -> str:
    return hashlib.sha256(Path(path).read_bytes()).hexdigest()


def summary_identity(summary: dict) -> str:
    """The P4 summary without `seconds` (wall time differs between rebuilds; HANDOVER §0 step 3)."""
    return hashlib.sha256(dumps({k: v for k, v in summary.items() if k != "seconds"}).encode()).hexdigest()


def build(*, summary: dict, gated_identity: dict, tzdata: str, period: tuple, calendar_version: str, spec, policy,
          delay: timedelta, fee_models, snapshot_facts_sha256: str, profile: str = DEFAULT_PROFILE) -> dict:
    p = PROFILES[profile]
    return jsonable({
        "sim_version": SIM_VERSION,
        "spec": "docs/AiBot/TradeGenomeSentinel/15_P6_SIMULATION_SPEC_SIM_0_1.md (approved 2026-10-15, §17)",
        "status": STATUS,
        "inputs": {
            "ledger_run": p["ledger_run"], "ledger_sha256": p["ledger_sha256"],
            "summary_identity": summary_identity(summary), "engine": p.get("engine", ENGINE), "modules": p["modules"],
            "snapshot": SNAPSHOT.relative_to(REPO).as_posix(), "facts_sha256": snapshot_facts_sha256,
            "dataset_id": DATASET_ID, "periods_id": PERIODS_ID, "gated_cache_identity": gated_identity,
            "tzdata": tzdata, "calendar": calendar_version,
        },
        "period": {"name": "development", "from": period[0], "to": period[1]},
        "instrument": {"spec_version": spec.spec_version, "instrument_id": spec.instrument_id,
                       "tick_size": spec.tick_size, "contract_multiplier": spec.contract_multiplier,
                       "multiplier_verified": spec.multiplier_verified},
        "decision_delay_seconds": int(delay.total_seconds()),
        "risk_policy": {"version": policy.version, "min_room": policy.min_room, "min_rr": policy.min_rr,
                        "stop_sanity_atr": list(policy.stop_sanity_atr),
                        "max_entries_per_day": policy.max_entries_per_day, "daily_stop_r": policy.daily_stop_r,
                        "daily_stop_basis": "gross R, inclusive (G-5)", "max_hold_minutes": int(policy.max_hold.total_seconds() // 60)},
        "costs": {"fee_models": [{"version": m.version, "rate": m.rate, "status": status}
                                 for (_, m), status in zip(fee_models, ("confirmed", "unconfirmed"))],
                  "fee_price_basis": "model fill price before slippage (G-17)",
                  "slippage_rows": list(SLIPPAGE_ROWS), "slippage_unit": "points per market fill",
                  "unknown": {"spread": None, "funding": None, "contract_multiplier": None}},
        "books": list(BOOKS),
        "variants": [{"id": v.id, "max_hold_bars": v.max_hold_bars, "trade_through": v.trade_through,
                      "limits": v.limits} for v in VARIANTS],
        "metrics": {"slices": list(SLICES), "subperiods_ist": [list(s) for s in SUBPERIODS_IST],
                    "bootstrap": BOOTSTRAP, "profit_factor_basis": "R (points also reported) (G-21)",
                    "decimal_context": {"prec": getcontext().prec, "rounding": getcontext().rounding},
                    "display": "truncated to 2 dp, never rounded"},
        "requirements": list(REQUIREMENTS),
    })


def plan_hash(plan: dict) -> str:
    return hashlib.sha256(dumps(plan).encode()).hexdigest()[:16]


def verify(plan: dict, *, ledger_path: Path, summary: dict, validation_start) -> None:
    """Refusals of §11.1. `validation_start`: the first instant after development (sealed)."""
    if sha256_file(ledger_path) != plan["inputs"]["ledger_sha256"]:
        raise PlanRefused("LEDGER_SHA: the ledger differs from the plan")
    if summary.get("ledger_sha256") != plan["inputs"]["ledger_sha256"]:
        raise PlanRefused("LEDGER_SHA: the summary records another ledger")
    if summary_identity(summary) != plan["inputs"]["summary_identity"]:
        raise PlanRefused("SUMMARY: the P4 summary differs from the plan")
    if summary["versions"]["engine"] != plan["inputs"]["engine"] or summary["versions"]["modules"] != plan["inputs"]["modules"]:
        raise PlanRefused("VERSIONS: engine or module versions differ from the plan")
    frm, to = (datetime.fromisoformat(plan["period"][k]) for k in ("from", "to"))
    if not frm < to or to > validation_start:
        raise PlanRefused("SEALED: the plan period reaches into validation or holdout")


def canonical_json(x) -> str:
    return json.dumps(json.loads(dumps(x)), indent=1, sort_keys=True, ensure_ascii=False) + "\n"
