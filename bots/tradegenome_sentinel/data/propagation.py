"""Stage 2.1 diagnostic: how each invalid bucket propagates into unevaluable decisions, under labelled policies.
Diagnostic only — it changes no production policy, no threshold, no data, and computes no market facts.

Decision instants: every 3M close in a period (as Stage 2 DQ-7).

Policy A — strict contiguous windows (the Stage 2 gate rule): a decision is unevaluable when the last N completed
  buckets of any timeframe contain an invalid one (3M/5M/1H/4H: 16 = ATR 15 + the deciding bar; 15M: 50 = EMA).

Policy B — dependency-aware, original definitions: a decision is unevaluable only when data it can actually read at
  that instant is invalid.
  · inside a closed window (§1.11) the decision is WAIT `MARKET_CLOSED` by rule and reads no market data;
  · otherwise a context can only have started at or after L = max(t − 4 h, start of the current session)
    (§1.11: no context starts in a closed window; §2.6: overall expiry 4 h). The reads are then: 1M in [L, t);
    3M and 5M in [L − 16 bars, t) (zone FVG / break-leg ATR as of the bar before); 15M in [L − 50 bars, t) (EMA5
    warm-up of the stage-3 bar, which lies in [L, t]); 1H / 4H bars are read by the decision only through facts.
  · fact-level dependencies (an HTF fact whose formation window touches an invalid bucket) and path-dependent state
    (structure state, taken status, POI lifecycle, level age) are NOT countable without Stage 3 facts; they are
    reported as spans, never silently dropped.

Proposal S (for review only, not active) — session calendar: buckets lying wholly inside a closed window are not
  inputs to any indicator, fact or state series; Policy A's strict windows are applied to the remaining buckets.
"""
from __future__ import annotations

from collections import Counter
from dataclasses import dataclass
from datetime import datetime, timedelta
from decimal import Decimal

from bots.tradegenome_sentinel.data.aggregate import MINUTE, Aggregated
from bots.tradegenome_sentinel.data.bars import AGGREGATED, Timeframe, bucket_open
from bots.tradegenome_sentinel.data.sessions import bar_closed, closed, last_open_start

A_WINDOWS = {Timeframe.M3: 16, Timeframe.M5: 16, Timeframe.M15: 50, Timeframe.H1: 16, Timeframe.H4: 16}
CONTEXT_MAX = timedelta(hours=4)
ATR_BARS, EMA_BARS, SWING_K = 15, 50, 2
B_LEAD = {Timeframe.M3: 16, Timeframe.M5: 16, Timeframe.M15: EMA_BARS}


@dataclass(frozen=True)
class Hit:
    tf: Timeframe
    invalid_open: datetime
    rule: str


def policy_a(t: datetime, invalid: dict[Timeframe, set[datetime]]) -> list[Hit]:
    hits = []
    for tf, n in A_WINDOWS.items():
        last = bucket_open(t, tf) - tf.delta
        for k in range(n):
            o = last - tf.delta * k
            if o in invalid[tf]:
                hits.append(Hit(tf, o, f"A: last {n} {tf.label} buckets ({'EMA 50' if n == EMA_BARS else 'ATR 15 + deciding bar'})"))
    return hits


def policy_b(t: datetime, invalid: dict[Timeframe, set[datetime]]) -> list[Hit] | None:
    """None: closed-window instant (WAIT by rule, no data read)."""
    if closed(t):
        return None
    lo = max(t - CONTEXT_MAX, last_open_start(t))
    hits = []
    for o in invalid[Timeframe.M1]:
        if lo <= o and o + MINUTE <= t:
            hits.append(Hit(Timeframe.M1, o, "B: 1M takes/touches since the earliest possible context start"))
    for tf, lead in B_LEAD.items():
        start = lo - tf.delta * lead
        for o in invalid[tf]:
            if start <= o and o + tf.delta <= t:
                what = "EMA5 warm-up of the stage-3 bar" if tf is Timeframe.M15 else "ATR 15 of the entry zone / break leg"
                hits.append(Hit(tf, o, f"B: {tf.label} {what}"))
    return hits


def policy_s(t: datetime, invalid: dict[Timeframe, set[datetime]],
             session_buckets: dict[Timeframe, list[datetime]]) -> list[Hit] | None:
    """Proposal S. `session_buckets[tf]`: sorted opens of every bucket (valid or not) not wholly in a closed window."""
    if closed(t):
        return None
    import bisect
    hits = []
    for tf, n in A_WINDOWS.items():
        opens = session_buckets[tf]
        end = bisect.bisect_right(opens, t - tf.delta)  # buckets closed by t
        for o in opens[max(0, end - n): end]:
            if o in invalid[tf]:
                hits.append(Hit(tf, o, f"S: last {n} session {tf.label} buckets"))
    return hits


