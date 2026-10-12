"""History mode for the cockpit: step through past candles (◀ / ▶ / go to a close time) and show each one in the
cockpit itself, exactly as the coach would have seen it at that close. Read-only; reuses the Stage 1 replay.
"""
from __future__ import annotations

from collections.abc import Callable
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

from bots.xau_screenshot.backtest.history import _http_get
from bots.xau_screenshot.backtest.replay import WINDOW
from bots.xau_screenshot.coach.inspector import HISTORY_BARS, LIVE_LOG, History, Inspection, fetch_history, inspect
from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.market_data.candles import BAR, Candle
from bots.xau_screenshot.rulebook.store import Version

LOOKAHEAD = timedelta(days=2)  # the history request reaches this far past the target (never past now)
CLOSE_FORMATS = ("%Y-%m-%d %H:%M", "%d-%m-%Y %H:%M", "%Y/%m/%d %H:%M", "%d/%m/%Y %H:%M")


def parse_close(text: str, now: datetime) -> datetime:
    """A candle close time typed by the trader (chart time). 'HH:MM' means today. Rounded down to a 15m close."""
    text = text.strip()
    when = None
    for fmt in CLOSE_FORMATS:
        try:
            when = datetime.strptime(text, fmt)
            break
        except ValueError:
            continue
    if when is None:
        try:
            t = datetime.strptime(text, "%H:%M")
        except ValueError:
            raise ValueError("Use YYYY-MM-DD HH:MM (the candle's close time, chart time)") from None
        when = now.astimezone(CHART_TZ).replace(hour=t.hour, minute=t.minute, tzinfo=None)
    when = when.replace(tzinfo=CHART_TZ, second=0, microsecond=0)
    return when.replace(minute=when.minute - when.minute % 15)


class HistorySession:
    def __init__(self, fetch: Callable[[datetime, int], History] | None = None,
                 clock: Callable[[], datetime] | None = None, get: Callable = _http_get,
                 log_path: Path = LIVE_LOG) -> None:
        self._fetch = fetch or (lambda now, bars: fetch_history(now=now, get=get, bars=bars))
        self._clock = clock or (lambda: datetime.now(CHART_TZ))
        self.get, self.log_path = get, log_path
        self.history: History | None = None

    def use(self, history: History) -> None:
        """Adopt an already-fetched history (e.g. today's timeline) when it covers what is asked for."""
        self.history = history

    def covers(self, opened_at: datetime) -> bool:
        h = self.history
        if h is None:
            return False
        index = {c.opened_at: i for i, c in enumerate(h.completed)}
        i = index.get(opened_at)
        if i is None or i < WINDOW - 1:
            return False
        return i + 1 < len(h.completed) or (h.forming is not None and h.forming.opened_at == opened_at + BAR)

    def inspect_at(self, opened_at: datetime, version: Version | None = None) -> Inspection:
        """`version`: the rulebook version to reconstruct and simulate with (None = the active version)."""
        if not self.covers(opened_at):
            now = min(self._clock(), opened_at + BAR + LOOKAHEAD)
            self.history = self._fetch(now, HISTORY_BARS + int(LOOKAHEAD / BAR))
        candle = next((c for c in self.history.completed if c.opened_at == opened_at),
                      Candle(opened_at, Decimal(0), Decimal(0), Decimal(0), Decimal(0)))
        return inspect(candle, self.history, self.get, self.log_path, version)
