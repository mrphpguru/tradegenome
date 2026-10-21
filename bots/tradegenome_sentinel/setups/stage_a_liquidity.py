"""Stage A liquidity-taken component `lqtaken-0.1` (owner decision 2026-10-20). Read-only; it detects nothing itself.

Reads the existing lq-0.5 liquidity facts (facts/liquidity.py) and their lifecycle events, each stamped when it became
knowable. At t, a direction is supported when liquidity on the OPPOSITE side was taken within the window:

  long   sell-side liquidity (below price) taken / swept
  short  buy-side liquidity (above price) taken / swept

Counted facts: liq.level and liq.pool of the selected timeframes (default 1H; PDH / PDL are 1D and never count).
Counted events (default SWEEP_OR_TAKEN): `taken` (the first 1M bar trading >= 1 tick beyond) or `sweep` (a close back
on the original side within 3 session 15M closes). Every sweep starts with a take, so SWEEP_OR_TAKEN admits every
level traded through, including those that then ran; SWEEP_ONLY admits `sweep` events only (stamped at the 15M close
that judged them). A fact counts only once confirmed at t; an event counts when t - window <= at <= t (and its
`known_at_ms`, when an event carries one, <= t). Nothing after t is read.

viewer/static/liquidity.js implements the same rule for the page (tests/test_sentinel_stage_a_liquidity.py: parity).
"""
from __future__ import annotations

from bisect import bisect_left, bisect_right
from collections.abc import Mapping, Sequence
from dataclasses import dataclass
from decimal import Decimal

VERSION = "lqtaken-0.1"
FACTS_VERSION = "lq-0.5"
LIQ_TFS = ("1H", "4H")
EVENT_MODES = {"SWEEP_OR_TAKEN": ("taken", "sweep"), "SWEEP_ONLY": ("sweep",)}
WINDOWS_MIN = (60, 120, 240, 480, 1440)
KINDS = ("liq.level", "liq.pool")
SIDE_FOR = {"long": "sell_side", "short": "buy_side"}
MINUTE_MS = 60_000


class ConfigError(ValueError):
    pass


@dataclass(frozen=True)
class Config:
    tfs: tuple[str, ...]
    events: str
    window_min: int

    def __post_init__(self) -> None:
        bad = [tf for tf in self.tfs if tf not in LIQ_TFS]
        if bad:
            raise ConfigError(f"timeframes not selectable for liquidity: {', '.join(bad)}")
        if len(set(self.tfs)) != len(self.tfs):
            raise ConfigError("a timeframe is selected twice")
        if not self.tfs:
            raise ConfigError("select at least 1 timeframe")
        if self.events not in EVENT_MODES:
            raise ConfigError(f"event mode must be one of {', '.join(EVENT_MODES)}")
        if self.window_min not in WINDOWS_MIN:
            raise ConfigError(f"window must be one of {', '.join(str(w) for w in WINDOWS_MIN)} minutes")
        object.__setattr__(self, "tfs", tuple(tf for tf in LIQ_TFS if tf in self.tfs))

    def to_json(self) -> dict:
        return {"version": VERSION, "facts_version": FACTS_VERSION, "tfs": list(self.tfs), "events": self.events,
                "window_min": self.window_min}


DEFAULT = Config(("1H",), "SWEEP_OR_TAKEN", 240)


def age(minutes: int) -> str:
    return f"{minutes // 60}h {minutes % 60}m" if minutes >= 60 else f"{minutes}m"


def price_txt(p: str) -> str:
    """The fact's price without trailing zeros (the database stores 6 decimals)."""
    return f"{Decimal(p).normalize():f}"


def window_txt(minutes: int) -> str:
    return f"{minutes // 60}h" if minutes % 60 == 0 else f"{minutes}m"


def candidates(config: Config, facts: Sequence[Mapping]) -> list[dict]:
    """Every counted event of every counted fact, oldest first: {at_ms, known_ms, confirmed_ms, side, event, fact}."""
    kinds = EVENT_MODES[config.events]
    out = []
    for f in facts:
        if f["kind"] not in KINDS or f["tf"] not in config.tfs:
            continue
        for e in f["events"]:
            if e["kind"] in kinds:
                out.append({"at_ms": e["at_ms"], "known_ms": max(e["at_ms"], e.get("known_at_ms", e["at_ms"]),
                                                                 f["confirmed_at_ms"]),
                            "side": f["side"], "event": e["kind"],
                            "fact": {"id": f["id"], "kind": f["kind"], "tf": f["tf"], "price": f["price"]}})
    return sorted(out, key=lambda c: (c["at_ms"], c["fact"]["id"], c["event"]))


def side_at(config: Config, cands: Sequence[Mapping], side: str, t_ms: int) -> dict:
    lo = t_ms - config.window_min * MINUTE_MS
    hits = [c for c in cands if c["side"] == side and lo <= c["at_ms"] <= t_ms and c["known_ms"] <= t_ms]
    if not hits:
        return {"ok": False, "count": 0, "latest": None}
    c = hits[-1]
    return {"ok": True, "count": len(hits),
            "latest": {**c["fact"], "event": c["event"], "at_ms": c["at_ms"], "age_min": (t_ms - c["at_ms"]) // MINUTE_MS}}


def describe(config: Config, direction: str, s: Mapping) -> str:
    side = "Sell-side" if direction == "long" else "Buy-side"
    tfs = "/".join(config.tfs)
    what = "swept" if config.events == "SWEEP_ONLY" else "taken or swept"
    if not s["ok"]:
        return f"No {side.lower()} {tfs} liquidity {what} in the last {window_txt(config.window_min)} — {direction} not supported."
    x = s["latest"]
    more = f"; {s['count']} in the window" if s["count"] > 1 else ""
    return (f"{side} {x['tf']} liquidity {'swept' if x['event'] == 'sweep' else 'taken'} {age(x['age_min'])} ago "
            f"({x['kind']} @ {price_txt(x['price'])}){more} — supports {direction}.")


def evaluate(config: Config, cands: Sequence[Mapping], t_ms: int) -> dict:
    out = {"version": VERSION, "config": config.to_json()}
    for direction, side in SIDE_FOR.items():
        s = side_at(config, cands, side, t_ms)
        out[direction] = {**s, "reason": describe(config, direction, s)}
    return out


def gate(result: Mapping, bias_direction: str) -> dict:
    """The liquidity step for a bias direction (long | short | WAIT)."""
    if bias_direction not in ("long", "short"):
        return {"pass": False, "reason": "WAIT: no bias direction, so no liquidity side to check."}
    s = result[bias_direction]
    return {"pass": s["ok"], "reason": s["reason"] if s["ok"] else "WAIT: " + s["reason"]}


class Index:
    """`evaluate` for many instants over one fact set (the backtest): the same result, by binary search."""

    def __init__(self, config: Config, facts: Sequence[Mapping]) -> None:
        self.config = config
        self.by_side = {}
        for side in SIDE_FOR.values():
            cs = [c for c in candidates(config, facts) if c["side"] == side]
            self.by_side[side] = (cs, [c["at_ms"] for c in cs])

    def at(self, t_ms: int) -> dict:
        out = {"version": VERSION, "config": self.config.to_json()}
        for direction, side in SIDE_FOR.items():
            cs, keys = self.by_side[side]
            window = cs[bisect_left(keys, t_ms - self.config.window_min * MINUTE_MS):bisect_right(keys, t_ms)]
            s = side_at(self.config, window, side, t_ms)
            out[direction] = {**s, "reason": describe(self.config, direction, s)}
        return out
