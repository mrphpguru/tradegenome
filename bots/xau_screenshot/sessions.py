"""Trading day, market sessions and ICT Kill Zones. Display and labelling only: never an input to the six rules.

Trading day: starts at 00:00 UTC = 05:30 IST (CoinDCX's own daily candle open and the 4H bucket boundary), so
"today" never moves with daylight saving and always holds 96 fifteen-minute candles.

Every session and Kill Zone is defined in its own city's local time (Tokyo / London / New York) and converted with
the time-zone database, so daylight-saving changes move the IST times automatically (London and New York change on
different dates). Which session hours are shown is a chart display setting (`DisplaySettings`), stored beside the
rulebook in `display.json` but never part of a rule version or its hash.
"""
from __future__ import annotations

import json
import os
from collections.abc import Iterable
from dataclasses import asdict, dataclass
from datetime import date, datetime, time, timedelta, timezone
from pathlib import Path
from zoneinfo import ZoneInfo

from bots.xau_screenshot.config import CHART_TZ

TRADING_DAY_START_UTC = time(0, 0)  # = 05:30 IST

TOKYO, LONDON, NEW_YORK = ZoneInfo("Asia/Tokyo"), ZoneInfo("Europe/London"), ZoneInfo("America/New_York")
SESSION, KILL_ZONE = "session", "kill_zone"


@dataclass(frozen=True)
class Window:
    name: str
    short: str  # label on a narrow chart
    kind: str  # session | kill_zone
    tz: ZoneInfo
    start: time
    end: time  # may be earlier than start: the window crosses local midnight


SESSION_PRESETS: dict[str, tuple[str, tuple[Window, ...]]] = {
    "forex": ("Standard forex hours", (
        Window("Asia (Tokyo)", "ASIA", SESSION, TOKYO, time(9), time(18)),
        Window("London", "LONDON", SESSION, LONDON, time(8), time(17)),
        Window("New York", "NEW YORK", SESSION, NEW_YORK, time(8), time(17)),
    )),
    "ict": ("ICT session ranges", (
        Window("Asia (Tokyo)", "ASIA", SESSION, NEW_YORK, time(20), time(0)),
        Window("London", "LONDON", SESSION, NEW_YORK, time(2), time(5)),
        Window("New York", "NEW YORK", SESSION, NEW_YORK, time(7), time(10)),
    )),
}
KILL_ZONES: tuple[Window, ...] = (
    Window("Asian Kill Zone", "Asia KZ", KILL_ZONE, NEW_YORK, time(20), time(22)),
    Window("London Open Kill Zone", "LO KZ", KILL_ZONE, NEW_YORK, time(2), time(5)),
    Window("New York Open Kill Zone", "NYO KZ", KILL_ZONE, NEW_YORK, time(7), time(10)),
    Window("London Close Kill Zone", "LC KZ", KILL_ZONE, NEW_YORK, time(10), time(12)),
)


def trading_day_start(t: datetime) -> datetime:
    """Start (in chart time) of the trading day that holds `t`."""
    u = t.astimezone(timezone.utc)
    start = datetime.combine(u.date(), TRADING_DAY_START_UTC, timezone.utc)
    if u < start:
        start -= timedelta(days=1)
    return start.astimezone(CHART_TZ)


def trading_day(t: datetime) -> date:
    """The date that names the trading day holding `t` (its 05:30 IST start date)."""
    return trading_day_start(t).date()


@dataclass(frozen=True)
class Occurrence:
    window: Window
    start: datetime  # chart time
    end: datetime

    def label(self) -> str:
        return f"{self.window.name} ({self.start:%H:%M}–{self.end:%H:%M} IST)"


def occurrences(windows: Iterable[Window], start: datetime, end: datetime) -> list[Occurrence]:
    """Every occurrence of `windows` overlapping [start, end), in chart time, ordered by start."""
    out = []
    for w in windows:
        first = start.astimezone(w.tz).date() - timedelta(days=1)
        last = end.astimezone(w.tz).date() + timedelta(days=1)
        d = first
        while d <= last:
            s = datetime.combine(d, w.start, w.tz)
            e = datetime.combine(d + timedelta(days=1) if w.end <= w.start else d, w.end, w.tz)
            if s < end and e > start:
                out.append(Occurrence(w, s.astimezone(CHART_TZ), e.astimezone(CHART_TZ)))
            d += timedelta(days=1)
    return sorted(out, key=lambda o: (o.start, o.window.kind))


def at(t: datetime, windows: Iterable[Window]) -> list[Occurrence]:
    """The occurrences that contain the instant `t`."""
    return [o for o in occurrences(windows, t, t + timedelta(seconds=1)) if o.start <= t < o.end]


# --- chart display settings (not a rule; outside every rule version and hash) ------------------------------------------


@dataclass(frozen=True)
class DisplaySettings:
    session_hours: str = "forex"  # a SESSION_PRESETS key
    show_sessions: bool = True
    show_kill_zones: bool = True

    @property
    def sessions(self) -> tuple[Window, ...]:
        return SESSION_PRESETS[self.session_hours][1] if self.show_sessions else ()

    @property
    def kill_zones(self) -> tuple[Window, ...]:
        return KILL_ZONES if self.show_kill_zones else ()

    @property
    def windows(self) -> tuple[Window, ...]:
        return SESSION_PRESETS[self.session_hours][1] + KILL_ZONES


def _path(root: Path | None) -> Path:
    from bots.xau_screenshot.rulebook import store  # resolved at call time, so tests can redirect it

    return Path(root or store.RULES_DIR) / "display.json"


def load_display(root: Path | None = None) -> DisplaySettings:
    """The saved chart display settings; the defaults when the file is missing or unusable."""
    try:
        doc = json.loads(_path(root).read_text(encoding="utf-8"))
        s = DisplaySettings(str(doc["session_hours"]), bool(doc["show_sessions"]), bool(doc["show_kill_zones"]))
        return s if s.session_hours in SESSION_PRESETS else DisplaySettings()
    except (OSError, ValueError, KeyError, TypeError):
        return DisplaySettings()


def save_display(settings: DisplaySettings, root: Path | None = None) -> Path:
    if settings.session_hours not in SESSION_PRESETS:
        raise ValueError(f"unknown session hours: {settings.session_hours}")
    path = _path(root)
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(".tmp")
    tmp.write_text(json.dumps({"format": 1, **asdict(settings)}, indent=1), encoding="utf-8")
    os.replace(tmp, path)
    return path


def describe(t: datetime, settings: DisplaySettings | None = None) -> str:
    """'Session: London + New York · New York Open Kill Zone (16:30–19:30 IST) · trading day 13 Oct'."""
    settings = settings or load_display()
    found = at(t, settings.windows)
    sessions = [o.window.name for o in found if o.window.kind == SESSION]
    zones = [o.label() for o in found if o.window.kind == KILL_ZONE]
    parts = [f"Session: {' + '.join(sessions) if sessions else 'between sessions'}"]
    if zones:
        parts.append(zones[0])
    parts.append(f"trading day {trading_day(t):%d %b}")
    return " · ".join(parts)
