"""Cost-model contract. Costs are named components in price points per unit, never one merged rate (finding F10).
Slippage rows are research-plan rows, not part of an instrument's cost model (lq-0.1 §4)."""
from __future__ import annotations

from dataclasses import dataclass
from decimal import Decimal
from typing import Protocol


@dataclass(frozen=True)
class CostComponent:
    name: str
    points: Decimal | None  # None: unknown (e.g. spread without order-book data) — never read as zero


class CostModel(Protocol):
    version: str

    def per_fill(self, side: str, price: Decimal, kind: str) -> tuple[CostComponent, ...]: ...
