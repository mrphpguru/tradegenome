"""zone-0.1 development-period measurements M-1 … M-9 (28_FVG_OB_ZONES_ZONE_0_1_SPEC.md §12; Phase 2B Slice 5).

Descriptive only: no outcome, hit-rate or P&L metric. Data: the gated 1M cache before DEV_TO; zones counted by
`confirmed_at` in [DEV_FROM, DEV_TO). Two outputs under storage/bot-sentinel/research/zones01/:
  measure_<sha12>.json   the deterministic results, content-addressed by their sha256, write-once (a rerun must
                         reproduce the same bytes);
  timing_<sha12>_<n>.json  wall-clock and memory results of one run (never overwritten).

    python -m bots.tradegenome_sentinel.research.zones01.measure [--write]
"""
from __future__ import annotations

import cProfile
import hashlib
import io
import json
import math
import pstats
import sys
import time
import tracemalloc
from bisect import bisect_right
from collections import Counter
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.bars import Timeframe
from bots.tradegenome_sentinel.data.session_series import HISTORY_START, SessionSeries
from bots.tradegenome_sentinel.facts import zones, zones01 as z
from bots.tradegenome_sentinel.research.zones01 import build as b
from bots.tradegenome_sentinel.state.indicators import atr_as_of
from bots.tradegenome_sentinel.state.structure import DOWN, UP, structure

SAMPLES = 200  # M-7 prefix instants
LIFE_WINDOW = timedelta(days=12)  # zones confirmed this close before T can still be open at T (1H expiry <= ~8.5 days)
ZONES_AT_CALLS = 5
SNAPSHOT = b.REPO / "storage" / "bot-sentinel" / "observer" / "0c6c9a4616ea" / "snapshot_lq-0.5_regime-0.2_dcd2bbfc5e78.json"
TICK = Decimal("0.01")


def dev(t: datetime) -> bool:
    return b.DEV_FROM <= t < b.DEV_TO


def stats(values) -> dict:
    """Nearest-rank percentiles; numbers as strings (exact Decimals)."""
    v = sorted(values)
    if not v:
        return {"n": 0}
    rank = lambda q: v[min(len(v) - 1, max(0, math.ceil(q * len(v)) - 1))]  # noqa: E731
    return {"n": len(v), "min": str(v[0]), "p10": str(rank(0.10)), "median": str(rank(0.50)), "p90": str(rank(0.90)),
            "p99": str(rank(0.99)), "max": str(v[-1])}


def q2(x: Decimal) -> Decimal:
    return x.quantize(Decimal("0.0001"))


def sample_instants() -> list[datetime]:
    span = (b.DEV_TO - b.DEV_FROM) / SAMPLES
    out = []
    for k in range(SAMPLES):
        t = b.DEV_FROM + span * k + span / 2
        out.append(t.replace(second=0, microsecond=0) + timedelta(minutes=(17 * k) % 59))
    return out


