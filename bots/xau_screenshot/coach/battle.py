"""Phase 5 — Battle Map (approved 2026-10-10). Where the completed close and the live price sit relative to the
current structural range (latest confirmed swing low / swing high), and whether the engine counted a break.

Every value is an existing CoachContext / diagnostics fact. Distances are plain differences in price points
("pts" in the compact strip lines).
No swing, structure, EMA, level or decision logic lives here; nothing here can produce BUY/SELL/WAIT.
"""
from __future__ import annotations

from dataclasses import dataclass, replace
from decimal import ROUND_DOWN, Decimal

from bots.xau_screenshot.coach.context import CoachContext, MarketState, StructureContext, structure_context
from bots.xau_screenshot.config import LEVEL_LOOKBACK_BARS
from bots.xau_screenshot.models import Direction, RoomReason

INSIDE = "INSIDE RANGE"
TRADED_ABOVE = "TRADED ABOVE, CLOSED BACK INSIDE"
TRADED_BELOW = "TRADED BELOW, CLOSED BACK INSIDE"
CLOSED_ABOVE = "CLOSED ABOVE SWING HIGH"
CLOSED_BELOW = "CLOSED BELOW SWING LOW"
RETURNED_INSIDE = "RETURNED INSIDE"
UNAVAILABLE = "RANGE UNAVAILABLE"

ENGINE_NOTE = ("The engine counts a close beyond a swing as a break; the structure state changes only when new swings "
               "confirm (two candles each side).")


def _p(value: Decimal | None) -> str:
    return "n/a" if value is None else str(value.quantize(Decimal("0.01"), rounding=ROUND_DOWN))


def points(a: Decimal, b: Decimal) -> Decimal:
    """|a − b| in price points, truncated to the 0.01 tick."""
    return abs(a - b).quantize(Decimal("0.01"), rounding=ROUND_DOWN)


@dataclass(frozen=True)
class Battle:
    state: str
    swing_high: Decimal | None
    swing_low: Decimal | None
    close: Decimal
    candle_high: Decimal
    candle_low: Decimal
    live: Decimal | None
    ema_close: Decimal | None
    ema_live: Decimal | None
    opposing: Decimal | None
    opposing_name: str | None  # resistance | support
    room_ref: Decimal | None
    room_step: Decimal | None  # the rulebook's Rule 5 room (price points) behind room_ref
    explanation: tuple[str, ...]
    structure_line: str

    @property
    def distances(self) -> str:
        return f"close {self.close}: " + self._where(self.close)

    def _where(self, price: Decimal) -> str:
        parts = []
        if self.swing_high is not None:
            side = "below" if price <= self.swing_high else "above"
            parts.append(f"{points(price, self.swing_high)} pts {side} the swing high")
        if self.swing_low is not None:
            side = "above" if price >= self.swing_low else "below"
            parts.append(f"{points(price, self.swing_low)} pts {side} the swing low")
        return " · ".join(parts) if parts else "no confirmed swings to measure from"

    @property
    def live_line(self) -> str | None:
        if self.live is None:
            return None
        hi, lo, live = self.swing_high, self.swing_low, self.live
        if hi is None or lo is None:
            return f"LIVE {live}: {self._where(live)}"
        if self.state == CLOSED_ABOVE and live <= hi:
            return (f"LIVE {live} is back inside the range ({points(live, hi)} pts below the swing high), "
                    "while the completed close remains above it.")
        if self.state == CLOSED_BELOW and live >= lo:
            return (f"LIVE {live} is back inside the range ({points(live, lo)} pts above the swing low), "
                    "while the completed close remains below it.")
        if live > hi:
            return f"LIVE {live}: above the swing high (not a completed close), {points(live, hi)} pts above it."
        if live < lo:
            return f"LIVE {live}: below the swing low (not a completed close), {points(live, lo)} pts below it."
        return (f"LIVE {live}: inside the range, {points(live, hi)} pts below the swing high · {points(live, lo)} pts "
                "above the swing low.")


