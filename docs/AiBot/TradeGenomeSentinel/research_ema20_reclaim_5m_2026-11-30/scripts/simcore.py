"""The numba exit simulator shared by deep_grid / drill scripts (copied from deep_grid.sim, unchanged)."""
import numpy as np
from numba import njit

HORIZON = 24 * 60


@njit(cache=True)
def sim(o, h, l, c, last5, lo5, hi5, emin, n_end, side, e, risk, tick, fee, slip,
        tgt_r, be_r, trail_kind, trail_from, trail_dist, part_r, tstop):
    """One trade. trail_kind 0 none, 1 under 5M candles, 2 behind best. part_r 0 = no half booking.
    Returns (net points per 1 unit, gross, exit minute index, reason 0 stop 1 target 2 time 3 end)."""
    s = side
    sl = e - s * risk
    tgt = e + s * tgt_r * risk if tgt_r > 0 else np.nan
    pl = e + s * part_r * risk if part_r > 0 else np.nan
    best = e
    q = 1.0  # open size
    booked = 0.0  # gross from the booked half
    fee_px = e  # notional for fees
    last = min(n_end, emin + HORIZON)
    for mm in range(emin, last):
        oo, hh, ll, cc = o[mm], h[mm], l[mm], c[mm]
        first = mm == emin
        if (ll <= sl) if s == 1 else (hh >= sl):
            px = sl if first else (min(sl, oo) if s == 1 else max(sl, oo))
            g = booked + q * (px - e) * s
            return g - fee * (fee_px + q * px) - 2 * slip, g, mm, 0
        favx = (cc if first else hh) if s == 1 else (cc if first else ll)
        if q == 1.0 and part_r > 0 and ((favx >= pl) if s == 1 else (favx <= pl)):
            booked += 0.5 * (pl - e) * s
            fee_px += 0.5 * pl
            q = 0.5
        if tgt_r > 0 and ((favx >= tgt) if s == 1 else (favx <= tgt)):
            g = booked + q * (tgt - e) * s
            return g - fee * (fee_px + q * tgt) - 2 * slip, g, mm, 1
        best = max(best, favx) if s == 1 else min(best, favx)
        gain = (best - e) * s / risk
        new = np.nan
        if be_r > 0 and gain >= be_r:
            new = e
        if trail_kind == 1 and gain >= trail_from and last5[mm]:
            t = lo5[mm] - tick if s == 1 else hi5[mm] + tick
            t = max(t, e) if s == 1 else min(t, e)
            new = t if np.isnan(new) else (max(new, t) if s == 1 else min(new, t))
        if trail_kind == 2 and gain >= trail_from:
            t = best - s * trail_dist * risk
            new = t if np.isnan(new) else (max(new, t) if s == 1 else min(new, t))
        if not np.isnan(new) and ((new < cc) if s == 1 else (new > cc)):
            sl = max(sl, new) if s == 1 else min(sl, new)
        if tstop > 0 and mm - emin + 1 >= tstop:
            g = booked + q * (cc - e) * s
            return g - fee * (fee_px + q * cc) - 2 * slip, g, mm, 2
    cc = c[last - 1]
    g = booked + q * (cc - e) * s
    return g - fee * (fee_px + q * cc) - 2 * slip, g, last - 1, 3