def measure(m1: dict, ident: dict) -> tuple[dict, dict]:
    det_out, timing = {}, {"per_tf": {}}
    t0 = time.perf_counter()
    series, m1s = b.series_and_m1(m1, b.DEV_TO)
    timing["series_build_s"] = round(time.perf_counter() - t0, 2)
    snap = json.loads(SNAPSHOT.read_text(encoding="utf-8"))
    full, lives = {}, {}
    M = {f"M-{i}": {} for i in range(1, 10)}
    keys = Counter()
    for tf in z.ZONE_TFS:
        s, label = series[tf], tf.label
        t1 = time.perf_counter()
        det = z.detect(s)
        t_detect = time.perf_counter() - t1
        t1 = time.perf_counter()
        L = z.lifecycles(det, s, m1s, b.DEV_TO)
        t_life = time.perf_counter() - t1
        timing["per_tf"][label] = {"detect_s": round(t_detect, 2), "lifecycle_s": round(t_life, 2)}
        full[label], lives[label] = det, L
        keys.update(q.key for q in det.zones)
        zs = [q for q in det.zones if dev(q.confirmed_at)]
        cs = [c for c in det.counts if dev(c.at)]
        cc = Counter(c.kind for c in cs)
        bars = sum(1 for e in s.entries if dev(e.closes_at))
        # M-1 counts
        lq_all = [o for o in zones._order_blocks(s, zones._fvgs(s)) if dev(o.confirmed_at)]
        by = Counter(f"{q.kind}.{q.side}" for q in zs)
        M["M-1"][label] = {"zones": dict(sorted(by.items())), "session_bars": bars,
                           "per_1000_bars": {k: str(q2(Decimal(n) * 1000 / bars)) for k, n in sorted(by.items())},
                           "fvg_rejected_discontinuity": cc[z.REJECTED_DISCONTINUITY],
                           "ob_lost_to_z2": len(lq_all) - sum(1 for q in zs if q.kind == "ob") -
                           cc[z.EXPIRED_BEFORE_AVAILABLE]}
        # M-2 sizes; OB qualification rate per qualifying break
        atr = atr_as_of(s)
        size_atr = {"fvg": [], "ob": []}
        size_ticks = {"fvg": [], "ob": []}
        for q in zs:
            if q.kind == "fvg":
                x = Decimal(dict(q.attributes)["atr"])
            else:
                x = atr.get(q.formed_at)
            size_ticks[q.kind].append((q.top - q.bottom) / TICK)
            if x:
                size_atr[q.kind].append(q2((q.top - q.bottom) / x))
        breaks = sum(1 for ev in structure(s).events if ev.kind in (UP, DOWN) and ev.ref is not None and dev(ev.at))
        obs = sum(1 for q in zs if q.kind == "ob")
        M["M-2"][label] = {"size_atr": {k: stats(v) for k, v in size_atr.items()},
                           "size_ticks": {k: stats(v) for k, v in size_ticks.items()},
                           "qualifying_breaks": breaks, "obs": obs,
                           "ob_per_qualifying_break": str(q2(Decimal(obs) / breaks)) if breaks else None}
        # M-3 duplicates
        dup_events = sum(len(lc.events) - len({e.kind for e in lc.events}) for lc in L.values())
        M["M-3"][label] = {"ob_duplicate_break": cc[z.DUPLICATE_BREAK], "duplicate_events": dup_events}
        # M-4 lifecycle
        dev_keys = {q.key for q in zs}
        closes = [e.closes_at for e in s.entries]
        kinds, terminal, to_bars, open_at_end = Counter(), Counter(), {k: [] for k in (z.Z_TOUCH, z.Z_PARTIAL, z.Z_FULL)}, 0
        by_key = {q.key: q for q in zs}
        for key in dev_keys:
            ev = L[key].events
            kinds.update(e.kind for e in ev)
            end = next((e.kind for e in ev if e.kind in z.TERMINAL), None)
            terminal[end or "open"] += 1
            open_at_end += end is None
            base = bisect_right(closes, by_key[key].confirmed_at)
            for e in ev:
                if e.kind in to_bars:  # own-timeframe bars closed from confirmation to the event (the event bar counted)
                    to_bars[e.kind].append(bisect_right(closes, e.at - timedelta(microseconds=1)) - base + 1)
        M["M-4"][label] = {"events": dict(sorted(kinds.items())), "terminal": dict(sorted(terminal.items())),
                           "terminal_share": {k: str(q2(Decimal(n) / len(dev_keys))) for k, n in sorted(terminal.items())},
                           "bars_to": {k: stats(v) for k, v in to_bars.items()}, "open_at_end": open_at_end}
        # M-5 final data
        M["M-5"][label] = {"z_gap": kinds[z.Z_GAP], "pending_at_end": sum(L[k].observation_pending for k in dev_keys)}
        # M-6 B-1
        ks = [int(dict(q.attributes)["k"]) for q in zs if q.kind == "ob"]
        M["M-6"][label] = {"k": stats(ks), "k_histogram": dict(sorted(Counter(ks).items())),
                           "ob_expired_before_available": cc[z.EXPIRED_BEFORE_AVAILABLE]}
        # M-8 compatibility
        if label == "1H":
            t_ = lambda x: datetime.fromisoformat(x)  # noqa: E731
            lq = {(f["kind"], f["side"], t_(f["formed_at"]), t_(f["confirmed_at"]), Decimal(f["attributes"]["top"]),
                   Decimal(f["attributes"]["bottom"])) for f in snap["facts"]
                  if f["tf"] == "1H" and f["kind"] in ("fvg", "ob") and dev(t_(f["confirmed_at"]))
                  and not f["attributes"].get("spans_closure")}
            got = {(q.kind, q.side, q.formed_at, q.confirmed_at, q.top, q.bottom) for q in zs}
            M["M-8"]["1H_vs_lq05_snapshot_minus_z2"] = {"equal": got == lq, "zone01": len(got), "lq05": len(lq)}
        if label == "5M":
            lq = {(f.side, f.formed_at, f.confirmed_at) for f, _ in zones._fvgs(s) if not f.attributes["spans_closure"]}
            got = {(q.side, q.formed_at, q.confirmed_at) for q in det.zones if q.kind == "fvg"}
            M["M-8"]["5M_vs_lq05_fvgs_minus_spanning"] = {"equal": got == lq, "zone01": len(got), "lq05": len(lq)}
    M["M-3"]["zone_key_collisions"] = sum(1 for n in keys.values() if n > 1)
    M["M-5"]["missing_1m_minutes_in_data"] = len(m1s.invalid())
    M["M-5"]["live"] = "not measured: live arrival times (A-1/A-4) and formation withholding belong to Slice 3 (R5-X1)"
    M["M-8"]["frozen_sha256"] = {"facts/zones.py": b.code_sha256()["facts/zones.py"],
                                 "snapshot": hashlib.sha256(SNAPSHOT.read_bytes().replace(b"\r\n", b"\n")).hexdigest()}
    # M-7 prefix property at SAMPLES instants: detection of every zone; lifecycle of every zone that can be open at T
    t1 = time.perf_counter()
    mism, checked_z, checked_l = Counter(), 0, 0
    for T in sample_instants():
        m1p = SessionSeries(Timeframe.M1, list(m1s.upto(T)))
        for tf in z.ZONE_TFS:
            label = tf.label
            own = SessionSeries(tf, list(series[tf].upto(T)))
            got = z.detect(own)
            expect = full[label].upto(T)
            checked_z += len(expect.zones)
            mism[label] += got != expect
            for q in got.zones:
                if q.confirmed_at < T - LIFE_WINDOW:
                    continue
                checked_l += 1
                lc = z.lifecycle(q, own, m1p, T)
                ref = tuple(e for e in lives[label][q.key].events if e.at <= T)
                mism[label + ".lifecycle"] += lc.events != ref or lc.observation_pending
    timing["m7_prefix_s"] = round(time.perf_counter() - t1, 2)
    M["M-7"] = {"instants": SAMPLES, "detections_compared": checked_z, "lifecycles_compared": checked_l,
                "mismatches": dict(sorted(mism.items())), "live": "not measured: needs Slice 3 (R5-X1) and 2B-live"}
    M["M-9"] = "wall-clock and memory: the timing file of the run (not deterministic)"
    det_out = {"basis": {"dataset": ident["lq02_dataset_id"], "params_hash": z.params_hash(),
                         "dev_from": b.DEV_FROM.isoformat(), "dev_to": b.DEV_TO.isoformat(),
                         "history_start": HISTORY_START.isoformat(), "calendar": z.CALENDAR,
                         "code_sha256": b.code_sha256() | {"research/zones01/measure.py": hashlib.sha256(
                             Path(__file__).read_bytes().replace(b"\r\n", b"\n")).hexdigest()}},
               "measurements": M}
    timing.update(cost(m1, series, m1s, full, lives))
    return det_out, timing