HEADLINE = {
    INSIDE: "Inside the range: no break either way yet.",
    TRADED_ABOVE: "Price went above the swing high but closed back inside: no break.",
    TRADED_BELOW: "Price went below the swing low but closed back inside: no break.",
    CLOSED_ABOVE: "Closed above the swing high: upside break.",
    CLOSED_BELOW: "Closed below the swing low: downside break.",
    RETURNED_INSIDE: "The last break did not hold: back inside the range.",
    UNAVAILABLE: "No clear range yet: not enough confirmed swings.",
}


def watch_lines(b: Battle) -> list[tuple[str, str]]:
    """(kind, text): the one or two closes that change the picture, measured from the completed close."""
    hi, lo, close = b.swing_high, b.swing_low, b.close
    if hi is None or lo is None:
        return []
    if b.state == CLOSED_ABOVE:
        lines = [("high", f"▲ Break stays valid while 15M closes hold above {_p(hi)} (close is {points(close, hi)} pts above)")]
        if b.opposing is not None:
            lines.append(("opposing", f"◆ Next {b.opposing_name}: {_p(b.opposing)} ({points(close, b.opposing)} pts from close)"))
        return lines
    if b.state == CLOSED_BELOW:
        lines = [("low", f"▼ Break stays valid while 15M closes hold below {_p(lo)} (close is {points(close, lo)} pts below)")]
        if b.opposing is not None:
            lines.append(("opposing", f"◆ Next {b.opposing_name}: {_p(b.opposing)} ({points(close, b.opposing)} pts from close)"))
        return lines
    return [("high", f"▲ Upside break: a 15M close above {_p(hi)} ({points(close, hi)} pts from close)"),
            ("low", f"▼ Downside break: a 15M close below {_p(lo)} ({points(close, lo)} pts from close)")]


def short_live_line(b: Battle) -> str | None:
    """The live price in one short line: where it is now (not a completed close)."""
    if b.live is None:
        return None
    hi, lo, live = b.swing_high, b.swing_low, b.live
    if hi is None or lo is None:
        return f"LIVE {live}"
    if b.state == CLOSED_ABOVE and live <= hi:
        where = f"back inside the range, {points(live, hi)} pts below the swing high"
    elif b.state == CLOSED_BELOW and live >= lo:
        where = f"back inside the range, {points(live, lo)} pts above the swing low"
    elif live > hi:
        where = f"above the swing high by {points(live, hi)} pts (not a close yet)"
    elif live < lo:
        where = f"below the swing low by {points(live, lo)} pts (not a close yet)"
    else:
        where = f"inside · {points(live, hi)} pts to swing high · {points(live, lo)} pts to swing low"
    return f"LIVE {live}: {where}"


def _structure_line(state: MarketState, direction: str) -> str:
    return {
        MarketState.TRENDING_BULLISH: "HH/HL: the range runs from the latest higher low to the latest higher high.",
        MarketState.TRENDING_BEARISH: "LH/LL: the range runs from the latest lower high to the latest lower low.",
        MarketState.TRANSITION: f"TRANSITION: the swings disagree, and the close already broke the swing {direction}.",
        MarketState.SIDEWAYS: "The swings disagree and the close is inside both.",
        MarketState.UNCLEAR: "Not enough confirmed swings to describe the structure.",
    }[state]


def _opposing_sentence(ctx: CoachContext) -> str:
    e, d = ctx.evaluation, ctx.diagnostics
    if d.room_direction is None:
        return ""
    name = "resistance" if d.room_direction is Direction.BULLISH else "support"
    if e.room_reason is RoomReason.OPPOSING_LEVEL and d.room_level is not None and e.room_points is not None:
        return f" Nearest opposing level: {d.room_level} ({points(e.room_points, Decimal(0))} pts away)."
    if e.room_reason in (RoomReason.BREAKOUT_NO_RESISTANCE, RoomReason.BREAKDOWN_NO_SUPPORT):
        return f" There is no confirmed {name} in the last {LEVEL_LOOKBACK_BARS} bars."
    return ""


