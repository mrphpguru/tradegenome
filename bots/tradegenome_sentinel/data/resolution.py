"""Stage 2.1 gate-resolution report: missing-bar propagation (policies A / B / proposal S), the January discrepancy
scope, the timezone dependency, and a re-run of the unchanged Stage 2 gate. Diagnostic and read-only.

    python -m bots.tradegenome_sentinel.data resolve   → storage/bot-sentinel/reports/stage2_1_<time>/resolution.json
"""
from __future__ import annotations

import json
import sys
from collections import Counter
from datetime import datetime, timedelta
from importlib.metadata import version
from pathlib import Path

from bots.tradegenome_sentinel.data import gate
from bots.tradegenome_sentinel.data import propagation as prop
from bots.tradegenome_sentinel.data.aggregate import MINUTE, MISSING, aggregate
from bots.tradegenome_sentinel.data.bars import AGGREGATED, UTC, Timeframe, bucket_open, fmt
from bots.tradegenome_sentinel.data.loader import load_cache
from bots.tradegenome_sentinel.data.sessions import bar_closed, closed

LEVEL_AGE_BARS = 120  # §1.4 maximum age of a 1H/4H level (own-timeframe bars)
EXCLUSION_PAD = timedelta(hours=24)


def _tf(label: str) -> Timeframe:
    return next(t for t in (Timeframe.M1, *AGGREGATED) if t.label == label)


def january_scope(report: dict) -> dict:
    """Every native-vs-aggregate mismatch (cached 15M = DQ-3, fresh 5M/15M/1H/4H = DQ-4), deduplicated, with the
    ±24 h exclusion intervals and their overlap with each period."""
    rows = [("cached 15M", r) for r in report["DQ-3"]["rows"]]
    for k in ("5M", "15M", "1H", "4H"):
        rows += [(f"fresh {k}", r) for r in report["DQ-4"][k]["ohlc_mismatches"]]
    table = Counter()
    for src, r in rows:
        table[(src, r["kind"], r["material"])] += 1
    fresh = [r for s, r in rows if s.startswith("fresh")]
    distinct_minutes = sorted({r["opened_at_utc"] for r in fresh})
    distinct_open_sig = sorted({r["opened_at_utc"] for r in fresh if r["kind"] == "open_signature"})
    material = [(s, r) for s, r in rows if r["material"] and not r["explained"]]
    intervals = []
    for s, r in material:
        t = datetime.fromisoformat(r["opened_at_utc"])
        intervals.append((t - EXCLUSION_PAD, t + _tf(r["timeframe"]).delta + EXCLUSION_PAD))
    merged: list[list[datetime]] = []
    for a, b in sorted(intervals):
        if merged and a <= merged[-1][1]:
            merged[-1][1] = max(merged[-1][1], b)
        else:
            merged.append([a, b])
    end = max(b for _, b in merged)
    dev_start = gate.PERIODS["development"][0].astimezone(UTC)
    windowed_spill = {
        "4H ATR (16 bars)": end + Timeframe.H4.delta * 17, "1H ATR (16 bars)": end + Timeframe.H1.delta * 17,
        "15M EMA5 (50 bars)": end + Timeframe.M15.delta * 51,
        "Policy B 15M reach (4 h + 50 bars)": end + prop.CONTEXT_MAX + Timeframe.M15.delta * 51,
    }
    path_spill = {"1H level age (120 bars)": end + Timeframe.H1.delta * LEVEL_AGE_BARS,
                  "4H level / POI age (120 bars)": end + Timeframe.H4.delta * LEVEL_AGE_BARS}
    warmup_cut = bucket_open(end, Timeframe.H4) + (Timeframe.H4.delta if bucket_open(end, Timeframe.H4) < end else timedelta(0))
    overlap = {}
    for name, (a, b) in gate.PERIODS.items():
        a = a.astimezone(UTC)
        b = (b or datetime.max.replace(tzinfo=UTC)).astimezone(UTC)
        overlap[name] = sum(((min(y, b) - max(x, a)) for x, y in merged if x < b and y > a), timedelta(0)) / timedelta(hours=1)
    return {
        "table": [{"source": s, "kind": k, "material": m, "count": n} for (s, k, m), n in sorted(table.items())],
        "fresh_total": len(fresh), "fresh_distinct_bucket_starts": len(distinct_minutes),
        "fresh_open_signature_distinct_starts": len(distinct_open_sig),
        "open_signature_first_last_utc": [distinct_open_sig[0], distinct_open_sig[-1]],
        "open_signature_closed_window": dict(Counter(closed(datetime.fromisoformat(t)) or "open market"
                                                     for t in distinct_open_sig)),
        "unexplained_material_rows": [{"source": s, "timeframe": r["timeframe"], "opened_at_utc": r["opened_at_utc"],
                                       "diffs": r["diffs"], "closed_window": closed(datetime.fromisoformat(r["opened_at_utc"]))}
                                      for s, r in material],
        "exclusion_intervals_utc": [(a.isoformat(), b.isoformat()) for a, b in merged],
        "exclusion_hours_by_period": overlap,
        "last_exclusion_end_utc": end.isoformat(),
        "development_start_utc": dev_start.isoformat(),
        "windowed_spill_end_utc": {k: v.isoformat() for k, v in windowed_spill.items()},
        "windowed_spill_reaches_development": any(v > dev_start for v in windowed_spill.values()),
        "path_dependent_reach_utc": {k: v.isoformat() for k, v in path_spill.items()},
        "path_dependent_reach_development": {k: v > dev_start for k, v in path_spill.items()},
        "proposed_history_start_utc": warmup_cut.isoformat(),
        "proposed_warmup_hours": (dev_start - warmup_cut) / timedelta(hours=1),
        "proposed_warmup_4h_bars": int((dev_start - warmup_cut) / Timeframe.H4.delta),
    }


