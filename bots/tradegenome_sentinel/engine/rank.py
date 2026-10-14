"""Evidence rank (architecture §5.3): a transparent lexicographic key, never a score or a probability.

1. lifecycle stage: ACTIONABLE > AWAITING > DEVELOPING > DETECTED
2. unresolved blocking `against` items in the candidate's current evidence: fewer first
3. rr_net at the plan's slippage row: higher first; candidates without levels after those with
4. matched / declared conditions of the current phase: higher first ("6 of 7", compared exactly)
5. earliest detection, then candidate id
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
