"""Phase 1 — Visual Market Map. A picture of values the engine already produced; it computes no market facts.

Sources (all existing): the evaluated candle series, the engine's EMA5 function and live EMA, the engine's
latest confirmed swings, structural SL, opposing level and room. Nothing here can produce BUY/SELL/WAIT.
"""
from __future__ import annotations

from bisect import bisect_right
from dataclasses import dataclass, replace
from datetime import datetime, timedelta
from decimal import ROUND_DOWN, Decimal

from bots.xau_screenshot.coach.context import CoachContext, ema_by_index
from bots.xau_screenshot.coach.journey import OBSERVED, build_journey
from bots.xau_screenshot.config import LEVEL_LOOKBACK_BARS
from bots.xau_screenshot.market_data.candles import Candle
from bots.xau_screenshot.models import Direction, LevelStatus, RoomReason, StructureState
from bots.xau_screenshot.sessions import KILL_ZONE, DisplaySettings, at, load_display, occurrences, trading_day_start

VISIBLE_CANDLES = 40

COLOURS = {
    "bull": "#2e9e5b",
    "bear": "#d0443e",
    "ema": "#1f6fd1",
    "live": "#0b5394",
    "swing_high": "#b03a2e",
    "swing_low": "#1e8449",
    "sl": "#e67e22",
    "opposing": "#7d3c98",
    "room_ref": "#7f8c8d",
    "e3_ref": "#6c3483",
    "grid": "#e5e8eb",
    "axis": "#95a5a6",
    "text": "#2c3e50",
}


def _p(value: Decimal | None) -> str:
    return "n/a" if value is None else str(value.quantize(Decimal("0.01"), rounding=ROUND_DOWN))


@dataclass(frozen=True)
class SwingMark:
    opened_at: datetime
    price: Decimal


@dataclass(frozen=True)
class ChartLevel:
    kind: str  # swing_high | swing_low | sl | opposing | room_ref | live | e3_ref
    price: Decimal
    label: str


@dataclass(frozen=True)
class MarketMap:
    candles: tuple[Candle, ...]
    ema: tuple[Decimal | None, ...]
    forming: Candle | None
    live_price: Decimal | None
    live_ema: Decimal | None
    completed_ema: Decimal | None
    swing_high: SwingMark | None
    swing_low: SwingMark | None
    levels: tuple[ChartLevel, ...]
    structure_label: str
    room_label: str
    journey_marks: tuple[tuple[str, datetime], ...] = ()  # (code E1/E2/E3, candle) of the current journey only
    e2_ring: tuple[datetime, Decimal] | None = None  # engine EMA5 at the E2 candle
    e3_ref: tuple[datetime, Decimal] | None = None  # E2 high (bullish) / low (bearish): explanatory only
    journey_bullish: bool = True


def _structure_label(ctx: CoachContext) -> str:
    e = ctx.evaluation
    if e.structure is StructureState.HH_HL:
        return "Structure: HH/HL  ▲ bullish"
    if e.structure is StructureState.LH_LL:
        return "Structure: LH/LL  ▼ bearish"
    if e.structure is StructureState.TRANSITION:
        arrow = {"BULLISH": "  ▲ bullish break", "BEARISH": "  ▼ bearish break"}.get(e.transition_direction.value, "  ◆ no direction")
        return f"Structure: TRANSITION{arrow}"
    return "Structure: UNCLEAR"


