"""Stage 2 data-quality gate (01_DEFINITIONS.md §7, DQ-1 … DQ-9). Read-only over the coach's cache.

Two commands (`python -m bots.tradegenome_sentinel.data fetch|report`):
  fetch   downloads native CoinDCX candles and targeted fresh 1M windows into storage/bot-sentinel/native/
          (provenance in each file and in manifest.json). The coach's cache is never written.
  report  reads the coach's cache and whatever native files exist, and writes report.json + report.txt to
          storage/bot-sentinel/reports/stage2_<time>/. Strategy facts and outcomes are never computed.
"""
from __future__ import annotations

import json
import statistics
from collections import Counter, defaultdict
from dataclasses import dataclass
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel.data import native as nat
from bots.tradegenome_sentinel.data.aggregate import MINUTE, MISSING, aggregate, build_bucket
from bots.tradegenome_sentinel.data.bars import AGGREGATED, IST, UTC, Bar, Timeframe, bucket_open, fmt, is_aligned
from bots.tradegenome_sentinel.data.identity import dataset_id, file_identity
from bots.tradegenome_sentinel.data.loader import Series, load_cache
from bots.tradegenome_sentinel.data.parity import MATERIAL_POINTS, Mismatch, compare

COACH_CACHE = nat.REPO_ROOT / "storage" / "bot-backtest"
CACHE_1M, CACHE_15M = COACH_CACHE / "xau_usdt_1m.json", COACH_CACHE / "xau_usdt_15m.json"
REPORT_DIR = nat.STORAGE / "reports"
MANIFEST = nat.NATIVE_DIR / "manifest.json"

# Periods (01_DEFINITIONS.md §5), IST midnights, as the coach's STRATEGY_EXPERIMENTS.md periods are stated.
PERIODS = {
    "warm-up": (datetime(2026, 1, 9, tzinfo=IST), datetime(2026, 2, 1, tzinfo=IST)),
    "development": (datetime(2026, 2, 1, tzinfo=IST), datetime(2026, 6, 24, tzinfo=IST)),
    "validation": (datetime(2026, 6, 24, tzinfo=IST), datetime(2026, 8, 17, tzinfo=IST)),
    "holdout": (datetime(2026, 8, 17, tzinfo=IST), None),  # sealed for outcomes; data quality only
}
GATED = ("development", "validation")
MAX_EXCLUDED_PCT = Decimal("2")

# Bars each decision reads per timeframe, from §3 "Gaps": swing ±k (5), ATR 15 + the deciding bar (16), EMA 50
# (15M), sweep W = 3 (15M), FVG 3. The largest per timeframe governs.
DECISION_WINDOWS = {Timeframe.M3: 16, Timeframe.M5: 16, Timeframe.M15: 50, Timeframe.H1: 16, Timeframe.H4: 16}

NATIVE_RESOLUTIONS = {Timeframe.M5: "5", Timeframe.M15: "15", Timeframe.H1: "60", Timeframe.H4: "240"}
PROBE = ("1", "3", "5", "15", "60", "240")
US_DST_2026 = datetime(2026, 3, 8, 7, tzinfo=UTC)  # America/New_York DST start (2 a.m. EST); report split only


# --- fetch -------------------------------------------------------------------------------------------------------------


def fetch_all(now: datetime | None = None) -> Path:
    """Native 5M/15M/1H/4H over the cache span, fresh 1M around every known discrepancy, and resolution probes."""
    now = now or datetime.now(UTC)
    m1 = load_cache(CACHE_1M, Timeframe.M1)
    n15 = load_cache(CACHE_15M, Timeframe.M15)
    start = bucket_open(m1.first, Timeframe.H4)
    end = m1.as_of
    manifest = {"fetched_at": now.isoformat(), "cache_span": [start.isoformat(), end.isoformat()], "files": [],
                "probes": [nat.probe(r, now=now) for r in PROBE]}
    for tf, res in NATIVE_RESOLUTIONS.items():
        rows, log = nat.fetch(res, tf.minutes, start, end)
        path = nat.save(rows, log, res, start, end, now)
        manifest["files"].append({"kind": "native", "tf": tf.label, "path": path.name})
    for label, (a, b) in fresh_windows(m1, n15).items():
        rows, log = nat.fetch("1", 1, a, b)
        path = nat.save(rows, log, "1", a, b, now, label=label)
        manifest["files"].append({"kind": "fresh_1m", "label": label, "path": path.name})
    MANIFEST.write_text(json.dumps(manifest, indent=1), encoding="utf-8")
    return MANIFEST


