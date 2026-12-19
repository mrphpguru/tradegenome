"""Structure marks (Mark Library, SB-4 §7d): lines from price itself. round-1: round numbers."""
from __future__ import annotations

import math


def round_around(step: float, price: float) -> tuple[float, float]:
    """(round number at or above price, round number at or below price) on the grid of `step`. Exact multiples count
    on both sides. Rounded to the step's decimals so 0.1 grids stay clean."""
    dec = max(0, -int(math.floor(math.log10(step)))) + 2 if step < 1 else 2
    hi = round(math.ceil(round(price / step, 9)) * step, dec)
    lo = round(math.floor(round(price / step, 9)) * step, dec)
    return hi, lo