def _room(ctx: CoachContext) -> tuple[str, list[ChartLevel]]:
    """Room label and its lines, straight from the engine's room evaluation and diagnostics."""
    d, e = ctx.diagnostics, ctx.evaluation
    levels: list[ChartLevel] = []
    if d.room_direction is None:
        return f"Room {e.room.value}: no room direction (market control and structure give no side)", levels

    bullish = d.room_direction is Direction.BULLISH
    name = "resistance" if bullish else "support"
    if d.room_level is not None:
        levels.append(ChartLevel("opposing", d.room_level, f"{name.capitalize()} {_p(d.room_level)}"))
    if d.room_close is not None:
        step = ctx.rules.rules.min_room
        ref = d.room_close + step if bullish else d.room_close - step
        levels.append(ChartLevel("room_ref", ref, f"{_p(step)}-point room mark {_p(ref)}"))

    if e.room_reason is RoomReason.OPPOSING_LEVEL and e.room_points is not None:
        label = (f"Room {e.room.value}: {_p(e.room_points)} points from close {_p(d.room_close)} to {name} "
                 f"{_p(d.room_level)} (needs {_p(ctx.rules.rules.min_room)})")
    elif e.room_reason in (RoomReason.BREAKOUT_NO_RESISTANCE, RoomReason.BREAKDOWN_NO_SUPPORT):
        label = f"Room {e.room.value}: no confirmed {name} in the last {LEVEL_LOOKBACK_BARS} bars"
    else:
        status = ctx.diagnostics.snapshot.facts.levels
        undetermined = (status.resistance_status if bullish else status.support_status) is LevelStatus.UNCLEAR
        label = f"Room {e.room.value}: {name} undetermined" if undetermined else f"Room {e.room.value}"
    return label, levels


def build_market_map(ctx: CoachContext, visible: int = VISIBLE_CANDLES) -> MarketMap | None:
    if ctx.series is None or not ctx.series.completed:
        return None
    d, e = ctx.diagnostics, ctx.evaluation
    snap = d.snapshot
    completed = ctx.series.completed
    ema_all = ema_by_index(completed)  # the engine's own EMA5 function over the same closes
    first = max(0, len(completed) - visible)

    swing_high = SwingMark(d.last_highs[-1].candle.opened_at, d.last_highs[-1].price) if d.last_highs else None
    swing_low = SwingMark(d.last_lows[-1].candle.opened_at, d.last_lows[-1].price) if d.last_lows else None

    levels: list[ChartLevel] = []
    sl = e.structural_sl
    for mark, kind, name in ((swing_high, "swing_high", "Swing high"), (swing_low, "swing_low", "Swing low")):
        if mark is None:
            continue
        if sl is not None and mark.price == sl:
            levels.append(ChartLevel("sl", sl, f"SL = {name.lower()} {_p(sl)}"))
        else:
            levels.append(ChartLevel(kind, mark.price, f"{name} {_p(mark.price)}"))
    if sl is not None and all(lv.kind != "sl" for lv in levels):
        levels.append(ChartLevel("sl", sl, f"SL {_p(sl)}"))

    room_label, room_levels = _room(ctx)
    levels.extend(room_levels)
    if snap.live_price is not None:
        levels.append(ChartLevel("live", snap.live_price, f"LIVE {snap.live_price}"))

    journey = build_journey(ctx)
    journey_marks = tuple((s.code, s.opened_at) for s in journey.steps if s.status == OBSERVED) if journey else ()
    if journey is not None and journey.e2_ref is not None and journey.e2_ref[0] >= completed[first].opened_at:
        name = "retest high" if journey.direction is Direction.BULLISH else "retest low"
        levels.append(ChartLevel("e3_ref", journey.e2_ref[1], f"{name} {_p(journey.e2_ref[1])} (continuation ref)"))

    return MarketMap(
        candles=tuple(completed[first:]),
        ema=tuple(ema_all[first:]),
        forming=ctx.series.forming,
        live_price=snap.live_price,
        live_ema=snap.live_ema,
        completed_ema=snap.completed_ema,
        swing_high=swing_high,
        swing_low=swing_low,
        levels=tuple(levels),
        structure_label=_structure_label(ctx),
        room_label=room_label,
        journey_marks=journey_marks,
        e2_ring=journey.e2_ring if journey else None,
        e3_ref=journey.e2_ref if journey else None,
        journey_bullish=journey is None or journey.direction is Direction.BULLISH,
    )


def with_live(chart: MarketMap, live_price: Decimal | None, live_ema: Decimal | None) -> MarketMap:
    """Same completed-candle picture; only the live price line and live EMA point move."""
    levels = tuple(lv for lv in chart.levels if lv.kind != "live")
    if live_price is not None:
        levels += (ChartLevel("live", live_price, f"LIVE {live_price}"),)
    return replace(chart, live_price=live_price, live_ema=live_ema, levels=levels)


# --- Drawing (Tkinter Canvas) -----------------------------------------------------------------------


