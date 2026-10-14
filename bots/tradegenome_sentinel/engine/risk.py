"""Risk arithmetic from a module's levels, the instrument's cost model and the plan's risk policy (architecture
§5.2). Price points and R only, never currency. The checks compare exact decimals; display values are truncated to
two places, never rounded. No fill is simulated here.
"""
from __future__ import annotations

from dataclasses import dataclass
from decimal import ROUND_DOWN, Decimal

from bots.tradegenome_sentinel.engine.contracts import Levels

CENT = Decimal(1) / 100
CHECK_CODES = {"min_room": "RISK.TARGET_TOO_CLOSE", "min_rr": "RISK.RR_TOO_LOW", "stop_sanity": "RISK.STOP_TOO_TIGHT"}


@dataclass(frozen=True)
class PolicyCheck:
    name: str
    code: str  # the WAIT code when it fails
    passed: bool
    detail: str


@dataclass(frozen=True)
class RiskView:
    stop_distance: Decimal
    room: Decimal
    rr_gross: Decimal | None  # exact; None if the stop distance is zero
    rr_gross_display: str
    costs: tuple[tuple[str, Decimal | None], ...]  # per component, entry and exit fills; None = unknown
    slippage_per_fill: Decimal
    cost_total: Decimal  # C = known fees on both fills + 2 × slippage row
    rr_net: Decimal | None  # (room − C) / (stop_distance + C)
    rr_net_display: str
    checks: tuple[PolicyCheck, ...]

    @property
    def passed(self) -> bool:
        return all(c.passed for c in self.checks)

    def failing_codes(self) -> tuple[str, ...]:
        return tuple(c.code for c in self.checks if not c.passed)


def truncate(d: Decimal | None) -> str:
    return "n/a" if d is None else str(d.quantize(CENT, rounding=ROUND_DOWN))


def risk_view(lv: Levels, side: str, costs, policy, atr: Decimal | None, slippage: Decimal) -> RiskView:
    """`costs`: a CostModel; `policy`: a RiskPolicy; `atr`: ATR of the policy's stop-sanity timeframe known at t."""
    stop = abs(lv.entry_ref - lv.stop)
    target = lv.targets[0].price
    room = abs(target - lv.entry_ref)
    exit_side = "sell" if side == "buy" else "buy"
    parts = [(f"entry.{c.name}", c.points) for c in costs.per_fill(side, lv.entry_ref, "market")]
    parts += [(f"exit.{c.name}", c.points) for c in costs.per_fill(exit_side, target, "limit")]
    total = sum((p for _, p in parts if p is not None), Decimal(0)) + 2 * slippage
    gross = room / stop if stop else None
    net = (room - total) / (stop + total) if stop + total else None
    checks = []
    if policy.min_room is not None:
        checks.append(PolicyCheck("min_room", CHECK_CODES["min_room"], room >= policy.min_room,
                                  f"room {room} >= {policy.min_room}"))
    checks.append(PolicyCheck("min_rr", CHECK_CODES["min_rr"], room >= policy.min_rr * stop,
                              f"gross: room {room} >= {policy.min_rr} × stop {stop}"))
    tf, mult = policy.stop_sanity_atr
    if atr is None:
        checks.append(PolicyCheck("stop_sanity", CHECK_CODES["stop_sanity"], False, f"ATR({tf}) unknown at t"))
    else:
        checks.append(PolicyCheck("stop_sanity", CHECK_CODES["stop_sanity"], stop >= mult * atr,
                                  f"stop {stop} >= {mult} × ATR({tf}) {atr}"))
    return RiskView(stop, room, gross, truncate(gross), tuple(parts), slippage, total, net, truncate(net),
                    tuple(checks))
