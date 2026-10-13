"""Early Watch: possible turns the six rules cannot see yet. Read-only, display and log only.

Nothing here is an input to the six-rule engine; BUY/SELL/WAIT never depends on it. These are exploratory
definitions (DEFINITION), fixed before any outcome was measured, so every logged alert can be graded later. All
facts come from completed 15-minute candles and the engine's own swing functions; no later candle is read.

  structure break  the engine's confirmed structure is LH/LL but a completed close is above the last confirmed swing
                   high (bullish), or HH/HL with a close below the last confirmed swing low (bearish). The engine
                   keeps the old structure until a new swing confirms, which a one-way move never gives it.
  sweep & reclaim  the completed candle is the first to trade below the last confirmed swing low and closes back above
                   it (bullish), or the mirror at the last confirmed swing high (bearish).
  fading push      on a sweep: how far the new extreme went past the swept swing, against the previous push between
                   the last two confirmed swings. Shown when the new extension is under half of the previous push.
  higher timeframe on a sweep: the swept extreme is within HTF_NEAR of a confirmed 1H or 4H swing (UTC buckets).
"""
from __future__ import annotations

import json
from collections.abc import Sequence
from dataclasses import asdict, dataclass
from decimal import Decimal
from pathlib import Path

from bots.xau_screenshot.coach.htf_context import TIMEFRAMES, aggregate
from bots.xau_screenshot.config import REPO_ROOT
from bots.xau_screenshot.market_data.candles import Candle
from bots.xau_screenshot.market_data.structure import Swing, market_structure, swing_highs, swing_lows
from bots.xau_screenshot.models import StructureState
from bots.xau_screenshot.sessions import KILL_ZONE, at, load_display, trading_day

DEFINITION = "ew-0.1"
HTF_NEAR = Decimal("5.00")
FADING_RATIO = Decimal("0.5")
BREAK_LOOKBACK = 24  # candles searched back for when the current structure break started
LOG_NAME = "early_watch.jsonl"
LOG_PATH = REPO_ROOT / "storage" / "bot-coach" / LOG_NAME

BULLISH, BEARISH = "BULLISH", "BEARISH"
STRUCTURE_BREAK, SWEEP_RECLAIM = "structure_break", "sweep_reclaim"


@dataclass(frozen=True)
class EarlyAlert:
    kind: str
    side: str
    level: Decimal  # the broken / swept confirmed swing
    text: str
    candles: int = 1  # structure break: completed candles in a row the engine has missed it
    extension: Decimal | None = None  # sweep: points beyond the swept swing
    previous_push: Decimal | None = None  # sweep: points between the last two confirmed swings on that side
    fading: bool = False
    htf: str = ""  # sweep: "4H swing low 4160.39" when it happened at a higher-timeframe swing


def _p(v: Decimal) -> str:
    return str(v.quantize(Decimal("0.01")))


def _broken(window: Sequence[Candle]) -> tuple[str, Decimal] | None:
    highs, lows = swing_highs(list(window)), swing_lows(list(window))
    st = market_structure(list(window), highs, lows)
    close = window[-1].close
    if st.state is StructureState.LH_LL and st.recent_swing_high is not None and close > st.recent_swing_high:
        return BULLISH, st.recent_swing_high
    if st.state is StructureState.HH_HL and st.recent_swing_low is not None and close < st.recent_swing_low:
        return BEARISH, st.recent_swing_low
    return None


def structure_break(completed: Sequence[Candle]) -> EarlyAlert | None:
    now = _broken(completed)
    if now is None:
        return None
    side, level = now
    run = 1
    while run < BREAK_LOOKBACK and len(completed) - run > 1 and _broken(completed[: len(completed) - run]) == now:
        run += 1
    word, old = ("above the last lower high", "LH/LL") if side == BULLISH else ("below the last higher low", "HH/HL")
    since = "this candle" if run == 1 else f"{run} candles in a row"
    return EarlyAlert(STRUCTURE_BREAK, side, level,
                      f"Structure break {side.lower()}: close {_p(completed[-1].close)} is {word} {_p(level)} "
                      f"({since}); the engine still reads {old} until a new swing confirms.", candles=run)