def runs(instants: list[datetime], step: timedelta) -> list[tuple[datetime, datetime, int]]:
    out: list[list] = []
    for t in instants:
        if out and t - out[-1][1] == step:
            out[-1][1], out[-1][2] = t, out[-1][2] + 1
        else:
            out.append([t, t, 1])
    return [tuple(r) for r in out]


def evaluate(period: tuple[datetime, datetime], invalid: dict[Timeframe, set[datetime]],
             session_buckets: dict[Timeframe, list[datetime]]) -> dict:
    a, b = period
    t = bucket_open(a, Timeframe.M3) + Timeframe.M3.delta
    out = {name: {"excluded": [], "reasons": Counter(), "by_cause": Counter()} for name in ("A", "B", "S")}
    total = open_total = 0
    while t <= b:
        total += 1
        is_closed = closed(t)
        open_total += not is_closed
        for name, hits in (("A", policy_a(t, invalid)), ("B", policy_b(t, invalid)),
                           ("S", policy_s(t, invalid, session_buckets))):
            if hits:
                out[name]["excluded"].append((t, hits, is_closed))
                for h in {(h.tf, h.rule) for h in hits}:
                    out[name]["reasons"][f"{h[0].label}: {h[1]}"] += 1
                out[name]["by_cause"]["decision inside a closed window" if is_closed else
                                      "open-market decision, window reaches a closed-window gap"] += 1
        t += Timeframe.M3.delta
    result = {"from": a.isoformat(), "to": b.isoformat(), "decision_instants": total,
              "open_market_instants": open_total, "closed_window_instants": total - open_total}
    for name, r in out.items():
        n = len(r["excluded"])
        n_open = sum(1 for _, _, c in r["excluded"] if not c)
        result[name] = {
            "excluded": n, "pct_of_all": _pct(n, total),
            "excluded_open_market": n_open, "pct_of_open_market": _pct(n_open, open_total),
            "reasons": dict(r["reasons"]), "by_cause": dict(r["by_cause"]),
            "runs": [{"from_close_utc": x.isoformat(), "to_close_utc": y.isoformat(), "instants": k,
                      "invalid_buckets": sorted({f"{h.tf.label} {h.invalid_open:%Y-%m-%d %H:%M}"
                                                 for t2, hs, _ in r["excluded"] if x <= t2 <= y for h in hs})}
                     for x, y, k in runs([t2 for t2, _, _ in r["excluded"]], Timeframe.M3.delta)],
            "instants_utc": [t2.isoformat() for t2, _, _ in r["excluded"]],
        }
    return result


def _pct(n: int, d: int) -> str:
    return str((Decimal(n) * 100 / d).quantize(Decimal("0.01"))) if d else "n/a"


def dependency_spans(minute: datetime, aggregates: dict[Timeframe, Aggregated]) -> dict:
    """For one missing 1M bar: every bucket it invalidates and, per timeframe and indicator, the bars whose value
    cannot be computed under the original definitions (no bridging)."""
    out = {"missing_1m_utc": minute.isoformat(), "closed_window": closed(minute), "timeframes": {}}
    for tf in AGGREGATED:
        g = bucket_open(minute, tf)
        d = tf.delta
        out["timeframes"][tf.label] = {
            "invalid_bucket_utc": g.isoformat(), "bucket_closed_window": bar_closed(g, tf),
            "atr_unavailable_for_bars_opening": [g.isoformat(), (g + d * ATR_BARS).isoformat()],
            "atr_unavailable_until_utc": (g + d * (ATR_BARS + 1)).isoformat(),
            "swing_candidates_unconfirmable": [(g + d * k).isoformat() for k in range(-SWING_K, SWING_K + 1)],
            "fvg_middle_bars_undeterminable": [(g + d * k).isoformat() for k in (-1, 0, 1)],
            **({"ema5_unavailable_for_bars_opening": [g.isoformat(), (g + d * (EMA_BARS - 1)).isoformat()],
                "ema5_unavailable_until_utc": (g + d * EMA_BARS).isoformat(),
                "sweep_window_W3_takes_undeterminable_in_bars": [(g + d * k).isoformat() for k in (-2, -1, 0)]}
               if tf is Timeframe.M15 else {}),
            "first_open_market_bucket_after": next(
                o.isoformat() for o in (g + d * k for k in range(1, int(timedelta(days=4) / d)))
                if bar_closed(o, tf) is None),
        }
    return out


def session_buckets(aggregates: dict[Timeframe, Aggregated], start: datetime, end: datetime) -> dict:
    """Opens of every bucket in [start, end) not wholly inside a closed window (valid or invalid)."""
    out = {}
    for tf in AGGREGATED:
        o = bucket_open(start, tf)
        opens = []
        while o < end:
            if bar_closed(o, tf) is None:
                opens.append(o)
            o += tf.delta
        out[tf] = opens
    return out
