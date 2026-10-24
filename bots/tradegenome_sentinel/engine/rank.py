"""Evidence rank (architecture §5.3): a transparent lexicographic key, never a score or a probability.

1. lifecycle stage: ACTIONABLE > AWAITING > DEVELOPING > DETECTED
2. unresolved blocking `against` items in the candidate's current evidence: fewer first
3. rr_net at the plan's slippage row: higher first; candidates without levels after those with
4. matched / declared conditions of the current phase: higher first ("6 of 7", compared exactly)
5. earliest detection, then candidate id

eng-0.3 (`rank_key_03`) changes only key 4, for steps that report pending conditions (see below).
"""
from __future__ import annotations

from fractions import Fraction

from bots.tradegenome_sentinel.engine.contracts import PROGRESS


def rank_key(c, risk) -> tuple:
    stage = PROGRESS.index(c.state) if c.state in PROGRESS else -1
    blocking = sum(1 for e in c.evidence if e.polarity == "against" and e.blocking)
    net = None if risk is None else risk.rr_net
    cond = Fraction(0) if not c.conditions or not c.conditions[1] else Fraction(c.conditions[0], c.conditions[1])
    return (-stage, blocking, net is None, -(net or 0), -cond, c.detected_at, c.id)


def rank_view(c, risk) -> dict:
    """The same key, shown so a reviewer can reproduce the order by hand."""
    return {"stage": c.state, "blocking_against": sum(1 for e in c.evidence if e.polarity == "against" and e.blocking),
            "rr_net": None if risk is None or risk.rr_net is None else risk.rr_net_display,
            "conditions": None if not c.conditions else f"{c.conditions[0]} of {c.conditions[1]}",
            "detected_at": c.detected_at.isoformat(), "id": c.id}


# ---- eng-0.3 (architecture §23): three-valued conditions --------------------------------------------------------------
# A step may report (met, declared, pending); (met, declared) means pending = 0. A pending condition has nothing to judge
# yet, so it is neither met nor failed. Key 4 becomes (met / declared higher first, then failed / declared lower first),
# with failed = declared − met − pending. With pending = 0 this orders exactly as key 4 of eng-0.2.

def _counts(c) -> tuple[int, int, int]:
    if not c.conditions:
        return 0, 0, 0
    return c.conditions[0], c.conditions[1], c.conditions[2] if len(c.conditions) > 2 else 0


def rank_key_03(c, risk) -> tuple:
    stage = PROGRESS.index(c.state) if c.state in PROGRESS else -1
    blocking = sum(1 for e in c.evidence if e.polarity == "against" and e.blocking)
    net = None if risk is None else risk.rr_net
    met, declared, pending = _counts(c)
    m = Fraction(0) if not declared else Fraction(met, declared)
    failed = Fraction(0) if not declared else Fraction(declared - met - pending, declared)
    return (-stage, blocking, net is None, -(net or 0), -m, failed, c.detected_at, c.id)


def rank_view_03(c, risk) -> dict:
    view = rank_view(c, risk)
    met, declared, pending = _counts(c)
    if pending:
        view["conditions"] = f"{met} of {declared}, {pending} pending"
    return view
