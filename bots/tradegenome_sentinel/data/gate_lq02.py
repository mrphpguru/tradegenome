"""lq-0.2 data-quality gate (01_DEFINITIONS_LQ_0_2.md §7). Read-only; thresholds unchanged from lq-0.1.

    python -m bots.tradegenome_sentinel.data gate-lq02  → storage/bot-sentinel/reports/lq-0.2/stage2_2_<time>/gate.json

Decision evaluability (DQ-7) counts every reason a 3M decision instant cannot be evaluated under lq-0.2 (§3.3):
data gaps (via resets), indicator warm-up, and history-dependent state that is not yet known — the 4H structure
state, the 1H/4H fact sets (ATR warm-up + 2-bar confirmation + 120-bar age), and the previous trading day.
"""
from __future__ import annotations

import bisect
import hashlib
import json
import statistics
from collections import Counter, defaultdict
from dataclasses import dataclass
from datetime import datetime, timedelta
from decimal import Decimal
from importlib.metadata import version
from pathlib import Path

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data import gate
from bots.tradegenome_sentinel.data.aggregate import MINUTE, aggregate
from bots.tradegenome_sentinel.data.bars import AGGREGATED, UTC, Timeframe, bucket_open
from bots.tradegenome_sentinel.data.identity import file_identity
from bots.tradegenome_sentinel.data.loader import load_cache
from bots.tradegenome_sentinel.data.session_series import HISTORY_START, SessionSeries, build
from bots.tradegenome_sentinel.data.sessions import bar_closed, closed, last_open_start
from bots.tradegenome_sentinel.state.structure import structure

CONTEXT_MAX = timedelta(hours=4)
LTF_LEAD = {Timeframe.M3: (16, "ATR_WARMUP_3M"), Timeframe.M5: (16, "ATR_WARMUP_5M"),
            Timeframe.M15: (50, "EMA_WARMUP_15M")}
HTF_COMPLETE_BARS = 15 + 2 + 120  # ATR warm-up, confirmation lag, 120-bar maximum age (§3.3)
MAX_EXCLUDED_PCT = gate.MAX_EXCLUDED_PCT

# lq-0.2 periods (01_DEFINITIONS_LQ_0_2.md §5, amendment D1 approved 2026-10-13): development starts 2026-02-19 IST.
# IST midnights as in lq-0.1; the holdout runs to the end of the data.
IST = gate.IST
PERIODS_AMENDMENT = "D1-2026-10-13"
PERIODS = {
    "warm-up": (HISTORY_START, datetime(2026, 2, 19, tzinfo=IST)),
    "development": (datetime(2026, 2, 19, tzinfo=IST), datetime(2026, 6, 24, tzinfo=IST)),
    "validation": (datetime(2026, 6, 24, tzinfo=IST), datetime(2026, 8, 17, tzinfo=IST)),
    "holdout": (datetime(2026, 8, 17, tzinfo=IST), None),
}
GATED = gate.GATED


def period_checks(periods: dict, end: datetime, milestones: dict) -> dict:
    """Chronological separation: ordered, contiguous, non-overlapping, inside the data, starting at the history cut,
    and development not opening before every measured warm-up requirement is met."""
    names = list(periods)
    spans = [(n, periods[n][0].astimezone(UTC), (periods[n][1] or end).astimezone(UTC)) for n in names]
    ready = max((datetime.fromisoformat(v) for k, v in milestones.items()
                 if (k.endswith("_utc") or k == "h4_state_first_known") and v), default=HISTORY_START)
    return {
        "boundaries_utc": {n: [a.isoformat(), b.isoformat()] for n, a, b in spans},
        "starts_at_history_cut": spans[0][1] == HISTORY_START,
        "ordered_and_non_empty": all(a < b for _, a, b in spans),
        "contiguous_no_overlap": all(spans[i][2] == spans[i + 1][1] for i in range(len(spans) - 1)),
        "inside_data": spans[-1][2] <= end,
        "latest_warmup_milestone_utc": ready.isoformat(),
        "development_starts_after_all_warmup": spans[names.index("development")][1] >= ready,
    }