@dataclass(frozen=True)
class Frame:
    width: int
    height: int
    left: int = 38  # the price scale sits in this margin, outside the candles
    right: int = 150
    top: int = 52  # the session strip sits above the plot (two lanes)
    bottom: int = 46

    @property
    def plot_right(self) -> int:
        return self.width - self.right

    @property
    def plot_bottom(self) -> int:
        return self.height - self.bottom


def price_range(chart: MarketMap) -> tuple[Decimal, Decimal]:
    prices = [c.high for c in chart.candles] + [c.low for c in chart.candles] + [lv.price for lv in chart.levels]
    prices += [v for v in chart.ema if v is not None]
    lo, hi = min(prices), max(prices)
    pad = max((hi - lo) * Decimal("0.04"), Decimal("0.05"))
    return lo - pad, hi + pad


def price_to_y(price: Decimal, lo: Decimal, hi: Decimal, frame: Frame) -> float:
    span = float(hi - lo) or 1.0
    return frame.top + (float(hi - price) / span) * (frame.plot_bottom - frame.top)


def _spread(ys: list[float], gap: float = 13.0) -> list[float]:
    """Push label positions apart so they do not overlap (order preserved)."""
    order = sorted(range(len(ys)), key=lambda i: ys[i])
    out = list(ys)
    for a, b in zip(order, order[1:]):
        if out[b] - out[a] < gap:
            out[b] = out[a] + gap
    return out


TEXT_LEFT = 8  # title and footer text start at the canvas edge, not the plot
PRICE_STEPS = tuple(Decimal(s) for s in ("0.5", "1", "2", "2.5", "5", "10", "20", "25", "50", "100"))
TIME_STEPS = (15, 30, 60, 120, 180, 240, 360, 480, 720, 1440)  # minutes
MIN_PRICE_GAP, MIN_TIME_GAP = 32.0, 46.0  # pixels between grid labels


def price_ticks(lo: Decimal, hi: Decimal, frame: Frame) -> list[Decimal]:
    """Round prices inside (lo, hi), spaced so their labels never touch."""
    px = (frame.plot_bottom - frame.top) / float(hi - lo or 1)
    step = next((s for s in PRICE_STEPS if float(s) * px >= MIN_PRICE_GAP), PRICE_STEPS[-1])
    first = (lo / step).to_integral_value(rounding="ROUND_CEILING") * step
    out = []
    while first < hi:
        out.append(first)
        first += step
    return out


def time_ticks(candles: tuple[Candle, ...], slot: float) -> list[tuple[int, str]]:
    """(candle index, HH:MM) at round chart times (the trading-day date is drawn on the day-start line)."""
    per = 15
    step = next((m for m in TIME_STEPS if m / per * slot >= MIN_TIME_GAP), TIME_STEPS[-1])
    return [(i, f"{c.opened_at:%H:%M}") for i, c in enumerate(candles)
            if not (c.opened_at.hour * 60 + c.opened_at.minute) % step]


def day_starts(candles: tuple[Candle, ...]) -> list[int]:
    """Indexes of the candles that open a trading day (05:30 IST)."""
    return [i for i, c in enumerate(candles) if c.opened_at == trading_day_start(c.opened_at)]


SESSION_COLOURS = {"ASIA": "#f7dc6f", "LONDON": "#85c1e9", "NEW YORK": "#82e0aa"}
KZ_FILL, KZ_INK = "#fdebd0", "#b9770e"
LANE = {"ASIA": 0, "NEW YORK": 0, "LONDON": 1}  # Asia and New York never overlap; London overlaps both


def _x_at(chart: MarketMap, frame: Frame, slot: float, t: datetime) -> float:
    """Canvas x of an instant on the candle slots (a time inside a candle falls inside its slot)."""
    times = [c.opened_at for c in chart.candles]
    i = bisect_right(times, t) - 1
    if i < 0:
        return frame.left
    offset = min(max((t - times[i]) / timedelta(minutes=15), 0.0), 1.0)
    return min(max(frame.left + slot * (i + offset), frame.left), frame.plot_right)