def fresh_windows(m1: Series, n15: Series) -> dict[str, tuple[datetime, datetime]]:
    """Fresh 1M windows covering every 15M mismatch and every 1M gap, padded one hour each side, merged."""
    agg = aggregate(m1.bars, Timeframe.M15)
    report = compare(n15.bars, agg.bars, Timeframe.M15)
    points = [m.opened_at for m in report.ohlc_mismatches] + [t for t, _ in m1.gaps] + report.native_only
    spans: list[list[datetime]] = []
    for t in sorted(points):
        a, b = t - timedelta(hours=1), t + timedelta(hours=1, minutes=15)
        if spans and a <= spans[-1][1]:
            spans[-1][1] = max(spans[-1][1], b)
        else:
            spans.append([a, b])
    return {f"w{i:02d}_{a:%Y%m%d%H%M}": (a, b) for i, (a, b) in enumerate(spans)}


def _native_files() -> dict:
    if not MANIFEST.exists():
        return {}
    return json.loads(MANIFEST.read_text(encoding="utf-8"))


def _load_native(name: str, tf: Timeframe) -> Series:
    return load_cache(nat.NATIVE_DIR / name, tf)


# --- report ------------------------------------------------------------------------------------------------------------


def _bar(b: Bar | None) -> dict | None:
    if b is None:
        return None
    return {"open_utc": b.opened_at.isoformat(), "open": str(b.open), "high": str(b.high), "low": str(b.low),
            "close": str(b.close), "volume": None if b.volume is None else str(b.volume)}


def _in(t: datetime, period: tuple[datetime, datetime | None]) -> bool:
    a, b = period
    return t >= a and (b is None or t < b)


@dataclass
class Context:
    m1: Series
    n15: Series
    aggregates: dict
    fresh_1m: dict[datetime, Bar]
    fresh_native: dict[Timeframe, Series]

    def native_gap_windows(self) -> list[tuple[datetime, datetime, str]]:
        """Holes inside any native series (cached 15M and every fresh download): (start, end, which series)."""
        out = [(a, a + Timeframe.M15.delta * n, "cached 15M") for a, n in self.n15.gaps]
        for tf, s in self.fresh_native.items():
            out += [(a, a + tf.delta * n, f"fresh {tf.label}") for a, n in s.gaps]
        return out


REVISED, OUTAGE, OPEN_SIGNATURE, UNRESOLVED = "revised", "native_outage", "open_signature", "unresolved"