def _returned(ctx: CoachContext) -> str | None:
    """'above' / 'below' when the previous candle closed beyond the SAME swing level and this close is back inside."""
    prev = ctx.previous
    if prev is None:
        return None
    d, now = ctx.diagnostics, ctx.structure_context
    before = structure_context(prev)
    if (before is StructureContext.BREAKOUT_ACCEPTANCE and prev.bullish_break_level == d.bullish_break_level
            and now in (StructureContext.INSIDE_STRUCTURE, StructureContext.BREAKOUT_ATTEMPT)):
        return "above"
    if (before is StructureContext.BREAKDOWN_ACCEPTANCE and prev.bearish_break_level == d.bearish_break_level
            and now in (StructureContext.INSIDE_STRUCTURE, StructureContext.BREAKDOWN_ATTEMPT)):
        return "below"
    return None


def build_battle(ctx: CoachContext) -> Battle | None:
    d, e = ctx.diagnostics, ctx.evaluation
    c = d.latest
    if c is None:
        return None
    snap = d.snapshot
    hi, lo = d.bullish_break_level, d.bearish_break_level
    sc = ctx.structure_context
    returned = _returned(ctx)

    if hi is None or lo is None:
        state = UNAVAILABLE
        missing = " and ".join(n for n, v in (("swing high", hi), ("swing low", lo)) if v is None)
        explanation = (f"Not enough confirmed swings to frame the battle: {missing} unavailable.",)
    elif returned == "above":
        state = RETURNED_INSIDE
        again = (f"traded above it again (high {c.high}) but closed back inside"
                 if sc is StructureContext.BREAKOUT_ATTEMPT else "closed back inside")
        explanation = (f"The previous candle closed above the swing high {hi}; this candle {again} at {c.close}, "
                       f"{points(c.close, hi)} pts below it.",)
    elif returned == "below":
        state = RETURNED_INSIDE
        again = (f"traded below it again (low {c.low}) but closed back inside"
                 if sc is StructureContext.BREAKDOWN_ATTEMPT else "closed back inside")
        explanation = (f"The previous candle closed below the swing low {lo}; this candle {again} at {c.close}, "
                       f"{points(c.close, lo)} pts above it.",)
    elif sc is StructureContext.BREAKOUT_ACCEPTANCE:
        state = CLOSED_ABOVE
        explanation = (f"The completed close {c.close} is {points(c.close, hi)} pts above the latest swing high {hi}; "
                       "the engine counts this close as a break.",
                       "The map now shows that swing high as the structural level below price." + _opposing_sentence(ctx))
    elif sc is StructureContext.BREAKDOWN_ACCEPTANCE:
        state = CLOSED_BELOW
        explanation = (f"The completed close {c.close} is {points(c.close, lo)} pts below the latest swing low {lo}; "
                       "the engine counts this close as a break.",
                       "The map now shows that swing low as the structural level above price." + _opposing_sentence(ctx))
    elif sc is StructureContext.BREAKOUT_ATTEMPT:
        state = TRADED_ABOVE
        explanation = (f"Price traded above the swing high {hi} during the candle (high {c.high}), but the completed "
                       f"close {c.close} is back inside, {points(c.close, hi)} pts below it.",)
    elif sc is StructureContext.BREAKDOWN_ATTEMPT:
        state = TRADED_BELOW
        explanation = (f"Price traded below the swing low {lo} during the candle (low {c.low}), but the completed "
                       f"close {c.close} is back inside, {points(c.close, lo)} pts above it.",)
    else:
        state = INSIDE
        explanation = (f"The completed close is inside the current structural range between the latest swing low {lo} "
                       f"and swing high {hi}.",)

    room_ref = None
    if d.room_direction is not None and d.room_close is not None:
        step = ctx.rules.rules.min_room
        room_ref = d.room_close + step if d.room_direction is Direction.BULLISH else d.room_close - step

    broken = "high" if e.transition_direction.value == "BULLISH" else "low"
    return Battle(
        state=state,
        swing_high=hi,
        swing_low=lo,
        close=c.close,
        candle_high=c.high,
        candle_low=c.low,
        live=snap.live_price,
        ema_close=snap.completed_ema,
        ema_live=snap.live_ema,
        opposing=d.room_level,
        opposing_name=None if d.room_direction is None else ("resistance" if d.room_direction is Direction.BULLISH else "support"),
        room_ref=room_ref,
        room_step=ctx.rules.rules.min_room if room_ref is not None else None,
        explanation=explanation,
        structure_line=_structure_line(ctx.market_state, broken),
    )


