"""Entry / exit timeframe selector (24_EXECUTION_REFINEMENT_DESIGN.md §E; owner decision D-3).

Configuration and validation only. A selection chooses which timeframes' confirmed struct-0.1 events the viewer SHOWS as
entry and exit refinement evidence. It never changes regime, structure, events, stored records or replay results, it
never chooses a timeframe from market data, and it places no orders. The style defaults are configurable starting
points, not claims of profitability. The primary market-context alignment stays 4H + 1H + 15M.
"""
from __future__ import annotations

from dataclasses import dataclass, field

ENTRY_TFS = ("1M", "3M", "5M", "15M")  # 15M added 2026-10-24 (owner: natural gas is traded on 15M entries; D-3a)
EXIT_TFS = ("1M", "3M", "5M", "15M")
STYLES = ("scalping", "intraday", "swing")
DEFAULTS = {"scalping": ("1M", "1M"), "intraday": ("3M", "5M"), "swing": ("5M", "15M")}  # (entry, exit), D-3
DEFAULT_STYLE = "intraday"
CONFIRMATIONS = ("BOS", "CHoCH", "MSS")
DEFAULT_CONFIRMATIONS = ("MSS", "BOS")
PRIMARY_ALIGNMENT = ("4H", "1H", "15M")
MINUTES = {"1M": 1, "3M": 3, "5M": 5, "15M": 15}
# Which structure-event version the chart markers and evidence lists show (39_STRUCT_0_2_CHOCH_SPEC.md). struct-0.2
# is proposed, not accepted: struct-0.1 stays the default until a formal owner acceptance (O-6).
STRUCT_VERSIONS = ("struct-0.1", "struct-0.2")
DEFAULT_STRUCT = "struct-0.1"
NOTE = "Configurable starting defaults, not claims of profitability. Display only: no orders, no automatic execution."


@dataclass(frozen=True)
class Selection:
    entry: str
    exit: str
    style: str
    confirmations: tuple[str, ...] = DEFAULT_CONFIRMATIONS
    warnings: tuple[str, ...] = field(default=(), init=False)

    def __post_init__(self) -> None:
        if self.style not in STYLES:
            raise ValueError(f"unknown style {self.style!r}; one of {STYLES}")
        if self.entry not in ENTRY_TFS:
            raise ValueError(f"entry timeframe {self.entry!r} not allowed; one of {ENTRY_TFS}")
        if self.exit not in EXIT_TFS:
            raise ValueError(f"exit timeframe {self.exit!r} not allowed; one of {EXIT_TFS}")
        bad = [c for c in self.confirmations if c not in CONFIRMATIONS]
        if bad or not self.confirmations:
            raise ValueError(f"confirmations must be a non-empty subset of {CONFIRMATIONS}")
        notes = ("exit timeframe finer than entry timeframe",) if MINUTES[self.exit] < MINUTES[self.entry] else ()
        object.__setattr__(self, "warnings", notes)


def for_style(style: str) -> Selection:
    if style not in DEFAULTS:
        raise ValueError(f"unknown style {style!r}; one of {STYLES}")
    entry, exit_ = DEFAULTS[style]
    return Selection(entry, exit_, style)


def meta() -> dict:
    return {"entry_tfs": list(ENTRY_TFS), "exit_tfs": list(EXIT_TFS), "styles": list(STYLES),
            "defaults": {k: {"entry": e, "exit": x} for k, (e, x) in DEFAULTS.items()}, "default_style": DEFAULT_STYLE,
            "confirmations": list(CONFIRMATIONS), "default_confirmations": list(DEFAULT_CONFIRMATIONS),
            "primary_alignment": list(PRIMARY_ALIGNMENT), "note": NOTE,
            "struct_versions": list(STRUCT_VERSIONS), "default_struct": DEFAULT_STRUCT}
