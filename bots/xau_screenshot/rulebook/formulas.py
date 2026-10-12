"""Plain-language formulas and worked examples for a rule set, per section (shown in the Trading Rules window and
the rulebook documentation). Pure; every number comes from the RuleSet."""
from __future__ import annotations

from decimal import Decimal

from bots.xau_screenshot.rulebook.model import D1_TEXT, TP2_MODES, RuleSet

EXAMPLE_E1 = Decimal("4197.76")

FIXED_FACTS = {
    "signal": ("All six rules must pass for BUY or SELL; otherwise WAIT.",
               "1 Market control: BUY needs buyers in control; SELL needs sellers in control.",
               "2 EMA5: BUY needs price above EMA5; SELL needs price below EMA5.",
               "3 Completed candle: BUY needs a completed close above EMA5; SELL a completed close below EMA5.",
               "4 Structure: BUY needs bullish HH/HL; SELL bearish LH/LL. Transition or unclear structure blocks entry.",
               "6 Structural invalidation: BUY needs a valid swing-low reference; SELL a valid swing-high reference."),
    "execution": ("Only verified 1-minute candles inside fully verified 15-minute candles are used (alignment, OHLC "
                  "validity, duplicates, gaps, 1m-to-15m parity).",
                  "No look-ahead: a past signal, EMA, structure level or exit never uses a later candle.",
                  "Inside a 1-minute candle the order is unknown: adverse first (a stop wins over a target touched in "
                  "the same minute), and the minute is flagged ambiguous.",
                  "A moved stop becomes effective from the next 1-minute candle; a stop already passed fills at the "
                  "open.",
                  "Missing or unverified data ends the replay as incomplete — an exit is never invented."),
    "display": ("E1 / E2 / E3 mean the ladder entries only.",
                "The coach's EMA-sequence labels are 'EMA cross / retest / continuation' (D4). They are context "
                "labels only and never change BUY/SELL/WAIT (their logic and the 0.20 / 6-candle retest rule are "
                "unchanged).",
                "Distances are price points with 2 decimals (1.00 = a price change of 1.00), never pips."),
}


def _p(v: Decimal) -> str:
    return f"{v:.2f}"


def _signed(v: Decimal) -> str:
    return f"+ {_p(v)}" if v >= 0 else f"− {_p(-v)}"


def _flip(v: Decimal) -> str:
    return _signed(-v)


def formulas(rs: RuleSet, e1: Decimal = EXAMPLE_E1) -> dict[str, list[str]]:
    q = rs.e1_qty
    b1 = rs.book_qty(q, rs.m1_book_pct)
    b2 = rs.book_qty(q, rs.m2_book_pct)
    out = {
        "signal": [f"Rule 5 room: BUY needs ≥ {_p(rs.min_room)} price points from the completed close up to the next "
                   f"confirmed resistance; SELL ≥ {_p(rs.min_room)} down to the next confirmed support.",
                   f"Rules 2–3 use EMA{rs.ema_length} on completed 15-minute candles.",
                   *FIXED_FACTS["signal"]],
        "entries": [f"BUY: E2 = E1 − {_p(rs.e2_offset)}; E3 = E1 − {_p(rs.e3_offset)}",
                    f"SELL: E2 = E1 + {_p(rs.e2_offset)}; E3 = E1 + {_p(rs.e3_offset)}",
                    f"Maximum planned quantity = {rs.e1_qty} + {rs.e2_qty} + {rs.e3_qty} = {rs.max_qty} lots",
                    f"Example BUY E1 {_p(e1)} → E2 {_p(e1 - rs.e2_offset)}, E3 {_p(e1 - rs.e3_offset)}; "
                    f"SELL E1 {_p(e1)} → E2 {_p(e1 + rs.e2_offset)}, E3 {_p(e1 + rs.e3_offset)}",
                    "E1 fills at the open of the 15-minute candle after the completed signal candle, never at the "
                    "signal close. Pending entries at or beyond the initial stop are cancelled; when the stop closes "
                    "the position, the remaining pending entries are cancelled."],
        "stops": [f"BUY initial stop = E1 − {_p(rs.initial_stop)}; SELL initial stop = E1 + {_p(rs.initial_stop)}",
                  f"Example: BUY E1 {_p(e1)} → stop {_p(e1 - rs.initial_stop)}; SELL E1 {_p(e1)} → stop "
                  f"{_p(e1 + rs.initial_stop)}",
                  f"At +{_p(rs.m1_points)} (from the weighted-average filled entry, then frozen as the reference): "
                  f"book {rs.m1_book_pct}% of the original filled quantity; cancel pending E2/E3; BUY stop = "
                  f"reference {_signed(rs.m1_stop)}; SELL stop = reference {_flip(rs.m1_stop)}",
                  f"At +{_p(rs.m2_points)}: book another {rs.m2_book_pct}%; BUY stop = reference "
                  f"{_signed(rs.m2_stop)}; SELL stop = reference {_flip(rs.m2_stop)}",
                  f"At +{_p(rs.m3_points)}: {TP2_MODES[rs.tp2_mode] if rs.tp2_mode in TP2_MODES else rs.tp2_mode} "
                  "for the remaining quantity",
                  f"D1 · {D1_TEXT}",
                  f"Example BUY, E1 only ({q} at {_p(e1)}): +{_p(rs.m1_points)} at {_p(e1 + rs.m1_points)} books {b1}, "
                  f"stop {_p(e1 + rs.m1_stop)}; +{_p(rs.m2_points)} at {_p(e1 + rs.m2_points)} books {b2}, stop "
                  f"{_p(e1 + rs.m2_stop)}; +{_p(rs.m3_points)} at {_p(e1 + rs.m3_points)} — {q - b1 - b2} remain"],
        "execution": [f"Quantities round down to {rs.lot_step} lot: {rs.m1_book_pct}% of {q} = {b1}",
                      f"Maximum replay window: {rs.replay_days} days (never past now)",
                      *FIXED_FACTS["execution"]],
        "units": ["P&L = price points × lots (primary unit: point-lots)",
                  f"1.00 lot = {rs.contract_size} troy oz on CoinDCX (instrument API; not yet reconciled with a real "
                  "fill), so 1 point-lot ≈ 1 USDT before fees",
                  f"Illustrative only: {_p(rs.initial_stop)} points × {q} lots = {_p(rs.initial_stop * q)} point-lots "
                  f"≈ {_p(rs.initial_stop * q * rs.contract_size)} USDT ≈ ₹"
                  f"{_p(rs.initial_stop * q * rs.contract_size * rs.usdt_inr)} at {rs.usdt_inr} ₹/USDT (unverified "
                  "convention, not actual INR P&L)",
                  "Fees are included only when confirmed."],
        "display": [f"Prices and distances: {rs.price_decimals} decimals; smallest increment {rs.price_tick}",
                    *FIXED_FACTS["display"]],
    }
    return out