def with_live(battle: Battle, live: Decimal | None, ema_live: Decimal | None) -> Battle:
    """The completed-candle battle stays; only the live price and live EMA5 move."""
    return replace(battle, live=live, ema_live=ema_live)


# --- Drawing (Tkinter Canvas) ---------------------------------------------------------------------------

STATE_COLOURS = {CLOSED_ABOVE: "#1e8449", CLOSED_BELOW: "#b03a2e", TRADED_ABOVE: "#9a5b00", TRADED_BELOW: "#9a5b00",
                 RETURNED_INSIDE: "#9a5b00", INSIDE: "#5f6b76", UNAVAILABLE: "#5f6b76"}
COLOURS = {"range": "#c9d1d9", "close": "#1f2a36", "live": "#0b5394", "ema": "#1f6fd1", "opposing": "#7d3c98",
           "room_ref": "#7f8c8d", "attempt": "#9a5b00", "text": "#2c3e50", "muted": "#5f6b76",
           "high": "#b03a2e", "low": "#1e8449"}


def bar_prices(b: Battle) -> list[Decimal]:
    prices = [p for p in (b.swing_high, b.swing_low, b.close, b.live, b.ema_close, b.ema_live, b.opposing, b.room_ref)
              if p is not None]
    if b.state in (TRADED_ABOVE, RETURNED_INSIDE):
        prices.append(b.candle_high)
    if b.state in (TRADED_BELOW, RETURNED_INSIDE):
        prices.append(b.candle_low)
    return prices


def price_to_x(price: Decimal, lo: Decimal, hi: Decimal, left: float, right: float) -> float:
    span = float(hi - lo) or 1.0
    return left + float(price - lo) / span * (right - left)