def classify_mismatch(m: Mismatch, tf: Timeframe, ctx: Context, fresh: Series | None = None) -> dict:
    """Evidence for one native vs 1M-aggregate mismatch. A cause is called *explained* only when the evidence shows
    which side is wrong; otherwise the observed signature is recorded and the case stays unexplained."""
    t, n, a = m.opened_at, m.native, m.aggregate
    minutes = [ctx.m1.bars.get(t + MINUTE * k) for k in range(tf.per_bucket)]
    prev, first = ctx.m1.bars.get(t - MINUTE), minutes[0]
    overlaps = [w for w in ctx.native_gap_windows() if w[0] < t + tf.delta + tf.delta and w[1] > t]
    fresh_minutes = [ctx.fresh_1m.get(x.opened_at) for x in minutes]
    evidence: dict = {
        "previous_1m": _bar(prev), "first_1m": _bar(first), "last_1m": _bar(minutes[-1]),
        "aggregate_open_equals_previous_1m_close": prev is not None and prev.close == first.open,
        "native_open_inside_first_1m_range": first.low <= n.open <= first.high,
        "native_volume_below_aggregate": None if n.volume is None or a.volume is None else n.volume < a.volume,
        "native_range_inside_aggregate_range": n.high <= a.high and n.low >= a.low,
        "native_gap_windows_touching": [(x.isoformat(), y.isoformat(), s) for x, y, s in overlaps],
        "fresh_native_bar": _bar(fresh.bars.get(t)) if fresh else None,
        "fresh_1m_equals_cached_1m": None if not all(fresh_minutes) else all(
            f.ohlc == c.ohlc and f.volume == c.volume for f, c in zip(fresh_minutes, minutes)),
    }
    if tf is Timeframe.M15:
        evidence["source_1m"] = [_bar(b) for b in minutes]
    fn = fresh.bars.get(t) if fresh else None
    if fn is not None and fn.ohlc == a.ohlc:
        kind, explained = REVISED, True
        cause = "native bar revised by CoinDCX since the cache download: today's native bar equals the 1M aggregate"
    elif overlaps and evidence["native_volume_below_aggregate"] and evidence["native_range_inside_aggregate_range"]:
        kind, explained = OUTAGE, True
        cause = ("native-side outage: the native series has a hole touching this bucket, the native bar's volume is "
                 "below the 1M sum and its range lies inside the 1M range, and every 1M bar is present (unchanged on "
                 "re-download where covered). The native bar is truncated; the 1M data is complete.")
    elif "open" in m.diffs and set(m.diffs) <= {"open", "high", "low", "volume"} \
            and evidence["aggregate_open_equals_previous_1m_close"] and not evidence["native_open_inside_first_1m_range"]:
        kind, explained = OPEN_SIGNATURE, False
        cause = ("open-price disagreement with a fixed signature: the 1M open equals the previous 1M close and the "
                 "native open lies outside the first 1M bar's traded range; high/low differ only where the open is "
                 "the extreme. Both series unchanged on re-download where covered. Which open is correct cannot be "
                 "determined from candle data.")
    else:
        kind, explained = UNRESOLVED, False
        cause = "unresolved: no evidence-supported cause"
    return {"timeframe": tf.label, "opened_at": fmt(t), "opened_at_utc": t.isoformat(), "native": _bar(n),
            "aggregate": _bar(a), "diffs": {k: str(v) for k, v in m.diffs.items()}, "material": m.material,
            "kind": kind, "cause": cause, "explained": explained, "evidence": evidence}


def gap_evidence(t: datetime, ctx: Context) -> dict:
    """A missing 1M bar: the native 15M bar around it against the 14 present minutes, and today's re-download."""
    start = bucket_open(t, Timeframe.M15)
    present = [ctx.m1.bars[start + MINUTE * k] for k in range(15) if (start + MINUTE * k) in ctx.m1.bars]
    partial = build_bucket(present, Timeframe.M15, start)
    n = ctx.n15.bars.get(start)
    fresh = ctx.fresh_1m.get(t)
    weekday = t.strftime("%a")
    out = {"missing_utc": t.isoformat(), "missing": fmt(t), "weekday_utc": weekday,
           "before": _bar(ctx.m1.bars.get(t - MINUTE)), "after": _bar(ctx.m1.bars.get(t + MINUTE)),
           "native_15m": _bar(n), "aggregate_of_14_present": _bar(partial),
           "native_ohlc_equals_14_minute_aggregate": None if n is None else n.ohlc == partial.ohlc,
           "native_volume_minus_14_minute_volume": None if n is None or n.volume is None or partial.volume is None
           else str(n.volume - partial.volume),
           "fresh_1m_bar": _bar(fresh), "fresh_download_has_the_minute": fresh is not None}
    if n is not None and n.volume is not None and partial.volume is not None and n.volume > partial.volume:
        out["reading"] = ("trades occurred in this minute (native 15M volume exceeds the sum of the 14 present "
                          "minutes); the 1M record is missing at source, it is not a no-trade minute")
    else:
        out["reading"] = "no volume evidence either way"
    return out