def build(now: datetime | None = None) -> dict:
    now = now or datetime.now(UTC)
    report = gate.build_report(now)  # the unchanged Stage 2 gate, re-run
    m1 = load_cache(gate.CACHE_1M, Timeframe.M1)
    aggregates = {tf: aggregate(m1.bars, tf) for tf in AGGREGATED}
    invalid = {tf: {i.opened_at for i in aggregates[tf].incomplete if i.reason == MISSING} for tf in AGGREGATED}
    invalid[Timeframe.M1] = set(m1.missing()) | set(m1.excluded)
    for tf in (Timeframe.M1, *AGGREGATED):  # the gate's January exclusions apply to every policy
        invalid[tf] |= {datetime.fromisoformat(t) for t in report["DQ-7"]["warm-up"]["bars"][tf.label]["invalid_opens_utc"]}
    span_start = bucket_open(m1.first, Timeframe.H4)
    sessions = prop.session_buckets(aggregates, span_start, m1.last + MINUTE)
    end_of_data = m1.last + MINUTE
    periods = {}
    for name, (a, b) in gate.PERIODS.items():
        periods[name] = prop.evaluate((a.astimezone(UTC), (b or end_of_data).astimezone(UTC)), invalid, sessions)
    gaps = [prop.dependency_spans(t, aggregates) for t in m1.missing()]
    return {
        "generated_at": now.isoformat(),
        "environment": {"python": sys.version, "executable": sys.executable, "tzdata": version("tzdata"),
                        "zone": "America/New_York"},
        "dataset_id": report["DQ-1"]["dataset_id"],
        "gate": report["gate"],
        "gaps": gaps,
        "invalid_buckets_utc": {tf.label: sorted(t.isoformat() for t in v if not
                                                 (t < gate.PERIODS["development"][0].astimezone(UTC)))
                                for tf, v in invalid.items()},
        "invalid_buckets_closed_window": {tf.label: {t.isoformat(): bar_closed(t, tf) if tf is not Timeframe.M1 else closed(t)
                                                     for t in v if t >= gate.PERIODS["development"][0].astimezone(UTC)}
                                          for tf, v in invalid.items()},
        "policies": periods,
        "january": january_scope(report),
        "stage2_report": report,
    }


def write(now: datetime | None = None) -> Path:
    now = now or datetime.now(UTC)
    result = build(now)
    folder = gate.REPORT_DIR / f"stage2_1_{now:%Y%m%d_%H%M%S}"
    folder.mkdir(parents=True, exist_ok=True)
    (folder / "resolution.json").write_text(json.dumps(result, indent=1, default=str), encoding="utf-8")
    return folder