def _draw_sessions(canvas, chart: MarketMap, frame: Frame, slot: float, settings: DisplaySettings) -> None:
    """Kill Zones as tints behind the candles, sessions as a two-lane strip above the plot. Display only."""
    first = chart.candles[0].opened_at
    last = chart.candles[-1].opened_at + timedelta(minutes=30)  # through the forming slot
    for o in occurrences(settings.kill_zones, first, last):
        x0, x1 = _x_at(chart, frame, slot, o.start), _x_at(chart, frame, slot, o.end)
        if x1 - x0 < 1:
            continue
        canvas.create_rectangle(x0, frame.top, x1, frame.plot_bottom, fill=KZ_FILL, outline="",
                                tags=("session", "kill_zone"))
        if x1 - x0 >= 26:
            canvas.create_text((x0 + x1) / 2, frame.top + 2, anchor="n", text=o.window.short, fill=KZ_INK,
                               font=("Segoe UI", 6, "bold"), tags=("session", "kill_zone_label"))
    lane_h = (frame.top - 32) / 2
    for o in occurrences(settings.sessions, first, last):
        x0, x1 = _x_at(chart, frame, slot, o.start), _x_at(chart, frame, slot, o.end)
        if x1 - x0 < 1:
            continue
        y0 = 31 + LANE[o.window.short] * lane_h
        canvas.create_rectangle(x0, y0, x1, y0 + lane_h - 1, fill=SESSION_COLOURS[o.window.short], outline="white",
                                tags=("session", "session_bar"))
        text = o.window.short if x1 - x0 >= 44 else o.window.short.split()[0][:2] if x1 - x0 >= 14 else ""
        if text:
            canvas.create_text((x0 + x1) / 2, y0 + lane_h / 2, text=text, fill=COLOURS["text"],
                               font=("Segoe UI", 6, "bold"), tags=("session", "session_label"))


def price_at_y(chart: MarketMap, width: int, height: int, y_px: float) -> Decimal | None:
    """The price under a canvas y (inside the plot), on the same scale draw_market_map used."""
    if chart is None or not chart.candles:
        return None
    frame = Frame(width, height)
    if not frame.top <= y_px <= frame.plot_bottom:
        return None
    lo, hi = price_range(chart)
    share = Decimal(str((y_px - frame.top) / (frame.plot_bottom - frame.top)))
    return (hi - (hi - lo) * share).quantize(Decimal("0.01"))


def hover_text(chart: MarketMap, i: int, settings: DisplaySettings | None = None) -> str:
    """Two lines: time · session · Kill Zone, then O/H/L/C."""
    c = chart.candles[i]
    settings = settings or load_display()
    found = at(c.opened_at, settings.windows)
    where = [o.window.name for o in found if o.window.kind != KILL_ZONE] or ["between sessions"]
    where += [o.window.name for o in found if o.window.kind == KILL_ZONE]
    return (f"{c.opened_at:%d %b %H:%M}–{c.opened_at + timedelta(minutes=15):%H:%M} · {' · '.join(where)}\n"
            f"O {_p(c.open)}  H {_p(c.high)}  L {_p(c.low)}  C {_p(c.close)}")


MAP_TAG = {"E1": "cross", "E2": "retest", "E3": "cont."}  # D4: EMA-path marks, never "E1/E2/E3" on the chart


def _draw_journey(canvas, chart: MarketMap, x, y, frame: Frame) -> None:
    """Current journey only, completed candles only (the forming bar is never marked)."""
    index = {c.opened_at: i for i, c in enumerate(chart.candles)}
    colour = "#6c3483"
    for label, opened_at in chart.journey_marks:
        i = index.get(opened_at)
        if i is None:
            continue
        c = chart.candles[i]
        ty = y(c.low) + 10 if chart.journey_bullish else y(c.high) - 10
        canvas.create_text(x(i), ty, text=MAP_TAG.get(label, label), fill=colour, font=("Segoe UI", 7, "bold"),
                           tags=("journey_tag", f"journey:{label}"))
    if chart.e2_ring is not None and chart.e2_ring[0] in index and chart.e2_ring[1] is not None:
        rx, ry = x(index[chart.e2_ring[0]]), y(chart.e2_ring[1])
        canvas.create_oval(rx - 5, ry - 5, rx + 5, ry + 5, outline=colour, width=2, tags=("e2_ring",))


