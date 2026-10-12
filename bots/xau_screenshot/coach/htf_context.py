"""Read-only 4H / 1H market context for the coach. Pure (except HtfSource's read-only request).

Context only: nothing here is an input to the six-rule engine, and BUY/SELL/WAIT never depends on it.

Data. Bars are derived, never fetched as bars or invented: a 1H / 4H candle is the exact aggregate of its 4 / 16
completed fifteen-minute CoinDCX candles and exists only when every one is present. Buckets are UTC-aligned, which is
how CoinDCX opens its own 1H (:30 IST) and 4H (01:30, 05:30, 09:30, 13:30, 17:30, 21:30 IST) candles. The bucket still
forming is reported, never classified; history before a gap is not used; everything is cut at the shown candle's
close, so a replay never sees a later candle.

Classification — structure first, EMA5 only as supporting evidence (never an input to the label):
  confirmed swings  the engine's own swing_highs / swing_lows (2 candles each side)
  confirmed shape   last two highs and last two lows: HH+HL bullish, LH+LL bearish, anything else mixed
                    (narrowing: lower high + higher low; widening: higher high + lower low; equal highs / lows)
  break levels      the last confirmed swing high and low; a close beyond one is a break (a wick only is an attempt)
  label             BULLISH / BEARISH   the confirmed shape, with no close through its own break level
                    TRANSITION          a confirmed trend closed through its own break level, or a mixed shape
                                        closed beyond a break level — developing, not confirmed by a new swing yet
                    RANGE               a mixed shape with the close inside both break levels
                    UNKNOWN             fewer than two confirmed swing highs or lows
  developing        a new extreme made after the last confirmed swing that cannot be confirmed yet
"""
from __future__ import annotations

from collections.abc import Sequence
from dataclasses import dataclass
from datetime import datetime, timedelta, timezone
from decimal import Decimal

from bots.xau_screenshot.config import CHART_TZ, EMA_MIN_BARS, LEVEL_LOOKBACK_BARS, SWING_CONFIRM_BARS
from bots.xau_screenshot.market_data.candles import BAR, Candle, CandleSeries
from bots.xau_screenshot.market_data.ema_phases import ema_by_index, phase_timeline
from bots.xau_screenshot.market_data.structure import Swing, support_resistance, swing_highs, swing_lows

TIMEFRAMES = (("4H", 240), ("1H", 60))
ROLE = {"4H": "Major trend", "1H": "Intermediate trend", "15M": "Decision timeframe"}
BULLISH, BEARISH, TRANSITION, RANGE, UNKNOWN = "BULLISH", "BEARISH", "TRANSITION", "RANGE", "UNKNOWN"
HIGHER, LOWER, EQUAL = "higher", "lower", "equal"
PHASE_LABEL = {"E1": "EMA cross", "E2": "EMA retest", "E3": "EMA continuation"}
MIN_CANDLES = 2 * SWING_CONFIRM_BARS + 1


def bucket_open(t: datetime, minutes: int) -> datetime:
    """The UTC-aligned higher-timeframe candle a 15-minute candle belongs to (returned in chart time)."""
    u = t.astimezone(timezone.utc)
    since = u.hour * 60 + u.minute
    start = u.replace(hour=0, minute=0, second=0, microsecond=0) + timedelta(minutes=since - since % minutes)
    return start.astimezone(CHART_TZ)


@dataclass(frozen=True)
class Bars:
    label: str
    minutes: int
    candles: list[Candle]  # complete and contiguous, ending at the latest complete bucket (open times)
    in_progress: tuple[datetime, int] | None  # (open, fifteen-minute candles closed so far) of the forming bucket
    gap_before: datetime | None  # open of the first candle used when earlier history was cut at a gap
    source: int  # completed fifteen-minute candles read
    origin: str = "the engine's window"  # where those fifteen-minute candles came from

    def close_of(self, c: Candle) -> datetime:
        return c.opened_at + timedelta(minutes=self.minutes)