@dataclass
class Clock:
    """Fast counting of session entries for one timeframe."""

    opens: list[datetime]
    closes: list[datetime]

    @classmethod
    def of(cls, s: SessionSeries) -> Clock:
        return cls([e.opened_at for e in s.entries], [e.closes_at for e in s.entries])

    def closed_between(self, since: datetime, by: datetime) -> int:
        """Entries opened at/after `since` and closed by `by`."""
        return max(0, bisect.bisect_right(self.closes, by) - bisect.bisect_left(self.opens, since))


def evaluability(t: datetime, series: dict[Timeframe, SessionSeries], clocks: dict[Timeframe, Clock],
                 resets: list[datetime], h4_timeline) -> list[str] | None:
    """None: closed-window instant (WAIT by rule). [] : evaluable. Otherwise the unmet requirements."""
    if closed(t):
        return None
    r = max([HISTORY_START] + [x for x in resets if x <= t])
    lo = max(t - CONTEXT_MAX, last_open_start(t), r)
    reasons = []
    for tf, (lead, code) in LTF_LEAD.items():
        if clocks[tf].closed_between(r, lo) < lead:
            reasons.append(code)
    for tf in (Timeframe.H1, Timeframe.H4):
        if clocks[tf].closed_between(r, t) < HTF_COMPLETE_BARS:
            reasons.append(f"HTF_FACTS_INCOMPLETE_{tf.label}")
    session_start = last_open_start(t)
    previous_day_start = last_open_start(session_start - MINUTE)
    if previous_day_start < r:
        reasons.append("PREVIOUS_DAY_INCOMPLETE")
    if h4_timeline.known_at(t) is None:
        reasons.append("HTF_STATE_UNKNOWN_4H")
    if r > HISTORY_START:
        reasons.append("AFTER_DATA_GAP_RESET")
    return reasons


def period_counts(a: datetime, b: datetime, *args) -> dict:
    t = bucket_open(a, Timeframe.M3) + Timeframe.M3.delta
    total = opened = excluded = 0
    first_reason, any_reason = Counter(), Counter()
    excluded_instants = []
    while t <= b:
        total += 1
        reasons = evaluability(t, *args)
        if reasons is not None:
            opened += 1
            if reasons:
                excluded += 1
                first_reason[reasons[0]] += 1
                any_reason.update(reasons)
                excluded_instants.append(t)
        t += Timeframe.M3.delta

    def pct(n, d):
        return (Decimal(n) * 100 / d).quantize(Decimal("0.01")) if d else Decimal(0)

    runs = []
    for x in excluded_instants:
        if runs and x - runs[-1][1] <= Timeframe.M3.delta:
            runs[-1][1] = x
        else:
            runs.append([x, x])
    return {"from": a.isoformat(), "to": b.isoformat(), "decision_instants": total, "open_market_instants": opened,
            "closed_window_instants": total - opened, "unevaluable": excluded,
            "pct_of_all": str(pct(excluded, total)), "pct_of_open_market": str(pct(excluded, opened)),
            "passes_2pct": all(n * 100 <= MAX_EXCLUDED_PCT * d for n, d in ((excluded, opened), (excluded, total)) if d),  # exact, unrounded
            "first_reason": dict(first_reason), "all_reasons": dict(any_reason),
            "runs_utc": [(x.isoformat(), y.isoformat()) for x, y in runs],
            "instants_utc": [x.isoformat() for x in excluded_instants]}


def identity(stage2: dict) -> dict:
    body = {"definition": definition.current(), "source_dataset_id": stage2["DQ-1"]["dataset_id"],
            "source_files": stage2["DQ-1"]["files"], "history_start_utc": HISTORY_START.isoformat(),
            "history_cut_reason": "owner decision 2026-10-13: unexplained January open-price discrepancies; "
                                  "no data, state, level or POI before this instant is used",
            "session_calendar": {"zone": "America/New_York", "tzdata": version("tzdata"),
                                 "weekend": "Fri 17:00 -> Sun 18:00", "daily_break": "Mon-Thu 17:00 -> 18:00"}}
    if definition.sweep_fail_window() is not None:  # absent before lq-0.4, so earlier identities are unchanged
        body["sweep_failed_window_15m"] = definition.sweep_fail_window()
    if definition.closed_trading_days():  # absent under lq-0.2, so its identity (1bc363b5ff5c) is unchanged
        body["session_calendar"]["closed_trading_days"] = {
            d.isoformat(): kind for d, kind in sorted(definition.closed_trading_days().items())}
    body["lq02_dataset_id"] = hashlib.sha256(json.dumps(body, sort_keys=True).encode()).hexdigest()[:12]
    body["periods"] = {n: [a.isoformat(), b.isoformat() if b else "end of data"] for n, (a, b) in PERIODS.items()}
    body["periods_amendment"] = PERIODS_AMENDMENT
    body["periods_id"] = hashlib.sha256(json.dumps(body["periods"], sort_keys=True).encode()).hexdigest()[:12]
    return body