def exclusion(ctx: Context, extra_invalid: dict[Timeframe, set[datetime]]) -> dict:
    """DQ-7. Bar level: invalid buckets / expected buckets per timeframe. Decision level: 3M decision instants whose
    §3 windows on any timeframe touch an invalid bucket (the conservative literal reading of §3 'Gaps')."""
    invalid = {tf: set(ctx.aggregates[tf].invalid_opens()) | extra_invalid.get(tf, set()) for tf in AGGREGATED}
    invalid[Timeframe.M1] = set(ctx.m1.missing()) | set(ctx.m1.excluded) | extra_invalid.get(Timeframe.M1, set())
    out = {}
    end_of_data = ctx.m1.last + MINUTE
    for name, (a, b) in PERIODS.items():
        b = b or end_of_data
        bars = {}
        for tf in (Timeframe.M1, *AGGREGATED):
            expected = int((b - a) / tf.delta)
            bad = sorted(t for t in invalid[tf] if a <= t < b)
            bars[tf.label] = {"expected": expected, "invalid": len(bad),
                              "pct": None if not expected else
                              str((Decimal(len(bad)) * 100 / expected).quantize(Decimal("0.0001"))),
                              "invalid_opens_utc": [t.isoformat() for t in bad]}
        affected = Counter()
        total = excluded = 0
        t = bucket_open(a, Timeframe.M3) + Timeframe.M3.delta
        while t <= b:
            total += 1
            hit = []
            for tf, n in DECISION_WINDOWS.items():
                last_open = bucket_open(t, tf) - tf.delta  # the last bucket closed by t
                if any(last_open - tf.delta * k in invalid[tf] for k in range(n)):
                    hit.append(tf.label)
            if hit:
                excluded += 1
                for h in hit:
                    affected[h] += 1
            t += Timeframe.M3.delta
        pct = (Decimal(excluded) * 100 / total).quantize(Decimal("0.01")) if total else Decimal(0)
        out[name] = {"from": a.isoformat(), "to": b.isoformat(), "bars": bars, "decision_instants": total,
                     "decisions_excluded": excluded, "decisions_excluded_pct": str(pct),
                     "excluded_by_timeframe": dict(affected), "gated": name in GATED,
                     "passes_2pct": pct <= MAX_EXCLUDED_PCT if name in GATED else None}
    return out


def hour_of_week(m1: Series) -> dict:
    """DQ-8: per UTC weekday-hour, 1M bar count, flat-bar share (high == low), zero-volume share, median range."""
    def profile(bars):
        cells = defaultdict(list)
        for b in bars:
            cells[(b.opened_at.weekday(), b.opened_at.hour)].append(b)
        rows = []
        for (d, h), bs in sorted(cells.items()):
            flat = sum(1 for b in bs if b.high == b.low)
            zero = sum(1 for b in bs if b.volume == 0)
            rows.append({"weekday": ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"][d], "hour_utc": h,
                         "bars": len(bs), "flat_pct": round(100 * flat / len(bs), 1),
                         "zero_volume_pct": round(100 * zero / len(bs), 1),
                         "median_range": str(statistics.median(b.high - b.low for b in bs)),
                         "median_volume": str(statistics.median(b.volume for b in bs if b.volume is not None))})
        return rows

    bars = list(m1.bars.values())
    return {"split_note": "US DST began 2026-03-08 (America/New_York); split for reporting only",
            "before_dst": profile(b for b in bars if b.opened_at < US_DST_2026),
            "after_dst": profile(b for b in bars if b.opened_at >= US_DST_2026)}