def aggregate(completed: Sequence[Candle], label: str, minutes: int, origin: str = "the engine's window") -> Bars:
    per = minutes // (BAR.seconds // 60)
    ordered = sorted(completed, key=lambda c: c.opened_at)
    groups: dict[datetime, list[Candle]] = {}
    for c in ordered:
        groups.setdefault(bucket_open(c.opened_at, minutes), []).append(c)
    complete: list[Candle] = []
    in_progress = None
    last = max(groups) if groups else None
    for start in sorted(groups):
        cs = groups[start]
        if len(cs) == per and all(c.opened_at == start + BAR * k for k, c in enumerate(cs)):
            complete.append(Candle(start, cs[0].open, max(c.high for c in cs), min(c.low for c in cs), cs[-1].close))
        elif start == last and cs[-1].closes_at == ordered[-1].closes_at and \
                all(c.opened_at == start + BAR * k for k, c in enumerate(cs)):
            in_progress = (start, len(cs))  # still forming: not a candle yet
    step = timedelta(minutes=minutes)
    run = complete[-1:]
    for c in reversed(complete[:-1]):
        if run[0].opened_at - c.opened_at != step:
            break
        run.insert(0, c)
    cut = run[0].opened_at if run and len(run) < len(complete) else None
    return Bars(label, minutes, run, in_progress, cut, len(completed), origin)


# --- structure-first classification ------------------------------------------------------------------------------------


def _compare(swings: Sequence[Swing]) -> str | None:
    if len(swings) < 2:
        return None
    a, b = swings[-2].price, swings[-1].price
    return HIGHER if b > a else LOWER if b < a else EQUAL


@dataclass(frozen=True)
class Classification:
    label: str
    tag: str  # the short badge beside the label
    structure: str  # one plain sentence about the confirmed swings
    developing: str  # what is forming but not confirmed ("" when nothing is)
    highs: str  # higher | lower | equal | None
    lows: str
    swing_high: Decimal | None  # the break levels: last confirmed swing high / low
    swing_low: Decimal | None
    short: str = ""  # the card's Structure row
    now: str = ""  # the card's Now row: what is developing (not confirmed)


def classify(candles: Sequence[Candle], highs: Sequence[Swing], lows: Sequence[Swing]) -> Classification:
    """Structure only — no EMA input. `highs` / `lows`: the confirmed swings of `candles`."""
    hc, lc = _compare(highs), _compare(lows)
    up = highs[-1].price if highs else None
    dn = lows[-1].price if lows else None
    if hc is None or lc is None:
        return Classification(UNKNOWN, "Not enough swings",
                              f"{len(highs)} confirmed swing high(s) and {len(lows)} swing low(s) — need two of each",
                              "", hc, lc, up, dn, f"{len(highs)} highs / {len(lows)} lows confirmed",
                              "Need 2 of each")
    last = candles[-1]
    pending_high = max((c.high for c in candles[highs[-1].index + 1:]), default=None)
    pending_low = min((c.low for c in candles[lows[-1].index + 1:]), default=None)
    notes = []
    if pending_high is not None and pending_high > up:
        notes.append(f"new high {pending_high} above {up} not yet confirmed")
    if pending_low is not None and pending_low < dn:
        notes.append(f"new low {pending_low} below {dn} not yet confirmed")
    forming = ("New high, unconfirmed" if notes and notes[0].startswith("new high") else
               "New low, unconfirmed" if notes else "Nothing developing")

    closed_up, closed_dn = last.close > up, last.close < dn
    if hc == HIGHER and lc == HIGHER:
        if closed_dn:
            return Classification(TRANSITION, "Break developing", "higher highs and higher lows (confirmed)",
                                  _join([f"close {last.close} below the higher low {dn}", *notes]), hc, lc, up, dn,
                                  "HH / HL confirmed", f"Closed below {dn}, unconfirmed")
        return Classification(BULLISH, "HH / HL confirmed", "higher highs and higher lows (confirmed)",
                              _join(notes), hc, lc, up, dn, "Higher highs, higher lows", forming)
    if hc == LOWER and lc == LOWER:
        if closed_up:
            return Classification(TRANSITION, "Break developing", "lower highs and lower lows (confirmed)",
                                  _join([f"close {last.close} above the lower high {up}", *notes]), hc, lc, up, dn,
                                  "LH / LL confirmed", f"Closed above {up}, unconfirmed")
        return Classification(BEARISH, "LH / LL confirmed", "lower highs and lower lows (confirmed)",
                              _join(notes), hc, lc, up, dn, "Lower highs, lower lows", forming)
    shape = ("narrowing: lower high, higher low" if (hc, lc) == (LOWER, HIGHER) else
             "widening: higher high, lower low" if (hc, lc) == (HIGHER, LOWER) else
             f"{hc} highs, {lc} lows")
    short = ("Lower high, higher low" if (hc, lc) == (LOWER, HIGHER) else
             "Higher high, lower low" if (hc, lc) == (HIGHER, LOWER) else f"{hc.title()} highs, {lc} lows")
    if closed_up or closed_dn:
        side, level = ("above the swing high", up) if closed_up else ("below the swing low", dn)
        return Classification(TRANSITION, "Mixed structure", f"mixed — {shape}",
                              _join([f"close {last.close} {side} {level}", *notes]), hc, lc, up, dn, short,
                              f"Closed {'above' if closed_up else 'below'} {level}, unconfirmed")
    return Classification(RANGE, "Mixed structure", f"mixed — {shape}",
                          _join([f"close inside {dn}–{up}", *notes]), hc, lc, up, dn, short, f"Inside {dn}–{up}")


