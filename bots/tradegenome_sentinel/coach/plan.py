"""The trade plan for one setup (79_TRADING_VIEW_DECISION_COACH_PLAN.md §4.1–4.4, 82 §5). Pure.

Source: the exit plan the trader picked for this strategy × instrument in My trading rules (measured options only), else
the strategy's tested plan, else the trader's default plan. Every number says where it came from. The stop is always
the strategy's own; nothing here moves it.
"""
from __future__ import annotations

from decimal import Decimal

from bots.tradegenome_sentinel.coach import rules as cr

TRAIL_WORDS = {"rsteps": "B · R-steps: at +1R the SL goes to entry, at +2R it locks +1R, and so on",
               "candle": "C · 15M candle trail: from +1R the SL sits just beyond each closed 15M candle",
               "distance": "D · the SL stays 1R behind the best price"}
RULE_TRAIL = {"emabuy": "its own trail: at +1R the SL goes to entry, then up to the lowest low of the last 3 closed 15M candles",
              "trend200": "its own steps: +1R → entry + 1 point, +2R → +1R, +3R → +2R, and each new 15M swing"}
LIQUIDITY_TARGET = set()  # engines whose target is the next liquidity (R:R minimum applies); none of today's live ones


def _d(v) -> Decimal | None:
    return None if v in (None, "") else Decimal(str(v))


def plan_for(setup, mrules: dict, replay: dict | None = None) -> dict:
    """setup: a coach.setups.Setup; mrules: coach.rules.for_market(...); replay: coach.rules.measured(...)."""
    eng = setup.engine
    tested = cr.TESTED_PLAN.get(eng, setup.plan)
    chosen = mrules["exit_plan"].get(eng)
    if chosen:
        kind, style, source = chosen["kind"], chosen.get("style"), "your exit plan (measured)"
    elif eng in cr.TESTED_PLAN:
        kind, style, source = tested["kind"], tested.get("style"), "strategy (tested)"
    else:
        kind, style, source = mrules["default_plan"]["kind"], mrules["default_plan"].get("style"), "your default plan"
    short = setup.side == "short"
    entry, stop, target = _d(setup.entry), _d(setup.stop), _d(setup.target)
    first = _d((setup.extra or {}).get("first_stop")) or stop  # an open trade's SL may have moved; 1R stays the first
    risk = abs(entry - first) if entry is not None and first is not None else None
    one_r = (entry - risk if short else entry + risk) if risk else None
    if stop is None:
        steps = ["SL: the strategy's own stop, known at its confirm close"]
    elif first != stop:
        steps = [f"SL {first} at the start (the strategy's own stop), now {stop}"]
    else:
        steps = [f"SL {stop} from the start (the strategy's own stop)"]
    rr, rr_kind = None, None
    if kind == "full":
        tgt = target if target is not None else one_r
        steps.append(f"All out at {tgt}" + (" (1 × risk)" if target is None or (risk and abs(tgt - entry) == risk) else "") if tgt is not None else "All out at the strategy's target")
        if tgt is not None and risk:
            rr = abs(tgt - entry) / risk
        rr_kind = "liquidity" if eng in LIQUIDITY_TARGET else "fixed"
    elif kind == "partial_trail":
        trail = TRAIL_WORDS.get(style, style)
        steps += [f"At {one_r} (+1R): book 50 %, SL of the rest → entry {entry}" if one_r is not None else "At +1R: book 50 %, SL of the rest → entry",
                  f"Trail the rest: {trail}"]
        rr, rr_kind = Decimal("0.5"), "worst after the first booking"
    else:  # trail only
        trail = RULE_TRAIL.get(eng, "its own trail") if style == "rule" else TRAIL_WORDS.get(style, style)
        steps += [f"No fixed target; {trail}"]
        rr_kind = "open (trail)"
    meas = (replay or {}).get(f"{eng}|{setup.market}", {}).get(cr.plan_id(kind, style if style != "rule" else None))
    return {"kind": kind, "style": style, "source": source, "name": _name(kind, style, eng),
            "entry": None if entry is None else str(entry), "stop": None if stop is None else str(stop),
            "target": None if kind != "full" else (str(target) if target is not None else (None if one_r is None else str(one_r))),
            "one_r": None if one_r is None else str(one_r), "risk_pts": None if risk is None else str(risk),
            "rr": None if rr is None else str(round(rr, 2)), "rr_kind": rr_kind, "steps": steps,
            "replay": None if not meas else {"n": meas.get("n"), "avg_r": meas.get("avg_r")}}


def _name(kind: str, style: str | None, eng: str) -> str:
    if kind == "full":
        return "Full"
    if kind == "partial_trail":
        return f"50 % at 1R + {cr.STYLE_NAMES.get(style, style)}"
    return "Trail only · " + ("its own trail" if style == "rule" else cr.STYLE_NAMES.get(style, style))
