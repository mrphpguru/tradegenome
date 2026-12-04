"""The market registry (config/markets.json; owner 2 Dec 2026): every Sentinel market, in one place.

Every module asks this module which markets exist and what each one is called, where it is served and how it is
archived. Identity (pair, display decimals) comes from the market's venue contract (contracts/venues/<venue>.json, the
file Laravel onboards from) and engine facts from instrument/profile.py; neither is repeated in the registry.

A row with "stage": "building" (doc 103: NIFTY while it is being built) exists for get() / every() only: all(), keys()
and the CLI — what viewers, the feed watch, the home page, install.sh and the alert store run — list live markets.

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
    stage: str = "live"  # "building": nothing runs it yet (see the module docstring)

    @property
    def live(self) -> bool:
        return self.stage == "live"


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
                  account_strategy=acc.get("strategy"), account_backfill_from=acc.get("backfill_from"), stage=r.get("stage", "live"))


@lru_cache(maxsize=1)
def every() -> tuple[Market, ...]:
    """Every row, building ones included."""
    rows = json.loads(PATH.read_text(encoding="utf-8"))["markets"]
    out = tuple(_row(r) for r in rows)
    for field in ("key", "port", "slug"):
        seen = [getattr(m, field) for m in out]
        if len(seen) != len(set(seen)):
            raise ValueError(f"config/markets.json: duplicate {field} in {seen}")
    bad = [m.key for m in out if m.stage not in ("live", "building")]
    if bad:
        raise ValueError(f"config/markets.json: unknown stage for {bad}")
    return out


def all() -> tuple[Market, ...]:  # noqa: A001 - the registry's natural name
    """The live markets: what runs."""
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
        print(" ".join(f"viewer-{m.key}" for m in all()))
    elif what == "archive":
        print(" ".join(m.archive_name for m in all() if m.archive_name))
    else:
        print("usage: python -m bots.tradegenome_sentinel.markets keys|viewers|archive", file=sys.stderr)
        return 2
    return 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