def build_report(now: datetime | None = None) -> dict:
    now = now or datetime.now(UTC)
    stage2 = gate.build_report(now)  # unchanged lq-0.1 checks (DQ-2 … DQ-6 raw evidence, DQ-9 hashes)
    before = {p.name: file_identity(p).sha256 for p in (gate.CACHE_1M, gate.CACHE_15M)}
    m1 = load_cache(gate.CACHE_1M, Timeframe.M1)
    end = m1.last + MINUTE
    aggregates = {tf: aggregate(m1.bars, tf) for tf in AGGREGATED}
    series = {tf: build(tf, m1.bars, aggregates, end) for tf in (Timeframe.M1, *AGGREGATED)}
    clocks = {tf: Clock.of(s) for tf, s in series.items()}
    resets = sorted(e.closes_at for s in series.values() for e in s.invalid())
    h4 = structure(series[Timeframe.H4])

    # DQ-2: 1M after the cut
    gaps_after = [t for t in m1.missing() if t >= HISTORY_START]
    dq2 = {"history_start_utc": HISTORY_START.isoformat(),
           "valid_1m_after_cut": sum(1 for t in m1.bars if t >= HISTORY_START),
           "missing_1m_after_cut": [{"utc": t.isoformat(), "closed_window": closed(t)} for t in gaps_after],
           "missing_open_market_1m_after_cut": [t.isoformat() for t in gaps_after if closed(t) is None],
           "duplicates_after_cut": sum(1 for i in m1.issues if i.kind == "exact_duplicate" and i.at >= HISTORY_START),
           "excluded_rows_after_cut": sum(1 for t in m1.excluded if t >= HISTORY_START),
           "volume": stage2["DQ-2"]["volume"]}

    # DQ-3 / DQ-4: which mismatches remain lq-0.2 inputs
    def as_input(row) -> dict:
        t = datetime.fromisoformat(row["opened_at_utc"])
        tf = next(x for x in AGGREGATED if x.label == row["timeframe"])
        status = "before history start" if t < HISTORY_START else (
            f"closed bucket ({bar_closed(t, tf)}), not an input" if bar_closed(t, tf) else "lq-0.2 input")
        return {"timeframe": row["timeframe"], "opened_at_utc": row["opened_at_utc"], "kind": row["kind"],
                "material": row["material"], "explained": row["explained"], "lq02_status": status}

    rows = [("cached 15M", r) for r in stage2["DQ-3"]["rows"]]
    for k in ("5M", "15M", "1H", "4H"):
        rows += [(f"fresh {k}", r) for r in stage2["DQ-4"][k]["ohlc_mismatches"]]
    classified = [{"source": s, **as_input(r)} for s, r in rows]
    inputs_unexplained_material = [c for c in classified if c["lq02_status"] == "lq-0.2 input"
                                   and c["material"] and not c["explained"]]
    dq34 = {"rows": classified, "status_counts": {" | ".join(k): n for k, n in Counter(
                (c["source"], c["lq02_status"], c["kind"]) for c in classified).most_common()},
            "unexplained_material_inputs": inputs_unexplained_material,
            "remaining_inputs": [c for c in classified if c["lq02_status"] == "lq-0.2 input"],
            "native_3m": stage2["DQ-4"]["3M"]}

    # DQ-5: session series
    dq5 = {}
    for tf, s in series.items():
        span_buckets = int((end - HISTORY_START) / tf.delta)
        dq5[tf.label] = {"entries": len(s), "omitted_closed_buckets": span_buckets - len(s),
                         "mixed": sum(1 for e in s.entries if e.mixed), "invalid": [e.opened_at.isoformat() for e in s.invalid()],
                         "mixed_open_hours_utc": sorted({e.opened_at.strftime("%H:%M") for e in s.entries if e.mixed}),
                         "first_entry_utc": s.entries[0].opened_at.isoformat(),
                         "no_entry_before_cut": all(e.opened_at >= HISTORY_START for e in s.entries),
                         "bars_identical_to_aggregation": all(
                             e.bar is (m1.bars if tf is Timeframe.M1 else aggregates[tf].bars).get(e.opened_at)
                             for e in s.entries)}

    # DQ-7
    args = (series, clocks, resets, h4)
    periods = {}
    for name, (a, b) in PERIODS.items():
        a, b = a.astimezone(UTC), (b.astimezone(UTC) if b else end)
        periods[name] = period_counts(max(a, HISTORY_START), b, *args)
    milestones = {"history_start": HISTORY_START.isoformat(),
                  "h4_state_first_known": None if h4.first_known() is None else h4.first_known().isoformat(),
                  "h4_state_events": [(e.at.isoformat(), e.kind, sorted(e.states)) for e in h4.events[:12]]}
    for tf in (Timeframe.H1, Timeframe.H4):
        s = series[tf]
        milestones[f"{tf.label}_fact_set_complete_utc"] = (s.entries[HTF_COMPLETE_BARS - 1].closes_at.isoformat()
                                                           if len(s) >= HTF_COMPLETE_BARS else None)
    for tf, (lead, code) in LTF_LEAD.items():
        milestones[f"{code}_ready_utc"] = series[tf].entries[lead - 1].closes_at.isoformat()
    separation = period_checks(PERIODS, end, milestones)

    # DQ-8: session evidence
    ranges = defaultdict(list)
    dst = datetime(2026, 3, 8, 7, tzinfo=UTC)
    for t, b in m1.bars.items():
        if t >= HISTORY_START:
            ranges[("EST" if t < dst else "EDT", closed(t) or "open")].append(b.high - b.low)
    dq8 = {f"{a}/{b}": {"bars": len(v), "median_1m_range": str(statistics.median(v))} for (a, b), v in sorted(ranges.items())}

    after = {p.name: file_identity(p).sha256 for p in (gate.CACHE_1M, gate.CACHE_15M)}
    dq9 = {"coach_cache_unchanged": before == after and stage2["DQ-9"]["coach_cache_unchanged"],
           "session_bars_are_aggregation_objects": all(v["bars_identical_to_aggregation"] for v in dq5.values())}

    gated = [periods[p] for p in GATED]
    status = {
        "DQ-1": "passed",
        "DQ-2": "passed" if not dq2["missing_open_market_1m_after_cut"] else "failed",
        "DQ-3": "passed" if not inputs_unexplained_material else "failed",
        "DQ-4": "passed" if not inputs_unexplained_material else "failed",
        "DQ-5": "passed" if all(v["no_entry_before_cut"] for v in dq5.values()) else "failed",
        "DQ-6": "passed (reported; volume unused)",
        "DQ-7": "passed" if all(p["passes_2pct"] for p in gated) and all(
            v for k, v in separation.items() if isinstance(v, bool)) else "failed",
        "DQ-8": "passed (windows adopted by owner 2026-10-13; evidence below)",
        "DQ-9": "passed" if all(dq9.values()) else "failed",
    }
    verdict = "PASS" if all(v.startswith("passed") for v in status.values()) else "BLOCKED"
    return {"generated_at": now.isoformat(), "definition": definition.current(), "verdict": verdict, "status": status,
            "identity": identity(stage2), "DQ-2": dq2, "DQ-3_4": dq34, "DQ-5": dq5,
            "DQ-6": stage2["DQ-6"], "DQ-7": {"periods": periods, "milestones": milestones, "period_separation": separation,
                                            "periods_amendment": PERIODS_AMENDMENT,
                                            "threshold_pct": str(MAX_EXCLUDED_PCT)},
            "DQ-8": dq8, "DQ-9": dq9, "environment": {"tzdata": version("tzdata")}}


def write(now: datetime | None = None) -> Path:
    now = now or datetime.now(UTC)
    report = build_report(now)
    folder = gate.REPORT_DIR / definition.current() / f"stage2_2_{now:%Y%m%d_%H%M%S}"
    folder.mkdir(parents=True, exist_ok=True)
    (folder / "gate.json").write_text(json.dumps(report, indent=1, default=str), encoding="utf-8")
    return folder
