"""The liquidity-definition version in force for this process, and the amendments each version carries.

  lq-0.2  01_DEFINITIONS_LQ_0_2.md — weekly calendar only (weekend + daily break).
  lq-0.3  01_DEFINITIONS_LQ_0_3.md — lq-0.2 plus explicitly listed closed trading days, classified `thin_market`:
          the whole trading day (18:00 New York the evening before → 17:00 New York) is a closed window and is
          handled exactly like the weekend under lq-0.2 §0.2–§0.4. Only 2026-04-03 (Good Friday) is listed.
  lq-0.4  01_DEFINITIONS_LQ_0_4.md — lq-0.3 plus a `sweep_failed` observation window: the unchanged failure test is
          applied to the first 96 session 15M entries after the sweep; a window that ends without failure records
          `sweep_unresolved` at the 96th entry's close (never a failure).
  lq-0.5  01_DEFINITIONS_LQ_0_5.md — lq-0.4 liquidity unchanged, plus 1H / 4H zone facts (FVG, order block, both
          POIs, with lifecycle; facts/zones.py), and the regime classifier regime-0.2 (two-way ranging).

The default is lq-0.2, so anything that does not select a version (archive ingestion, the lq-0.2 gate and its
reports, existing tests) keeps its lq-0.2 behaviour. Builders that produce lq-0.3 / lq-0.4 facts select it explicitly.
"""
from __future__ import annotations

from contextlib import contextmanager
from datetime import date

LQ02, LQ03, LQ04, LQ05 = "lq-0.2", "lq-0.3", "lq-0.4", "lq-0.5"
LATEST = LQ05
THIN_MARKET = "thin_market"
CLOSED_TRADING_DAYS: dict[str, dict[date, str]] = {
    LQ02: {},
    LQ03: {date(2026, 4, 3): THIN_MARKET},  # Good Friday: range 11.38 vs 100.91 median (08_OBSERVER_REPLAY_REVIEW D-1)
}
CLOSED_TRADING_DAYS[LQ04] = CLOSED_TRADING_DAYS[LQ05] = CLOSED_TRADING_DAYS[LQ03]
SWEEP_FAIL_WINDOW_15M: dict[str, int | None] = {LQ02: None, LQ03: None, LQ04: 96, LQ05: 96}  # None: no limit
ZONE_FACTS: dict[str, bool] = {LQ02: False, LQ03: False, LQ04: False, LQ05: True}
REGIME_VERSION: dict[str, str] = {LQ02: "regime-0.1", LQ03: "regime-0.1", LQ04: "regime-0.1", LQ05: "regime-0.2"}

_current = [LQ02]


def current() -> str:
    return _current[0]


def use(version: str) -> None:
    if version not in CLOSED_TRADING_DAYS:
        raise ValueError(f"unknown definition {version!r}; known: {sorted(CLOSED_TRADING_DAYS)}")
    _current[0] = version


@contextmanager
def active(version: str):
    before = current()
    use(version)
    try:
        yield
    finally:
        use(before)


def closed_trading_days() -> dict[date, str]:
    return CLOSED_TRADING_DAYS[current()]


def sweep_fail_window() -> int | None:
    return SWEEP_FAIL_WINDOW_15M[current()]


def zone_facts() -> bool:
    return ZONE_FACTS[current()]


def regime_version() -> str:
    return REGIME_VERSION[current()]
