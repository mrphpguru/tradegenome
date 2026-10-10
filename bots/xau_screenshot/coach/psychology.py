"""Phase 4 — Candle Psychology (approved 2026-10-10). Retrospective, descriptive reading of the completed candle.

Built from existing facts only: the current and previous candle's Rule 1 evaluation (`evaluation.control`),
`diagnostics.latest / previous / close_position`, Market State, close vs EMA5 and the existing break context.
Control wording follows `evaluation.control` exactly; this module never decides control. No wick/body ratios.
"""
from __future__ import annotations

from dataclasses import dataclass
from decimal import Decimal

from bots.xau_screenshot.coach.context import CoachContext, MarketState, StructureContext
from bots.xau_screenshot.models import EmaPosition, MarketControl


def close_third(position: Decimal | None) -> str | None:
    """Rule 1's own close-location boundaries (upper ≥ 2/3, lower ≤ 1/3), reused for wording only."""
    if position is None:
        return None
    if position * 3 >= 2:
        return "upper"
    if position * 3 <= 1:
        return "lower"
    return "middle"


@dataclass(frozen=True)
class CandlePsychology:
    control: MarketControl
    previous_control: MarketControl | None
    relation: str | None  # kept | shift | loss | None
    body: str  # bullish | bearish | no body
    percent: int | None
    third: str | None
    previous_close: Decimal | None
    vs_previous: str  # above | below | equal
    failed: str | None  # for UNCLEAR: which Rule 1 part failed
    attempt: tuple[str, Decimal] | None  # ("above", swing high) / ("below", swing low) from the existing break context
    not_proven: str | None

    # --- wording (full sentences: console senior) ----------------------------------------------------------

    def _range(self) -> str:
        return f"{self.percent}% of its range — {self.third} third"

    def _battle(self) -> str:
        p, t = self.percent, self.third
        reason = {
            "bull_not_upper": f"buyers pushed above the open, but the close fell back to {p}% of the range ({t} third)",
            "bear_not_lower": f"sellers pushed below the open, but the close came back to {p}% of the range ({t} third)",
            "bull_not_beyond_previous": f"buyers closed in the upper third, but not above the previous close {self.previous_close}",
            "bear_not_beyond_previous": f"sellers closed in the lower third, but not below the previous close {self.previous_close}",
            "no_body": "open and close were equal: neither side moved the candle",
            "no_range": "the candle had no range: neither side moved it",
        }[self.failed]
        if self.attempt is not None:
            side, level = self.attempt
            back = "below" if side == "above" else "above"
            swing = "swing high" if side == "above" else "swing low"
            reason += f"; it traded {side} the {swing} {level} but closed back {back} it"
        return reason

    @property
    def sentence(self) -> str:
        if self.control is MarketControl.BUYERS or self.control is MarketControl.SELLERS:
            who = "Buyers" if self.control is MarketControl.BUYERS else "Sellers"
            side = "above" if self.control is MarketControl.BUYERS else "below"
            text = (f"{who} controlled this completed candle ({self.body}, closed at {self._range()} — "
                    f"{side} the previous close {self.previous_close})")
            if self.relation == "kept":
                text += f"; {who.lower()} kept control"
            elif self.relation == "shift":
                text += f"; control shifted from {self.previous_control.value.lower()} to {self.control.value.lower()} on this candle"
            return text + "."
        if self.relation == "loss":
            return f"{self.previous_control.value.capitalize()} did not keep control: {self._battle()}."
        return f"Control was unclear: {self._battle()}."

    @property
    def sentences(self) -> tuple[str, ...]:
        return (self.sentence, self.not_proven) if self.not_proven else (self.sentence,)

    # --- compact wording (desktop ≤ 2 lines, console auto 1 line) -----------------------------------------------

    def compact_control(self) -> str:
        if self.control in (MarketControl.BUYERS, MarketControl.SELLERS):
            who = "Buyers" if self.control is MarketControl.BUYERS else "Sellers"
            side = "above" if self.control is MarketControl.BUYERS else "below"
            text = f"{who} controlled: {self.body}, {self.percent}% ({self.third} third), {side} prev close {self.previous_close}"
            if self.relation == "kept":
                text += f" · {who.lower()} kept control"
            elif self.relation == "shift":
                text += f" · shift {self.previous_control.value} → {self.control.value}"
            return text
        head = (f"{self.previous_control.value.capitalize()} did not keep control"
                if self.relation == "loss" else "Control unclear")
        short = {
            "bull_not_upper": f"bullish, {self.percent}% ({self.third} third)",
            "bear_not_lower": f"bearish, {self.percent}% ({self.third} third)",
            "bull_not_beyond_previous": f"upper third but not above prev close {self.previous_close}",
            "bear_not_beyond_previous": f"lower third but not below prev close {self.previous_close}",
            "no_body": "open = close",
            "no_range": "no range",
        }[self.failed]
        if self.attempt is not None:
            side, level = self.attempt
            short += f" · traded {side} swing {level}, closed back"
        return f"{head}: {short}"

    def desktop_lines(self) -> tuple[str, ...]:
        first = f"CANDLE · {self.compact_control()}"
        return (first, f"Not proven: {self.not_proven}") if self.not_proven else (first,)

    def one_line(self) -> str:
        return f"Candle: {self.compact_control()}"


