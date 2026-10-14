"""Structure state over a session series (lq-0.1 §1.3 transitions, lq-0.2 §1.3 history rules).

The state at the history start (or after a reset) is not known: it is tracked as the SET of states compatible with
any earlier history, starting from all five. Each break maps every member through the §1.3 table; the state is
*known* once the set has one member (in practice: two consecutive breaks in the same direction). References are
only swings confirmed inside the current run; until one exists on a side, no break on that side can be detected.
An invalid entry resets everything (set = all, references cleared). Every event is stamped with the close of the
bar that produced it; nothing reads a later bar.
"""
from __future__ import annotations

import bisect
from dataclasses import dataclass, field
from datetime import datetime

from bots.tradegenome_sentinel.data.session_series import SessionSeries
from bots.tradegenome_sentinel.state.swings import HIGH, Swing, swings

UNKNOWN, BULLISH, BEARISH, TRANSITION_UP, TRANSITION_DOWN = ("UNKNOWN", "BULLISH", "BEARISH", "TRANSITION_UP",
                                                             "TRANSITION_DOWN")
ALL = frozenset({UNKNOWN, BULLISH, BEARISH, TRANSITION_UP, TRANSITION_DOWN})
UP_BREAK = {UNKNOWN: BULLISH, BULLISH: BULLISH, BEARISH: TRANSITION_UP, TRANSITION_UP: BULLISH,
            TRANSITION_DOWN: BULLISH}
DOWN_BREAK = {UNKNOWN: BEARISH, BULLISH: TRANSITION_DOWN, BEARISH: BEARISH, TRANSITION_UP: BEARISH,
              TRANSITION_DOWN: BEARISH}
UP, DOWN, RESET, AMBIGUOUS = "up", "down", "reset", "ambiguous"


@dataclass(frozen=True)
class Event:
    at: datetime  # close of the bar that produced it
    kind: str  # up | down | reset | ambiguous (closed beyond both references)
    states: frozenset
    ref: datetime | None = None  # up / down: open time of the swing whose reference price was broken


@dataclass
class Timeline:
    events: list[Event] = field(default_factory=list)
    _times: list | None = field(default=None, repr=False, compare=False)

    def states_at(self, t: datetime) -> frozenset:
        i = bisect.bisect_right([e.at for e in self.events] if self._times is None else self._times, t)
        return self.events[i - 1].states if i else ALL

    def freeze(self) -> Timeline:
        """Index the event times for fast lookups (call once the timeline is complete)."""
        self._times = [e.at for e in self.events]
        return self

    def known_at(self, t: datetime) -> str | None:
        s = self.states_at(t)
        return next(iter(s)) if len(s) == 1 else None

    def first_known(self) -> datetime | None:
        return next((e.at for e in self.events if len(e.states) == 1), None)


def structure(series: SessionSeries, swing_list: list[Swing] | None = None) -> Timeline:
    swing_list = swings(series) if swing_list is None else swing_list
    pending = sorted(swing_list, key=lambda s: s.confirmed_at)
    timeline = Timeline()
    states = ALL
    high = low = None  # current references (price), from swings confirmed in the current run
    high_at = low_at = None  # their pivot entries' open times
    run_start = None
    j = 0
    for e in series.entries:
        if not e.valid:
            states, high, low, run_start = ALL, None, None, None
            timeline.events.append(Event(e.closes_at, RESET, states))
            while j < len(pending) and pending[j].confirmed_at <= e.closes_at:
                j += 1
            continue
        if run_start is None:
            run_start = e.opened_at
        close = e.bar.close
        up = high is not None and close > high
        down = low is not None and close < low
        if up and down:
            states, high, low = ALL, None, None
            timeline.events.append(Event(e.closes_at, AMBIGUOUS, states))
        elif up:
            states, high = frozenset(UP_BREAK[s] for s in states), None
            timeline.events.append(Event(e.closes_at, UP, states, high_at))
        elif down:
            states, low = frozenset(DOWN_BREAK[s] for s in states), None
            timeline.events.append(Event(e.closes_at, DOWN, states, low_at))
        while j < len(pending) and pending[j].confirmed_at <= e.closes_at:  # confirmed at this close: next bar on
            s = pending[j]
            if s.opened_at >= run_start:
                if s.kind == HIGH:
                    high, high_at = s.price, s.opened_at
                else:
                    low, low_at = s.price, s.opened_at
            j += 1
    return timeline.freeze()
