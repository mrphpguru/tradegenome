"""The market registry (config/markets.json; owner 2 Dec 2026): every Sentinel market, in one place.

Every module asks this module which markets exist and what each one is called, where it is served and how it is
archived. Identity (pair, display decimals) comes from the market's venue contract (contracts/venues/<venue>.json, the
file Laravel onboards from) and engine facts from instrument/profile.py; neither is repeated in the registry.

Stages ("stage", absent = live):
  live      everything runs (viewer, feed watch, home card, alerts, archive, account sync)
  paused    data jobs only (archive, account sync): no viewer, feed watch or alerts — BTC / ETH from 4 Dec 2026, to free
            T40 memory for NIFTY (owner); all() lists it, viewers() does not
  building  nothing runs it yet: get() / every() only

CLI (for shell scripts):  python -m bots.tradegenome_sentinel.markets keys | viewers | archive
"""
from __future__ import annotations

import json
import sys
from dataclasses import dataclass
from datetime import date
from functools import lru_cache
from pathlib import Path

REPO = Path(__file__).resolve().parents[2]
PATH = REPO / "config" / "markets.json"


@dataclass(frozen=True)
class Market:
    key: str
    venue: str
    pair: str
    dp: int
    label: str
    name: str
    slug: str
    port: int
    alert_near: str
    alert_level_near: str
    watch_name: str
    archive_name: str | None
    archive_first_day: date | None  # None = gold's legacy archive constants
    account_strategy: str | None
    account_backfill_from: str | None
    stage: str = "live"  # live | paused | building (see the module docstring)
    worker_port: int | None = None  # doc 96 §7 step 2: the compute worker's port
    live_ticks: tuple[str, str] | None = None  # (provider, symbol) of the chart's live price when the venue has none

    @property
    def live(self) -> bool:
        return self.stage == "live"

    @property
    def runs(self) -> bool:  # its data jobs run (archive, account sync)
        return self.stage in ("live", "paused")


@lru_cache(maxsize=None)
def _venue(venue: str) -> dict:
    return json.loads((REPO / "contracts" / "venues" / f"{venue}.json").read_text(encoding="utf-8"))


def _row(r: dict) -> Market:
    v = next(m for m in _venue(r["venue"])["markets"] if m["key"] == r["key"])
    arc, acc = r.get("archive") or {}, r.get("account") or {}
    first = arc.get("first_day")
    return Market(key=r["key"], venue=r["venue"], pair=v["pair"], dp=v["display_decimals"], label=r["label"],
                  name=r["name"], slug=r["slug"], port=r["port"], alert_near=r["alert_near"],
                  alert_level_near=r["alert_level_near"], watch_name=r["watch_name"], archive_name=arc.get("name"),
                  archive_first_day=date.fromisoformat(first) if first else None,
                  account_strategy=acc.get("strategy"), account_backfill_from=acc.get("backfill_from"), stage=r.get("stage", "live"),
                  worker_port=r.get("worker_port"),
                  live_ticks=(r["live_ticks"]["provider"], r["live_ticks"]["symbol"]) if r.get("live_ticks") else None)


@lru_cache(maxsize=1)
def every() -> tuple[Market, ...]:
    """Every row, building ones included."""
    rows = json.loads(PATH.read_text(encoding="utf-8"))["markets"]
    out = tuple(_row(r) for r in rows)
    for field in ("key", "port", "slug", "worker_port"):
        seen = [getattr(m, field) for m in out if getattr(m, field) is not None]
        if len(seen) != len(set(seen)):
            raise ValueError(f"config/markets.json: duplicate {field} in {seen}")
    if {m.worker_port for m in out} & {m.port for m in out}:
        raise ValueError("config/markets.json: a worker_port equals a viewer port")
    bad = [m.key for m in out if m.stage not in ("live", "paused", "building")]
    if bad:
        raise ValueError(f"config/markets.json: unknown stage for {bad}")
    return out


def all() -> tuple[Market, ...]:  # noqa: A001 - the registry's natural name
    """The markets whose data jobs run (live + paused)."""
    return tuple(m for m in every() if m.runs)


def viewers() -> tuple[Market, ...]:
    """The markets that run a chart viewer (live): feed watch, alerts, home card, phone link, install job."""
    return tuple(m for m in every() if m.live)


def keys() -> tuple[str, ...]:
    return tuple(m.key for m in all())


def get(key: str) -> Market:
    for m in every():
        if m.key == key:
            return m
    raise KeyError(f"unknown market {key!r}; known: {', '.join(m.key for m in every())}")


def main(argv: list[str]) -> int:
    what = argv[0] if argv else "keys"
    if what == "keys":
        print(" ".join(keys()))
    elif what == "viewers":
        print(" ".join(f"viewer-{m.key}" for m in viewers()))
    elif what == "archive":
        print(" ".join(m.archive_name for m in all() if m.archive_name))
    else:
        print("usage: python -m bots.tradegenome_sentinel.markets keys|viewers|archive", file=sys.stderr)
        return 2
    return 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