def _join(parts: Sequence[str]) -> str:
    return "; ".join(p for p in parts if p)


EXPLANATION = {
    BULLISH: "Confirmed higher highs and higher lows; no close below the last higher low.",
    BEARISH: "Confirmed lower highs and lower lows; no close above the last lower high.",
    TRANSITION: "Structure is changing: a close went through a break level, not yet confirmed by a new swing.",
    RANGE: "Swing highs and lows disagree and the close is inside both break levels: no confirmed direction.",
    UNKNOWN: "Not enough confirmed swings to read structure — no direction is claimed.",
}


@dataclass(frozen=True)
class TimeframeContext:
    label: str
    minutes: int
    direction: str
    tag: str
    structure: str
    developing: str
    evidence: str
    ema: str  # supporting evidence only
    ema_agrees: bool | None
    phase: str
    levels: str
    last_closed: str
    freshness: str
    in_progress: str
    history: str
    explanation: str
    last_open: datetime | None = None
    last_close: datetime | None = None
    candles: int = 0
    close: Decimal | None = None
    swing_high: Decimal | None = None
    swing_low: Decimal | None = None
    short: str = ""  # card rows: Structure / Now / EMA5
    now: str = ""
    ema_short: str = ""

    @property
    def role(self) -> str:
        return ROLE.get(self.label, "")

    @property
    def summary(self) -> str:
        if self.last_close is None:
            return f"{self.tag} · {self.candles} completed candles"
        return f"{self.tag} · closed {self.last_close:%H:%M}"

    def lines(self) -> list[str]:
        return [f"{self.label} · {self.direction} ({self.tag}) — {self.explanation}",
                f"Structure: {self.structure}. Swings: {self.evidence}",
                *([f"Developing: {self.developing}"] if self.developing else []),
                f"EMA5 (supporting): {self.ema}", f"Phase: {self.phase}", f"Levels: {self.levels}",
                f"Last closed {self.last_closed} · {self.freshness}", self.in_progress, f"History: {self.history}"]


def _t(t: datetime, with_date: bool) -> str:
    return f"{t:%m-%d %H:%M}" if with_date else f"{t:%H:%M}"