_DASH = {"e3_ref": (2, 2), "swing_high": (4, 3), "swing_low": (4, 3), "sl": (), "opposing": (8, 3), "room_ref": (2, 3), "live": (6, 2)}


def draw_market_map(canvas, chart: MarketMap | None, width: int, height: int) -> None:
    canvas.delete("all")
    if chart is None or not chart.candles:
        canvas.create_text(width / 2, height / 2, text="No candles to draw yet", fill=COLOURS["text"], tags=("empty",))
        return
    frame = Frame(width, height)
    lo, hi = price_range(chart)
    y = lambda price: price_to_y(price, lo, hi, frame)  # noqa: E731
    slots = len(chart.candles) + 1
    slot = (frame.plot_right - frame.left) / slots
    x = lambda i: frame.left + slot * (i + 0.5)  # noqa: E731
    body = max(2.0, slot * 0.6)

    _draw_sessions(canvas, chart, frame, slot, load_display())
    canvas.create_rectangle(frame.left, frame.top, frame.plot_right, frame.plot_bottom, outline=COLOURS["grid"], tags=("frame",))
    for price in price_ticks(lo, hi, frame):
        gy = y(price)
        canvas.create_line(frame.left, gy, frame.plot_right, gy, fill=COLOURS["grid"], tags=("grid", "price_grid"))
        canvas.create_text(frame.left - 3, gy, anchor="e", text=f"{price:.0f}" if price == price.to_integral_value() else f"{price:.1f}",
                           fill=COLOURS["axis"], font=("Segoe UI", 7), tags=("grid", "price_tick"))
    for i, label in time_ticks(chart.candles, slot):
        gx = x(i)
        canvas.create_line(gx, frame.top, gx, frame.plot_bottom, fill=COLOURS["grid"], tags=("grid", "time_grid"))
        canvas.create_text(gx, frame.plot_bottom + 1, anchor="n", text=label, fill=COLOURS["axis"],
                           font=("Segoe UI", 7), tags=("grid", "time_tick"))
    for i in day_starts(chart.candles):
        dx = frame.left + slot * i
        canvas.create_line(dx, frame.top, dx, frame.plot_bottom, fill="#566573", dash=(4, 3),
                           tags=("grid", "day_start"))
        canvas.create_text(dx + 2, frame.top + 12, anchor="nw",
                           text=f"{chart.candles[i].opened_at:%d %b}", fill="#566573",
                           font=("Segoe UI", 7, "bold"), tags=("grid", "day_label"))
    canvas.create_text(TEXT_LEFT, 6, anchor="nw", text=chart.structure_label, fill=COLOURS["text"],
                       font=("Segoe UI", 10, "bold"), tags=("structure",))

    for i, c in enumerate(chart.candles):
        colour = COLOURS["bull"] if c.close >= c.open else COLOURS["bear"]
        cx = x(i)
        canvas.create_line(cx, y(c.high), cx, y(c.low), fill=colour, tags=("candle", "wick"))
        top, bottom = y(max(c.open, c.close)), y(min(c.open, c.close))
        canvas.create_rectangle(cx - body / 2, top, cx + body / 2, max(bottom, top + 1), fill=colour, outline=colour,
                                tags=("candle", "body"))

    if chart.forming is not None:
        f, fx = chart.forming, x(len(chart.candles))
        top, bottom = y(max(f.open, f.close)), y(min(f.open, f.close))
        canvas.create_line(fx, y(f.high), fx, y(f.low), fill=COLOURS["live"], dash=(2, 2), tags=("forming",))
        canvas.create_rectangle(fx - body / 2, top, fx + body / 2, max(bottom, top + 1), outline=COLOURS["live"],
                                dash=(2, 2), tags=("forming",))

    points = [(x(i), y(v)) for i, v in enumerate(chart.ema) if v is not None]
    if len(points) >= 2:
        canvas.create_line(*[coord for pt in points for coord in pt], fill=COLOURS["ema"], width=2, tags=("ema",))
    if chart.live_ema is not None and points:
        lx, ly = x(len(chart.candles)), y(chart.live_ema)
        canvas.create_line(points[-1][0], points[-1][1], lx, ly, fill=COLOURS["ema"], width=2, dash=(3, 2), tags=("ema_live",))
        canvas.create_oval(lx - 3, ly - 3, lx + 3, ly + 3, outline=COLOURS["ema"], fill="white", tags=("ema_live",))

    first_time = chart.candles[0].opened_at
    for mark, kind, above in ((chart.swing_high, "swing_high", True), (chart.swing_low, "swing_low", False)):
        if mark is None or mark.opened_at < first_time:
            continue
        i = next(k for k, c in enumerate(chart.candles) if c.opened_at == mark.opened_at)
        my = y(mark.price)
        tri = (x(i) - 5, my - 12, x(i) + 5, my - 12, x(i), my - 4) if above else (x(i) - 5, my + 12, x(i) + 5, my + 12, x(i), my + 4)
        canvas.create_polygon(*tri, fill=COLOURS[kind], tags=("swing_marker", kind))

    _draw_journey(canvas, chart, x, y, frame)

    label_ys = _spread([y(lv.price) for lv in chart.levels])
    start = {c.opened_at: x(i) for i, c in enumerate(chart.candles)}
    for lv, ly in zip(chart.levels, label_ys):
        ly0 = y(lv.price)
        width_px = 2 if lv.kind in ("sl", "live") else 1
        x0 = start.get(chart.e3_ref[0], frame.left) if lv.kind == "e3_ref" and chart.e3_ref else frame.left
        canvas.create_line(x0, ly0, frame.plot_right, ly0, fill=COLOURS[lv.kind], dash=_DASH[lv.kind],
                           width=width_px, tags=("level", f"level:{lv.kind}"))
        canvas.create_text(frame.plot_right + 6, ly, anchor="w", text=lv.label, fill=COLOURS[lv.kind],
                           font=("Segoe UI", 8, "bold" if lv.kind in ("sl", "live") else "normal"),
                           tags=("level_label", f"label:{lv.kind}"))

    canvas.create_text(TEXT_LEFT, frame.plot_bottom + 14, anchor="nw",
                       text=f"{chart.candles[0].opened_at:%H:%M} → {chart.candles[-1].opened_at:%H:%M}  ·  "
                            f"EMA5 {_p(chart.completed_ema)} (close)  ·  dashed bar = live",
                       fill=COLOURS["room_ref"], font=("Segoe UI", 8), tags=("axis",))
    canvas.create_text(TEXT_LEFT, frame.plot_bottom + 28, anchor="nw", text=chart.room_label, fill=COLOURS["text"],
                       font=("Segoe UI", 9), tags=("room",))