def build_report(now: datetime | None = None) -> dict:
    now = now or datetime.now(UTC)
    before = {p.name: file_identity(p).sha256 for p in (CACHE_1M, CACHE_15M)}
    m1 = load_cache(CACHE_1M, Timeframe.M1)
    n15 = load_cache(CACHE_15M, Timeframe.M15)
    aggregates = {tf: aggregate(m1.bars, tf) for tf in AGGREGATED}
    manifest = _native_files()
    fresh_native, fresh_1m, native_ids = {}, {}, []
    for f in manifest.get("files", []):
        path = nat.NATIVE_DIR / f["path"]
        native_ids.append({**f, **file_identity(path).__dict__})
        if f["kind"] == "native":
            tf = next(t for t in AGGREGATED if t.label == f["tf"])
            fresh_native[tf] = _load_native(f["path"], tf)
        else:
            fresh_1m.update(_load_native(f["path"], Timeframe.M1).bars)
    ctx = Context(m1, n15, aggregates, fresh_1m, fresh_native)

    # DQ-1
    dq1 = {"dataset_id": dataset_id([CACHE_1M, CACHE_15M]),
           "files": [file_identity(p).__dict__ for p in (CACHE_1M, CACHE_15M)],
           "native_reference_files": native_ids, "native_fetched_at": manifest.get("fetched_at")}
    # DQ-2
    kinds = Counter(i.kind for i in m1.issues)
    vols = [b.volume for b in m1.bars.values() if b.volume is not None]
    dq2 = {"rows": m1.rows, "valid_bars": len(m1.bars), "first_utc": m1.first.isoformat(),
           "last_utc": m1.last.isoformat(), "as_of_utc": m1.as_of.isoformat() if m1.as_of else None,
           "issues": dict(kinds), "excluded_rows": len(m1.excluded),
           "gaps": [gap_evidence(t, ctx) for t in m1.missing()],
           "duplicates_utc": [i.at.isoformat() for i in m1.issues if i.kind == "exact_duplicate"],
           "volume": {"present": len(vols), "missing": len(m1.bars) - len(vols),
                      "zero": sum(1 for v in vols if v == 0), "negative": sum(1 for v in vols if v < 0),
                      "min": str(min(vols)), "max": str(max(vols)), "decimals_max": max(-v.as_tuple().exponent for v in vols)}}
    # DQ-3 (cached native 15M vs aggregate of the cached 1M)
    p15 = compare(n15.bars, aggregates[Timeframe.M15].bars, Timeframe.M15)
    mismatches = [classify_mismatch(m, Timeframe.M15, ctx, fresh_native.get(Timeframe.M15))
                  for m in p15.ohlc_mismatches]
    unexplained_material = [x for x in mismatches if x["material"] and not x["explained"]]
    dq3 = {"compared": p15.compared, "ohlc_equal": p15.ohlc_equal, "mismatches": len(mismatches),
           "material": sum(1 for x in mismatches if x["material"]),
           "explained": sum(1 for x in mismatches if x["explained"]),
           "by_kind": dict(Counter(x["kind"] for x in mismatches)),
           "material_by_kind": dict(Counter(x["kind"] for x in mismatches if x["material"])),
           "unexplained_material": len(unexplained_material), "rows": mismatches,
           "native_only_utc": [t.isoformat() for t in p15.native_only],
           "aggregate_only_utc": [t.isoformat() for t in p15.aggregate_only],
           "native_15m_gaps": [(a.isoformat(), n) for a, n in n15.gaps],
           "material_threshold_points": str(MATERIAL_POINTS)}
    # DQ-4 (fresh native vs aggregate, up to the cache's end)
    dq4 = {"probes": manifest.get("probes", []), "3M": "no native reference: the endpoint rejects resolution 3"
           if any(p["resolution"] == "3" and p["http"] == 400 for p in manifest.get("probes", [])) else "not probed"}
    dq4_unexplained_material = []
    for tf, series in sorted(fresh_native.items(), key=lambda kv: kv[0].minutes):
        r = compare(series.bars, aggregates[tf].bars, tf, end=m1.last + MINUTE - tf.delta)
        rows = [classify_mismatch(m, tf, ctx) for m in r.ohlc_mismatches]
        dq4_unexplained_material += [x for x in rows if x["material"] and not x["explained"]]
        same_as_cache = None
        if tf is Timeframe.M15:
            same_as_cache = all(series.bars.get(t) == b for t, b in n15.bars.items() if t + tf.delta <= m1.as_of)
        dq4[tf.label] = {"native_bars": len(series.bars), "compared": r.compared, "ohlc_equal": r.ohlc_equal,
                         "ohlc_mismatches": rows, "by_kind": dict(Counter(x["kind"] for x in rows)),
                         "material_by_kind": dict(Counter(x["kind"] for x in rows if x["material"])),
                         "fresh_equals_cached_native": same_as_cache,
                         "material": len(r.material), "native_only_utc": [t.isoformat() for t in r.native_only],
                         "aggregate_only_utc": [t.isoformat() for t in r.aggregate_only],
                         "native_gaps": [(a.isoformat(), n) for a, n in series.gaps],
                         "volume_compared": r.volume_compared, "volume_equal": r.volume_equal,
                         "volume_only_mismatches": len(r.volume_mismatches)}
    # DQ-5
    dq5 = {}
    for tf, agg in aggregates.items():
        reasons = Counter(i.reason for i in agg.incomplete)
        dq5[tf.label] = {"complete_bars": len(agg.bars), "incomplete": dict(reasons),
                         "all_complete_bars_aligned": all(is_aligned(t, tf) for t in agg.bars),
                         "missing_buckets_utc": [i.opened_at.isoformat() for i in agg.incomplete if i.reason == MISSING]}
    # DQ-6
    def vol_summary(r):
        diffs = [m.diffs["volume"] for m in r.volume_mismatches]
        return {"compared": r.volume_compared, "equal": r.volume_equal, "volume_only_mismatches": len(diffs),
                "aggregate_below_native": sum(1 for d in diffs if d < 0),
                "aggregate_above_native": sum(1 for d in diffs if d > 0),
                "largest_shortfall": str(min(diffs)) if diffs else None,
                "rows": [{"opened_at": fmt(m.opened_at), "native": str(m.native.volume),
                          "aggregate": str(m.aggregate.volume), "diff": str(m.diffs["volume"])}
                         for m in r.volume_mismatches]}
    dq6 = {"15M_cached": vol_summary(p15)}
    for tf, series in fresh_native.items():
        dq6[f"{tf.label}_fresh"] = vol_summary(compare(series.bars, aggregates[tf].bars, tf,
                                                       end=m1.last + MINUTE - tf.delta))
    # DQ-7
    extra = defaultdict(set)
    # Every unexplained material mismatch (DQ-3 and DQ-4) excludes a conservative superset of its trading day: from 24 h
    # before the bucket opens to 24 h after it closes, on every timeframe (trading days need New York time; §0).
    for x in unexplained_material + dq4_unexplained_material:
        t = datetime.fromisoformat(x["opened_at_utc"])
        span = next(tf for tf in (Timeframe.M1, *AGGREGATED) if tf.label == x["timeframe"]).delta
        for tf in (Timeframe.M1, *AGGREGATED):
            k = bucket_open(t - timedelta(hours=24), tf)
            while k < t + span + timedelta(hours=24):
                extra[tf].add(k)
                k += tf.delta
    dq7 = exclusion(ctx, extra)
    # DQ-8
    dq8 = hour_of_week(m1)
    after = {p.name: file_identity(p).sha256 for p in (CACHE_1M, CACHE_15M)}
    dq9 = {"coach_cache_unchanged": before == after, "sha256_before": before, "sha256_after": after,
           "policy": "no interpolation, forward-fill, repair or substitution; invalid buckets are not built"}
    gate = {
        "DQ-1": True, "DQ-2": True,
        "DQ-3": not unexplained_material,
        "DQ-4": bool(fresh_native) and not dq4_unexplained_material,
        "DQ-5": all(v["all_complete_bars_aligned"] for v in dq5.values()),
        "DQ-6": True,  # reported; volume is not used by lq-0.1
        "DQ-7": all(dq7[p]["passes_2pct"] for p in GATED),
        "DQ-8": None,  # needs owner review of the profile against §1.11
        "DQ-9": dq9["coach_cache_unchanged"],
    }
    return {"generated_at": now.isoformat(), "definition_version": "lq-0.1", "gate": gate, "DQ-1": dq1, "DQ-2": dq2,
            "DQ-3": dq3, "DQ-4": dq4, "DQ-5": dq5, "DQ-6": dq6, "DQ-7": dq7, "DQ-8": dq8, "DQ-9": dq9}


def write_report(now: datetime | None = None) -> Path:
    now = now or datetime.now(UTC)
    report = build_report(now)
    folder = REPORT_DIR / f"stage2_{now:%Y%m%d_%H%M%S}"
    folder.mkdir(parents=True, exist_ok=True)
    (folder / "report.json").write_text(json.dumps(report, indent=1, default=str), encoding="utf-8")
    return folder