def _ago(delta: timedelta) -> str:
    minutes = int(delta.total_seconds() // 60)
    return f"{minutes // 60}h {minutes % 60:02d}m" if minutes >= 60 else f"{minutes}m"


def _pair(swings: Sequence[Swing], candles: Sequence[Candle], word: str | None) -> str:
    a, b = swings[-2], swings[-1]
    return (f"{a.price} ({_t(candles[a.index].opened_at, True)}) → {b.price} "
            f"({_t(candles[b.index].opened_at, True)}) {word}")


def _forming(bars: Bars) -> str:
    if bars.in_progress is None:
        return "No candle forming: the last one has just closed."
    start = bars.in_progress[0]
    return (f"{bars.label} candle {_t(start, False)}–{_t(start + timedelta(minutes=bars.minutes), False)} forming "
            f"({bars.in_progress[1]} of {bars.minutes // 15} fifteen-minute candles closed) — not used")


def read(bars: Bars, as_of: datetime | None) -> TimeframeContext:
    label, n, candles = bars.label, len(bars.candles), bars.candles
    span = "" if not n else f" ({_t(candles[0].opened_at, True)} → {_t(candles[-1].opened_at, True)})"
    history = (f"{n} completed {label} candles{span} from {bars.source} fifteen-minute candles ({bars.origin})"
               + (f"; history before a gap not used (from {_t(bars.gap_before, True)})" if bars.gap_before else ""))
    if n < MIN_CANDLES:
        return TimeframeContext(label, bars.minutes, UNKNOWN, "Not enough candles",
                                f"only {n} completed {label} candles", "", "too few candles", "not available", None,
                                "not available", "not available", "none", "no completed candle", _forming(bars),
                                history, EXPLANATION[UNKNOWN], candles=n, short=f"Only {n} candles",
                                now="Need more history", ema_short="n/a")

    highs, lows = swing_highs(candles), swing_lows(candles)
    c = classify(candles, highs, lows)
    evidence = "; ".join((f"highs {_pair(highs, candles, c.highs)}" if c.highs else "fewer than 2 swing highs",
                          f"lows {_pair(lows, candles, c.lows)}" if c.lows else "fewer than 2 swing lows"))

    last = candles[-1]
    emas = ema_by_index(candles)
    if n >= EMA_MIN_BARS and emas[-1] is not None and emas[-2] is not None:
        side = "above" if last.close > emas[-1] else "below" if last.close < emas[-1] else "on"
        slope = "rising" if emas[-1] > emas[-2] else "falling" if emas[-1] < emas[-2] else "flat"
        wants = {BULLISH: "above", BEARISH: "below"}.get(c.label)
        agrees = None if wants is None or side == "on" else side == wants
        verdict = {True: "supports", False: "conflicts", None: "no direction to support"}[agrees]
        ema_text = f"price {side} EMA5 {emas[-1].quantize(Decimal('0.01'))}, {slope} — {verdict}"
        ema_short = f"Price {side} EMA5 ({ {True: 'supports', False: 'conflicts', None: 'neutral'}[agrees]})"
    else:
        agrees, ema_text = None, f"not available (needs {EMA_MIN_BARS} candles, has {n})"
        ema_short = f"n/a ({n} of {EMA_MIN_BARS} candles)"
    _, seq = phase_timeline(candles) if n >= EMA_MIN_BARS else ([], None)
    if seq is None:
        phase = "no EMA sequence yet"
    else:
        code, at = ("E3", seq.e3) if seq.e3 is not None else ("E2", seq.e2) if seq.e2 is not None else ("E1", seq.e1)
        phase = (f"{seq.direction.value.lower()} {PHASE_LABEL[code]} ({_t(candles[at].opened_at, True)}, "
                 f"{n - 1 - at} candles ago)")

    support, resistance = support_resistance(candles, highs, lows)
    levels = " · ".join((f"support {support}" if support is not None else "no swing low below the close",
                         f"resistance {resistance}" if resistance is not None else "no swing high above the close"))
    close = bars.close_of(last)
    fresh = "analysis time unknown" if as_of is None else f"closed {_ago(as_of - close)} before this analysis"
    return TimeframeContext(label, bars.minutes, c.label, c.tag, c.structure, c.developing, evidence, ema_text, agrees,
                            phase, levels, f"{_t(last.opened_at, True)}–{_t(close, False)}", fresh, _forming(bars),
                            history, EXPLANATION[c.label], last.opened_at, close, n, last.close, c.swing_high,
                            c.swing_low, c.short, c.now, ema_short)


# --- how the timeframes relate (descriptive; prices and closes only) --------------------------------------------------


@dataclass(frozen=True)
class Relationship:
    rows: tuple[tuple[str, str, str], ...]  # (timeframe, badge, short note)
    summary: str


def relate(h4: TimeframeContext | None, h1: TimeframeContext | None, decision: str = "", m15: str = "") -> Relationship:
    """`decision` / `m15`: the 15M engine's BUY/SELL/WAIT and its structure direction (BULLISH / BEARISH / "")."""
    def major(c):
        return {BULLISH: "Up", BEARISH: "Down", TRANSITION: "Changing", RANGE: "Range", UNKNOWN: "Unclear"}[c.direction]

    if h4 is None or h1 is None:
        return Relationship((), "Higher-timeframe context not available yet.")
    four = {BULLISH: "Major structure up", BEARISH: "Major structure down", TRANSITION: "Major structure changing",
            RANGE: "Major structure ranging", UNKNOWN: "Not readable yet"}[h4.direction]
    if h4.direction in (BULLISH, BEARISH) and h1.direction not in (UNKNOWN,):
        up = h4.direction == BULLISH
        if h1.direction == h4.direction:
            one, text = "With 4H", f"1H moves with the 4H {major(h4).lower()} structure."
        else:
            level = h4.swing_low if up else h4.swing_high
            held = h1.close is not None and level is not None and (h1.close > level if up else h1.close < level)
            word = "higher low" if up else "lower high"
            if held:
                one = "Pullback"
                text = (f"1H is {h1.direction.lower()} inside the 4H {major(h4).lower()} structure (countertrend); "
                        f"4H holds while closes stay {'above' if up else 'below'} its {word} {level}.")
            else:
                one = "Break developing"
                text = f"1H closed {'below' if up else 'above'} the 4H {word} {level}: a 4H break is developing."
    elif h4.direction == RANGE and h1.direction != UNKNOWN:
        one = "Inside 4H range"
        text = f"1H is {h1.direction.lower()} inside the 4H range {h4.swing_low}–{h4.swing_high}."
    elif h4.direction == TRANSITION and h1.direction != UNKNOWN:
        one = {RANGE: "Ranging", TRANSITION: "Changing too"}.get(h1.direction, "Trending")
        text = f"4H structure is changing; 1H is {h1.direction.lower()}. Neither is a confirmed direction."
    else:
        one = "Unclear"
        text = ("4H structure is not readable yet; no relation is claimed." if h4.direction == UNKNOWN else
                "1H structure is not readable yet; no relation is claimed.")
    if m15 and h4.direction in (BULLISH, BEARISH):
        fifteen = "With 4H" if m15 == h4.direction else "Against 4H"
    else:
        fifteen = "No 4H direction" if m15 else "No 15M direction"
    rows = (("4H", h4.direction.title(), four), ("1H", h1.direction.title(), one), ("15M", decision.title(), fifteen))
    return Relationship(rows, text)


# --- entry points ------------------------------------------------------------------------------------------------------


def context_from(completed: Sequence[Candle], as_of: datetime | None,
                 origin: str = "the engine's window") -> tuple[TimeframeContext, ...]:
    if not completed:
        return ()
    return tuple(read(aggregate(completed, label, minutes, origin), as_of) for label, minutes in TIMEFRAMES)


def build_htf_context(series: CandleSeries | None, as_of: datetime | None) -> tuple[TimeframeContext, ...]:
    """From the candles the engine evaluated (immediate, offline; about 3 days, too short for a full 4H read)."""
    return context_from(series.completed, as_of) if series is not None else ()


# --- the deeper read-only history (live app only; tests and offline renders never fetch) ----------------------------

HTF_HISTORY_BARS = 16 * LEVEL_LOOKBACK_BARS  # 1,536 fifteen-minute candles = 16 days = 96 four-hour candles
REACH = timedelta(days=2)  # a request made for a past candle reaches this far past it (never past now)
DEEP_ORIGIN = "16-day read-only CoinDCX history"


class HtfSource:
    """Validated fifteen-minute history (the coach's own `fetch_history`) deep enough for 4H, cut at the shown
    candle's close so a replay never sees a later candle. One request is reused while it covers the cut."""

    def __init__(self, fetch=None, clock=None) -> None:
        import threading

        from bots.xau_screenshot.coach.inspector import fetch_history

        self._fetch = fetch or (lambda now, bars: fetch_history(now=now, bars=bars))
        self._clock = clock or (lambda: datetime.now(CHART_TZ))
        self._history = None
        self._lock = threading.Lock()

    def candles_until(self, cut: datetime) -> list[Candle]:
        with self._lock:
            h = self._history
            start = cut - BAR * HTF_HISTORY_BARS
            if h is None or h.fetched_at < cut or not h.completed or h.completed[0].opened_at > start:
                now = min(self._clock(), cut + REACH)
                h = self._history = self._fetch(now, HTF_HISTORY_BARS + int((now - cut) / BAR) + 1)
        return [c for c in h.completed if c.closes_at <= cut and c.opened_at >= start and c.opened_at not in h.bad]

    def context(self, cut: datetime, as_of: datetime | None) -> tuple[TimeframeContext, ...]:
        return context_from(self.candles_until(cut), as_of, origin=DEEP_ORIGIN)


ARROW = {BULLISH: "▲", BEARISH: "▼", TRANSITION: "◆", RANGE: "↔", UNKNOWN: "?"}
COLOUR = {BULLISH: "#1b8a3a", BEARISH: "#d64545", TRANSITION: "#e0a100", RANGE: "#6b7a8a", UNKNOWN: "#8a949c"}
TINT = {BULLISH: "#eaf7ee", BEARISH: "#fdeeee", TRANSITION: "#fff6e0", RANGE: "#f1f4f7", UNKNOWN: "#f4f5f6"}