# --- Candle Inspector helpers (same slot geometry as draw_market_map; drawing itself unchanged) --------------------


def candle_index_at(chart: MarketMap | None, width: int, x_px: float) -> int | None:
    """Index of the completed candle whose slot contains x (the forming slot and the label margin -> None)."""
    if chart is None or not chart.candles:
        return None
    frame = Frame(width, 1)
    slot = (frame.plot_right - frame.left) / (len(chart.candles) + 1)
    if not frame.left <= x_px < frame.left + slot * len(chart.candles):
        return None
    return int((x_px - frame.left) // slot)


def candle_box(chart: MarketMap, width: int, height: int, i: int) -> tuple[float, float, float, float]:
    """Canvas rectangle marking candle i: its slot, the full plot height (visible even for a tiny candle)."""
    frame = Frame(width, height)
    slot = (frame.plot_right - frame.left) / (len(chart.candles) + 1)
    x0 = frame.left + slot * i
    return x0, frame.top + 1, x0 + slot, frame.plot_bottom - 1


def candle_anchor(chart: MarketMap, width: int, height: int, i: int) -> tuple[float, float, float, float, float]:
    """(centre x, y of high, y of low, plot top, plot bottom) for candle i — for markers drawn beside a candle."""
    frame = Frame(width, height)
    lo, hi = price_range(chart)
    slot = (frame.plot_right - frame.left) / (len(chart.candles) + 1)
    c = chart.candles[i]
    return (frame.left + slot * (i + 0.5), price_to_y(c.high, lo, hi, frame), price_to_y(c.low, lo, hi, frame),
            frame.top, frame.plot_bottom)