def _htf_levels(completed: Sequence[Candle], low: bool) -> list[tuple[str, Decimal]]:
    out = []
    for label, minutes in TIMEFRAMES:
        bars = aggregate(completed, label, minutes).candles
        for s in (swing_lows(bars) if low else swing_highs(bars)):
            out.append((label, s.price))
    return out


def _first_take(completed: Sequence[Candle], swing: Swing, low: bool) -> bool:
    between = completed[swing.index + 1 : -1]
    return all((c.low >= swing.price) if low else (c.high <= swing.price) for c in between)


def sweep_reclaim(completed: Sequence[Candle]) -> EarlyAlert | None:
    if len(completed) < 3:
        return None
    last = completed[-1]
    for low in (True, False):
        swings = swing_lows(list(completed)) if low else swing_highs(list(completed))
        if not swings:
            continue
        s = swings[-1]
        took = last.low < s.price if low else last.high > s.price
        reclaimed = last.close > s.price if low else last.close < s.price
        if not (took and reclaimed and _first_take(completed, s, low)):
            continue
        extreme = last.low if low else last.high
        extension = abs(s.price - extreme)
        previous = abs(swings[-2].price - s.price) if len(swings) >= 2 else None
        fading = previous is not None and previous > 0 and extension < previous * FADING_RATIO
        near = [(lab, lvl) for lab, lvl in _htf_levels(completed, low) if abs(lvl - extreme) <= HTF_NEAR]
        htf = ""
        if near:
            lab, lvl = min(near, key=lambda x: (x[0] != "4H", abs(x[1] - extreme)))
            htf = f"{lab} swing {'low' if low else 'high'} {_p(lvl)}"
        side = BULLISH if low else BEARISH
        noun = "low" if low else "high"
        parts = [f"Sweep & reclaim {side.lower()}: traded {_p(extension)} {'below' if low else 'above'} the swing "
                 f"{noun} {_p(s.price)} and closed back {'above' if low else 'below'} it at {_p(last.close)}."]
        if fading:
            parts.append(f"Push fading: {_p(extension)} past the swing vs {_p(previous)} on the push before.")
        if htf:
            parts.append(f"At the {htf}.")
        return EarlyAlert(SWEEP_RECLAIM, side, s.price, " ".join(parts), extension=extension,
                          previous_push=previous, fading=fading, htf=htf)
    return None


def early_watch(completed: Sequence[Candle]) -> tuple[EarlyAlert, ...]:
    """Alerts for the last completed candle of `completed` (the engine's window)."""
    if not completed:
        return ()
    return tuple(a for a in (sweep_reclaim(completed), structure_break(completed)) if a is not None)


def lines(alerts: Sequence[EarlyAlert]) -> tuple[str, ...]:
    return tuple(a.text for a in alerts)


def tag(alerts: Sequence[EarlyAlert]) -> str:
    """One short line for the decision band: arrow, what, where."""
    out = []
    for a in alerts:
        arrow = "▲" if a.side == BULLISH else "▼"
        if a.kind == SWEEP_RECLAIM:
            out.append(f"{arrow} sweep & reclaim {_p(a.level)}" + (f" at {a.htf.split(' swing')[0]}" if a.htf else ""))
        else:
            out.append(f"{arrow} structure break {_p(a.level)} · {a.candles} candle{'s' if a.candles > 1 else ''}")
    return "  ·  ".join(out)


def log_alerts(candle: Candle, alerts: Sequence[EarlyAlert], signal: str, failing: Sequence[int],
               path: Path = LOG_PATH) -> None:
    """One line per coached candle that has alerts; append only."""
    if not alerts:
        return
    path.parent.mkdir(parents=True, exist_ok=True)
    found = at(candle.opened_at, load_display().windows)
    row = {"candle": candle.opened_at.isoformat(), "definition": DEFINITION, "close": str(candle.close),
           "trading_day": trading_day(candle.opened_at).isoformat(),
           "sessions": [o.window.name for o in found if o.window.kind != KILL_ZONE],
           "kill_zone": next((o.window.name for o in found if o.window.kind == KILL_ZONE), None),
           "signal": signal, "failing_rules": list(failing),
           "alerts": [{k: (str(v) if isinstance(v, Decimal) else v) for k, v in asdict(a).items()} for a in alerts]}
    with path.open("a", encoding="utf-8") as f:
        f.write(json.dumps(row) + "\n")
