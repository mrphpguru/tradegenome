"""Our event catalogue (62_NEWS_RISK.md §4): Forex Factory titles → one event type, with OUR tier per market.

Forex Factory's own impact rating is for forex traders (it rates the EIA reports Low), so it is stored, never used.
Tier 1 = always warned, tier 2 = off by default, 0 / missing = never alerted.
"""
from __future__ import annotations

import re
from dataclasses import dataclass, field
from datetime import datetime
from zoneinfo import ZoneInfo

CATALOG_VERSION = "1.0"
NY = ZoneInfo("America/New_York")
IST = ZoneInfo("Asia/Kolkata")
MARKETS = ("xau", "xag", "natgas", "cl")


@dataclass(frozen=True)
class EventType:
    key: str
    name: str
    patterns: tuple[str, ...]
    tiers: dict = field(default_factory=dict)  # market → 1 | 2
    period: str = "month"  # identity: one per NY month, or one per ISO week ("week")
    country: str = "USD"

    def matches(self, title: str) -> bool:
        return any(re.fullmatch(p, title.strip(), re.I) for p in self.patterns)


METALS1 = {"xau": 1, "xag": 1}
TYPES = (
    EventType("us_jobs", "US jobs report", (r"Non-Farm Employment Change", r"Unemployment Rate", r"Average Hourly Earnings m/m"),
              {**METALS1, "cl": 2}),
    EventType("us_cpi", "US CPI (inflation)", (r"(Core )?CPI (m/m|y/y)",), {**METALS1, "cl": 2}),
    EventType("fomc_decision", "Fed rate decision", (r"Federal Funds Rate", r"FOMC Statement"), {**METALS1, "cl": 2}),
    EventType("fomc_presser", "Fed press conference", (r"FOMC Press Conference",), dict(METALS1)),
    EventType("us_ppi", "US PPI", (r"(Core )?PPI (m/m|y/y)",), {"xau": 2, "xag": 2}),
    EventType("us_pce", "US PCE prices", (r"(Core )?PCE Price Index (m/m|y/y)",), {"xau": 2, "xag": 2}),
    EventType("us_gdp", "US GDP", (r"(Advance |Prelim |Final )?GDP q/q",), {"xau": 2, "xag": 2}),
    EventType("us_retail", "US retail sales", (r"(Core )?Retail Sales m/m",), {"xau": 2, "xag": 2}),
    EventType("us_claims", "US jobless claims", (r"Unemployment Claims",), {"xau": 2, "xag": 2}, "week"),
    EventType("us_ism_mfg", "ISM manufacturing", (r"ISM Manufacturing PMI",), {"xau": 2, "xag": 2}),
    EventType("us_ism_svc", "ISM services", (r"ISM Services PMI",), {"xau": 2, "xag": 2}),
    EventType("eia_gas", "EIA natural gas storage", (r"Natural Gas Storage",), {"natgas": 1}, "week"),
    EventType("eia_oil", "EIA oil stocks", (r"Crude Oil Inventories",), {"cl": 1}, "week"),
)
BY_KEY = {t.key: t for t in TYPES}
REOPEN = EventType("session_reopen", "Daily reopen (CME break 17:00-18:00 New York)", (), {m: 1 for m in MARKETS}, "day")
BY_KEY[REOPEN.key] = REOPEN


def classify(title: str, country: str) -> EventType | None:
    for t in TYPES:
        if t.country == country and t.matches(title):
            return t
    return None


def event_key(t: EventType, utc_ms: int) -> str:
    """Identity = type + reference period, never the time, so a moved release stays the same event."""
    d = datetime.fromtimestamp(utc_ms / 1000, NY)
    if t.period == "week":
        y, w, _ = d.isocalendar()
        return f"{t.key}:{y}-W{w:02d}"
    if t.period == "day":
        return f"{t.key}:{d:%Y-%m-%d}"
    return f"{t.key}:{d:%Y-%m}"


def tier(type_key: str, market: str, enabled_tier2: frozenset = frozenset()) -> int:
    """The tier that alerts: 1, or 2 only when switched on for that market; else 0."""
    t = BY_KEY.get(type_key)
    v = (t.tiers.get(market, 0) if t else 0)
    return v if v == 1 or (v == 2 and market in enabled_tier2) else 0


def ist(ms: int, fmt: str = "%H:%M") -> str:
    return datetime.fromtimestamp(ms / 1000, IST).strftime(fmt)


def ny(ms: int, fmt: str = "%H:%M") -> str:
    return datetime.fromtimestamp(ms / 1000, NY).strftime(fmt)