def _failed(control: MarketControl, body: str, third: str | None, vs_previous: str) -> str | None:
    if control is not MarketControl.UNCLEAR:
        return None
    if third is None:
        return "no_range"
    if body == "no body":
        return "no_body"
    if body == "bullish":
        return "bull_not_upper" if third != "upper" else "bull_not_beyond_previous"
    return "bear_not_lower" if third != "lower" else "bear_not_beyond_previous"


def _not_proven(ctx: CoachContext, control: MarketControl) -> str | None:
    """At most one, in the approved order. Only for a controlled candle."""
    if control not in (MarketControl.BUYERS, MarketControl.SELLERS):
        return None
    bullish = control is MarketControl.BUYERS
    state = ctx.market_state
    e, d = ctx.evaluation, ctx.diagnostics
    if bullish and state is MarketState.TRENDING_BEARISH:
        return "One candle did not change the structure: it remains LH/LL (TRENDING BEARISH)."
    if not bullish and state is MarketState.TRENDING_BULLISH:
        return "One candle did not change the structure: it remains HH/HL (TRENDING BULLISH)."
    if state is MarketState.SIDEWAYS:
        return "The structure is still SIDEWAYS / NO COMMITMENT; one candle does not settle it."
    if bullish and e.close_vs_ema is EmaPosition.BELOW:
        return "The close stayed below EMA5."
    if not bullish and e.close_vs_ema is EmaPosition.ABOVE:
        return "The close stayed above EMA5."
    if bullish and not d.broke_above and d.bullish_break_level is not None:
        return f"The close did not break the swing high {d.bullish_break_level}."
    if not bullish and not d.broke_below and d.bearish_break_level is not None:
        return f"The close did not break the swing low {d.bearish_break_level}."
    return None


def candle_psychology(ctx: CoachContext) -> CandlePsychology | None:
    d = ctx.diagnostics
    c, p = d.latest, d.previous
    if c is None or p is None:
        return None
    control = ctx.evaluation.control
    previous_control = ctx.previous.evaluation.control if ctx.previous is not None else None

    if previous_control is None:
        relation = None
    elif control is previous_control and control is not MarketControl.UNCLEAR:
        relation = "kept"
    elif {control, previous_control} == {MarketControl.BUYERS, MarketControl.SELLERS}:
        relation = "shift"
    elif control is MarketControl.UNCLEAR and previous_control is not MarketControl.UNCLEAR:
        relation = "loss"
    else:
        relation = None

    body = "bullish" if c.close > c.open else "bearish" if c.close < c.open else "no body"
    third = close_third(d.close_position)
    vs_previous = "above" if c.close > p.close else "below" if c.close < p.close else "equal"

    attempt = None
    if control is MarketControl.UNCLEAR:
        if ctx.structure_context is StructureContext.BREAKOUT_ATTEMPT:
            attempt = ("above", d.bullish_break_level)
        elif ctx.structure_context is StructureContext.BREAKDOWN_ATTEMPT:
            attempt = ("below", d.bearish_break_level)

    return CandlePsychology(
        control=control,
        previous_control=previous_control,
        relation=relation,
        body=body,
        percent=None if d.close_position is None else int(d.close_position * 100),
        third=third,
        previous_close=p.close,
        vs_previous=vs_previous,
        failed=_failed(control, body, third, vs_previous),
        attempt=attempt,
        not_proven=_not_proven(ctx, control),
    )
