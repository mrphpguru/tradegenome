"""Stage A directional bias `bias-0.1` (owner decision 2026-10-20). Read-only; it classifies nothing itself.

Votes come from the existing regime-0.3 labels (facts/regime.py via observer_mtf) of the selected timeframes, read
exactly as the viewer's regime panel reads them (viewer/static/mtf.js MTF.row): the newest row whose bar closed at or
before t (and whose `known_at_ms`, when a row carries one, is at or before t). A timeframe votes only when that row is
current and verified and its label is trending:

  trending_up -> bullish vote · trending_down -> bearish vote
  no vote (kept in the denominator): ranging, transition_up / transition_down, unknown label, no closed row yet,
  stale (a newer bar of the timeframe closed without a label, or the Live feed is degraded), unverified (resumable
  Live output not yet checked), pending, or a timeframe without regime rows.

Agreement, over ALL selected timeframes n (a timeframe is never dropped from n):
  ALL       long if every selected timeframe votes bullish; short if every one votes bearish; else WAIT
  MAJORITY  long if bullish votes > n / 2 (strict); short if bearish votes > n / 2; else WAIT (ties and conflicts
            without a strict majority included)

Configuration: timeframes from BIAS_TFS (at least MIN_TFS), mode ALL or MAJORITY; default 4H + 1H + 30M + 15M,
MAJORITY. viewer/static/bias.js implements the same rule for the page (tests/test_sentinel_stage_a_bias.py: parity).
"""
from __future__ import annotations

from bisect import bisect_right
from collections.abc import Mapping, Sequence
from dataclasses import dataclass

VERSION = "bias-0.1"
REGIME_VERSION = "regime-0.3"
BIAS_TFS = ("1D", "4H", "1H", "30M", "15M", "5M", "3M", "1M")  # 1D / 3M / 1M selectable (doc 72); DEFAULT unchanged
MODES = ("ALL", "MAJORITY")
MIN_TFS = 2
VOTES = {"trending_up": "bull", "trending_down": "bear"}


class ConfigError(ValueError):
    pass


@dataclass(frozen=True)
class Config:
    tfs: tuple[str, ...]
    mode: str

    def __post_init__(self) -> None:
        bad = [tf for tf in self.tfs if tf not in BIAS_TFS]
        if bad:
            raise ConfigError(f"timeframes not selectable for bias: {', '.join(bad)}")
        if len(set(self.tfs)) != len(self.tfs):
            raise ConfigError("a timeframe is selected twice")
        if len(self.tfs) < MIN_TFS:
            raise ConfigError(f"select at least {MIN_TFS} timeframes")
        if self.mode not in MODES:
            raise ConfigError(f"agreement mode must be one of {', '.join(MODES)}")
        object.__setattr__(self, "tfs", tuple(tf for tf in BIAS_TFS if tf in self.tfs))  # display order, same set

    def to_json(self) -> dict:
        return {"version": VERSION, "regime_version": REGIME_VERSION, "tfs": list(self.tfs), "mode": self.mode}


DEFAULT = Config(("4H", "1H", "30M", "15M"), "MAJORITY")


LAG_GRACE_MS = {"1M": 120_000, "3M": 180_000}  # = viewer/static/mtf.js MTF.LAG_GRACE (doc 72): build lag, not stale


def tf_state(rows: Sequence[Mapping] | None, t_ms: int, last_close_ms: int | None = None, tf: str | None = None) -> dict:
    """One timeframe at t: rows oldest first ({at_ms, label[, known_at_ms]}); `last_close_ms` = the close of the newest
    closed bar of that timeframe at t (None when unknown). None rows = the timeframe has no regime rows. For 1M / 3M
    (`tf`) a newer bar within LAG_GRACE_MS of the label's bar is the build's lag and does not make the row stale."""
    if rows is None:
        return {"status": "unavailable", "label": None}
    i = bisect_right(rows, t_ms, key=lambda r: r["at_ms"])
    while i and rows[i - 1].get("known_at_ms", rows[i - 1]["at_ms"]) > t_ms:
        i -= 1
    if not i:
        return {"status": "missing", "label": None}
    r = rows[i - 1]
    stale = last_close_ms is not None and last_close_ms - r["at_ms"] > LAG_GRACE_MS.get(tf, 0)
    return {"status": "stale" if stale else "closed", "label": r["label"]}


def vote(state: Mapping) -> str | None:
    if state.get("status") != "closed" or state.get("unverified"):
        return None
    return VOTES.get(state.get("label"))


def _why(tf: str, s: Mapping) -> str:
    st = s.get("status")
    if st == "closed" and s.get("unverified"):
        return f"{tf} unverified"
    if st == "closed":
        return f"{tf} {(s.get('label') or 'unknown').replace('_', ' ')}"
    return f"{tf} " + {"stale": "stale", "missing": "no closed bar", "pending": "pending",
                       "unavailable": "not covered"}.get(st, str(st))


def decide(config: Config, states: Mapping[str, Mapping]) -> dict:
    """The bias from per-timeframe states ({status, label[, unverified]}); a selected timeframe without a state is
    'unavailable', never dropped."""
    votes = []
    for tf in config.tfs:
        s = states.get(tf) or {"status": "unavailable", "label": None}
        votes.append({"tf": tf, "status": s.get("status"), "label": s.get("label"),
                      "unverified": bool(s.get("unverified")), "vote": vote(s)})
    n = len(votes)
    bull = sum(v["vote"] == "bull" for v in votes)
    bear = sum(v["vote"] == "bear" for v in votes)
    none = [v for v in votes if v["vote"] is None]
    if config.mode == "ALL":
        direction = "long" if bull == n else "short" if bear == n else "WAIT"
    else:
        direction = "long" if 2 * bull > n else "short" if 2 * bear > n else "WAIT"
    tally = f"{bull} bullish, {bear} bearish, {len(none)} without a vote"
    if none:
        tally += " (" + ", ".join(_why(v["tf"], v) for v in none) + ")"
    if direction != "WAIT":
        word = "Bullish" if direction == "long" else "Bearish"
        k = bull if direction == "long" else bear
        reason = (f"{word}: all {n} selected timeframes." if config.mode == "ALL"
                  else f"{word} majority: {k} of {n} selected timeframes.")
    elif config.mode == "ALL":
        reason = f"WAIT: not all {n} selected timeframes agree — {tally}."
    else:
        reason = f"WAIT: no strict majority — {tally}; {n // 2 + 1} of {n} needed."
    return {"version": VERSION, "config": config.to_json(), "direction": direction, "bull": bull, "bear": bear,
            "n": n, "reason": reason, "votes": votes}


def at(config: Config, regime: Mapping[str, Sequence[Mapping]], t_ms: int,
       last_close_ms: Mapping[str, int | None] | None = None) -> dict:
    """The bias at t from regime rows by timeframe (observer_mtf.compute()["regime"])."""
    closes = last_close_ms or {}
    return decide(config, {tf: tf_state(regime.get(tf), t_ms, closes.get(tf)) for tf in config.tfs})