def cost(m1: dict, series, m1s, full, lives) -> dict:
    """M-9: full build peak memory per timeframe, and the zones_at call cost on a development context."""
    from bots.tradegenome_sentinel import observer_mtf
    from bots.tradegenome_sentinel.context.market_context import PROVIDERS, MarketHistory
    from bots.tradegenome_sentinel.context.snapshot import Snapshot
    from bots.tradegenome_sentinel.instrument import coindcx_xau as cx
    out = {"peak_mib": {}, "zones_at": {}}
    for tf in z.ZONE_TFS:
        tracemalloc.start()
        z.lifecycles(z.detect(series[tf]), series[tf], m1s, b.DEV_TO)
        out["peak_mib"][tf.label] = round(tracemalloc.get_traced_memory()[1] / 2 ** 20, 1)
        tracemalloc.stop()
    cal = cx.CoinDcxCalendar().build_series(m1, b.DEV_TO)
    with definition.active(z.CALENDAR):
        cal["30M"] = observer_mtf.series_m30(m1, b.DEV_TO)
    hist = MarketHistory(cal, m1, Snapshot("dev", definition.LQ05, "regime-0.2", "dev", "0" * 64, (), {}), PROVIDERS)
    span = (b.DEV_TO - b.DEV_FROM) / (ZONES_AT_CALLS + 1)
    instants = [(b.DEV_FROM + span * (k + 1)).replace(second=0, microsecond=0) for k in range(ZONES_AT_CALLS)]
    for tf in z.ZONE_TFS:
        secs, equal = [], True
        for T in instants:
            ctx = hist.at(T)
            t1 = time.perf_counter()
            got = z.zones_at(ctx, tf.label)
            secs.append(time.perf_counter() - t1)
            equal &= [v.zone for v in got] == full[tf.label].upto(T).zones and all(
                v.events == tuple(e for e in lives[tf.label][v.zone.key].events if e.at <= T) for v in got)
        out["zones_at"][tf.label] = {"calls": len(secs), "mean_s": round(sum(secs) / len(secs), 2),
                                     "max_s": round(max(secs), 2), "equal_to_full_build_upto_t": equal}
    prof = cProfile.Profile()
    prof.enable()
    z.zones_at(hist.at(instants[-1]), "5M")
    prof.disable()
    buf = io.StringIO()
    pstats.Stats(prof, stream=buf).sort_stats("tottime").print_stats(12)
    out["zones_at_5M_profile_tottime"] = buf.getvalue().splitlines()
    return out


def write(det_out: dict, timing: dict, folder: Path = b.OUT) -> tuple[Path, Path]:
    data = b.canonical(det_out)
    sha = hashlib.sha256(data).hexdigest()
    folder.mkdir(parents=True, exist_ok=True)
    path = folder / f"measure_{sha[:12]}.json"
    if path.exists() and path.read_bytes() != data:
        raise b.WriteOnceConflict(f"{path} exists with different content")
    path.write_bytes(data)
    n = 1
    while (folder / f"timing_{sha[:12]}_{n}.json").exists():
        n += 1
    tpath = folder / f"timing_{sha[:12]}_{n}.json"
    tpath.write_text(json.dumps(timing | {"measure_sha256": sha}, indent=1), encoding="utf-8")
    return path, tpath


if __name__ == "__main__":
    m1, ident = b.gated_development()
    det_out, timing = measure(m1, ident)
    sha = hashlib.sha256(b.canonical(det_out)).hexdigest()
    print(json.dumps({"measure_sha256": sha, "timing": {k: v for k, v in timing.items()
                                                        if k != "zones_at_5M_profile_tottime"}}, indent=1))
    if "--write" in sys.argv[1:]:
        print(*write(det_out, timing), sep="\n")
