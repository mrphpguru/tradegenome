"""Stage A rule chain `stagea-0.1` (owner decisions 2026-10-20). Read-only; it detects nothing itself.

For one ez-0.1 rejection (viewer/entry_overlay.py row + entry, close C) every step is evaluated at C, in order:

  bias             bias-0.1 at C (setups/stage_a_bias.py) gives long or short, not WAIT
  zone_side        the rejection's trade side equals the bias direction
  liquidity        lqtaken-0.1 at C (setups/stage_a_liquidity.py): opposite-side liquidity taken / swept within the
                   window before C
  structure        the zone was created by a struct-0.1 break in the trade direction (an OB's own break; an FVG's
                   through the visible OB built on it, as the zone's "move" tag) and that break closed at or after a
                   qualifying liquidity event of the window (event at <= break close <= C)
  first_rejection  the rejection is the zone's first (n = 1)                          (rule "first": stagea-0.1)
  valid_rejection  the ez-0.2 verdict is VALID: price left the zone and came back for the first time, the wick reached
                   into it and the candle has a rejection shape (facts/rejection_quality.py) (rule "valid": stagea-0.2,
                   32_TRADER_DECISION_VIEW.md; the page's rule)

The chain passes only when every step passes; `failed` is the first step that does not. All steps are always reported.
viewer/static/chain.js implements the same rule for the page (tests/test_sentinel_stage_a_chain.py: parity).
"""
from __future__ import annotations

from collections.abc import Mapping, Sequence
from decimal import Decimal
from datetime import datetime, timedelta, timezone

from bots.tradegenome_sentinel.setups import stage_a_liquidity as sl

VERSION = "stagea-0.1"
STEPS = ("bias", "zone_side", "liquidity", "structure", "first_rejection")
VERSIONS = {"first": VERSION, "valid": "stagea-0.2"}
STEPS_BY_RULE = {"first": STEPS, "valid": STEPS[:4] + ("valid_rejection",)}
QUALITY_TEXT = {
    "NO_DEPARTURE": "price had not left the zone since it formed (the move that created it, or chop inside it)",
    "REPEAT": "a later candle of the same return; only the return's first rejection counts",
    "SHAPE": "no rejection shape: needs a rejection wick or a reclaim body closing in the trade direction",
}


def quality_reason(q) -> str:
    """The valid_rejection step's reason for an ez-0.2 verdict [code, return, depth, shape] (chain.js: same text)."""
    if not q:
        return "no ez-0.2 verdict for this rejection"
    code, ret, depth, shape = q
    pct = None if depth is None else int(Decimal(depth) * 100)
    if code == "VALID":
        return (f"valid rejection: first return after price left the zone, wick {pct}% into it, "
                f"{'rejection wick' if shape == 'wick' else 'reclaim body'}")
    if code == "LATER_RETURN":
        return f"return {ret} to the zone; only the first return counts"
    if code == "SHALLOW":
        return f"the wick reached only {pct}% into the zone (needs 25%)"
    return QUALITY_TEXT.get(code, code)
IST_MS = 19_800_000
ARROW = {"long": "↑", "short": "↓"}


def hm(t_ms: int) -> str:
    """HH:MM IST, as the page shows times."""
    return (datetime(1970, 1, 1, tzinfo=timezone.utc) + timedelta(milliseconds=t_ms + IST_MS)).strftime("%H:%M")


def tag(z: Mapping) -> str:
    return f"{'FVG' if z['kind'] == 'fvg' else 'OB'}{'↑' if z['side'] == 'bull' else '↓'}"


def move_ob(z: Mapping, rows: Sequence[Mapping], t_ms: int) -> Mapping | None:
    """The OB whose break created the zone, visible at t: the zone itself, or the OB built on this FVG."""
    if z["kind"] == "ob":
        return z
    obs = [o for o in rows if o["kind"] == "ob" and z["key"] in (o.get("derived_from") or [])
           and o["confirmed_ms"] <= t_ms and o["known_ms"] <= t_ms]
    return min(obs, key=lambda o: (o["confirmed_ms"], o["key"])) if obs else None


def evaluate(z: Mapping, entry: Sequence, rows: Sequence[Mapping], bias: Mapping, liq_config: sl.Config,
             liq_cands: Sequence[Mapping], rule: str = "first") -> dict:
    """`entry`: [at_ms (C), known_ms, side, entry, stop, risk, n, ez-0.2 verdict]; `bias`: the bias-0.1 result at C;
    `liq_cands`: stage_a_liquidity.candidates(liq_config, facts) (events of any time; only those of the window at C are
    read); `rule`: the last step, "first" (stagea-0.1) or "valid" (stagea-0.2)."""
    C, side, n = entry[0], entry[2], entry[6]
    direction = bias["direction"]
    steps = []

    def add(name, ok, reason):
        steps.append({"step": name, "pass": bool(ok), "reason": reason})

    add("bias", direction in ("long", "short"), bias["reason"])
    add("zone_side", side == direction,
        f"{tag(z)} rejection is {side}; bias is {direction}" + ("" if side == direction else " — sides differ"))

    liq_side = sl.SIDE_FOR[side]
    s = sl.side_at(liq_config, liq_cands, liq_side, C)
    add("liquidity", s["ok"], sl.describe(liq_config, side, s))

    ob = move_ob(z, rows, C)
    if ob is None:
        add("structure", False, f"No BOS / CHoCH / MSS created this {tag(z)} (no visible order block built on it)")
    else:
        label = (ob.get("attributes") or {}).get("break_label") or "break"
        brk_dir = "long" if ob["side"] == "bull" else "short"
        brk = ob["confirmed_ms"]
        before = [c for c in liq_cands if c["side"] == liq_side and C - liq_config.window_min * sl.MINUTE_MS <= c["at_ms"] <= brk
                  and c["known_ms"] <= C]
        what = f"{label}{ARROW[brk_dir]} {ob['tf']} closed {hm(brk)} IST"
        if brk_dir != side:
            add("structure", False, f"{what} is against the {side} rejection")
        elif not before:
            add("structure", False, f"{what} with no qualifying {liq_side.replace('_', '-')} liquidity event before it in the window")
        else:
            x = before[-1]
            add("structure", True, f"{what} after {liq_side.replace('_', '-')} liquidity {'swept' if x['event'] == 'sweep' else 'taken'} "
                                   f"{hm(x['at_ms'])} IST — created this {tag(z)}")
    if rule == "valid":
        q = entry[7] if len(entry) > 7 else None
        add("valid_rejection", bool(q) and q[0] == "VALID", quality_reason(q))
    else:
        add("first_rejection", n == 1, "first rejection of the zone" if n == 1 else f"rejection {n} of the zone; only the first counts")
    failed = next((x["step"] for x in steps if not x["pass"]), None)
    return {"version": VERSIONS[rule], "key": z["key"], "tf": z["tf"], "at_ms": C, "side": side, "n": n,
            "pass": failed is None, "failed": failed, "steps": steps}