def draw_battle(canvas, battle: Battle | None, width: int, height: int) -> None:
    canvas.delete("all")
    if battle is None:
        canvas.create_text(8, 8, anchor="nw", text="CURRENT BATTLE — no completed candle yet", fill=COLOURS["muted"],
                           tags=("empty",))
        return
    left, right = 14.0, width - 14.0
    canvas.create_text(8, 4, anchor="nw", text="CURRENT BATTLE", font=("Segoe UI", 9, "bold"), fill=COLOURS["muted"],
                       tags=("title",))
    state = canvas.create_text(width - 12, 5, anchor="ne", text=battle.state, font=("Segoe UI", 8, "bold"), fill="white",
                               tags=("state",))
    x0, y0, x1, y1 = canvas.bbox(state)
    canvas.tag_lower(canvas.create_rectangle(x0 - 5, y0 - 1, x1 + 5, y1 + 1, fill=STATE_COLOURS[battle.state],
                                             outline="", tags=("state_pill",)), state)

    prices = bar_prices(battle)
    lo, hi = min(prices), max(prices)
    pad = max((hi - lo) * Decimal("0.04"), Decimal("0.05"))
    lo, hi = lo - pad, hi + pad
    x = lambda p: price_to_x(p, lo, hi, left, right)  # noqa: E731
    y = 34

    canvas.create_line(left, y, right, y, fill="#e5e8eb", width=2, tags=("axis",))
    if battle.swing_high is not None and battle.swing_low is not None:
        canvas.create_line(x(battle.swing_low), y, x(battle.swing_high), y, fill=COLOURS["range"], width=8,
                           capstyle="butt", tags=("range",))
    labels = []
    for level, kind, anchor in ((battle.swing_low, "low", "nw"), (battle.swing_high, "high", "ne")):
        if level is None:
            continue
        lx = x(level)
        canvas.create_line(lx, y - 9, lx, y + 9, fill=COLOURS[kind], width=2, tags=("swing", f"swing:{kind}"))
        labels.append(canvas.create_text(lx, y + 11, anchor=anchor, text=f"Swing {kind} {_p(level)}",
                                         fill=COLOURS[kind], font=("Segoe UI", 7),
                                         tags=("swing_label", f"swing_label:{kind}")))
    if len(labels) == 2:  # a narrow range: the two labels would overlap, so the high one drops to a second line
        (_, _, low_right, _), (high_left, _, _, _) = canvas.bbox(labels[0]), canvas.bbox(labels[1])
        if low_right + 4 > high_left:
            canvas.move(labels[1], 0, 10)
    label_bottom = max((canvas.bbox(i)[3] for i in labels), default=y + 11)
    if battle.state in (TRADED_ABOVE, RETURNED_INSIDE) and battle.swing_high is not None and battle.candle_high > battle.swing_high:
        ax = x(battle.candle_high)
        canvas.create_polygon(ax - 4, y - 6, ax + 4, y - 6, ax, y - 13, fill=COLOURS["attempt"], tags=("attempt",))
    if battle.state in (TRADED_BELOW, RETURNED_INSIDE) and battle.swing_low is not None and battle.candle_low < battle.swing_low:
        ax = x(battle.candle_low)
        canvas.create_polygon(ax - 4, y + 6, ax + 4, y + 6, ax, y + 13, fill=COLOURS["attempt"], tags=("attempt",))
    if battle.ema_close is not None:
        ex = x(battle.ema_close)
        canvas.create_line(ex, y - 7, ex, y + 7, fill=COLOURS["ema"], width=2, tags=("ema",))
    if battle.ema_live is not None:
        ex = x(battle.ema_live)
        canvas.create_line(ex, y - 7, ex, y + 7, fill=COLOURS["ema"], dash=(2, 2), tags=("ema_live",))
    if battle.opposing is not None:
        ox = x(battle.opposing)
        canvas.create_polygon(ox, y - 6, ox + 5, y, ox, y + 6, ox - 5, y, fill=COLOURS["opposing"], tags=("opposing",))
    if battle.room_ref is not None:
        rx = x(battle.room_ref)
        canvas.create_line(rx, y - 10, rx, y + 10, fill=COLOURS["room_ref"], dash=(1, 2), tags=("room_ref",))
    cx = x(battle.close)
    canvas.create_polygon(cx - 5, y - 15, cx + 5, y - 15, cx, y - 6, fill=COLOURS["close"], tags=("close",))
    if battle.live is not None:
        lx = x(battle.live)
        canvas.create_oval(lx - 4, y - 4, lx + 4, y + 4, fill=COLOURS["live"], outline="white", tags=("live",))

    head_colour = COLOURS["text"] if battle.state in (INSIDE, UNAVAILABLE) else STATE_COLOURS[battle.state]
    lines = [("headline", HEADLINE[battle.state], head_colour, ("Segoe UI", 10, "bold"))]
    lines += [("watch", text, COLOURS[kind], ("Segoe UI", 9)) for kind, text in watch_lines(battle)]
    lines.append(("live_line", short_live_line(battle) or "", COLOURS["live"], ("Segoe UI", 9, "bold")))
    ty = max(y + 22, label_bottom + 4)
    for tag, text, colour, font in lines:
        if not text:
            continue
        item = canvas.create_text(8, ty, anchor="nw", text=text, fill=colour, font=font, width=width - 16, tags=(tag,))
        ty = canvas.bbox(item)[3] + 3
    canvas.create_text(8, ty + 2, anchor="nw", text="▼ last close · ● live · │ EMA5 · ◆ next opposing level",
                       fill=COLOURS["muted"], font=("Segoe UI", 7), tags=("legend",))
