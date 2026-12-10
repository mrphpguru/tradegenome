"""Multi-timeframe display layer (24_EXECUTION_REFINEMENT_DESIGN.md §A.3, §F): regime-0.3 rows over REGIME_03_TFS and
struct-0.1 structure events over structure_events.TFS, built from the same completed-candle series as the observer and
the live source. One shared builder for three users: the artifact below, the live source (per-timeframe cache) and the
viewer server (replay, in memory).

The artifact is separate and content-addressed next to the lq-0.5 snapshot; the snapshot, its facts and its regime-0.2
rows are never rewritten. Building it is an owner-approved step (D-6):

    python -m bots.tradegenome_sentinel.observer_mtf --write
        → storage/bot-sentinel/observer/<lq02_dataset_id>/mtf_regime-0.3_struct-0.1_<rows sha>.json

Without --write the command only prints the counts and hashes it would write.
"""
from __future__ import annotations

import hashlib
import json
import sys
import time
from datetime import datetime
from pathlib import Path

if __package__ in (None, ""):
    sys.path.insert(0, str(Path(__file__).resolve().parents[2]))

from bots.tradegenome_sentinel import definition  # noqa: E402
from bots.tradegenome_sentinel.data.aggregate import MINUTE, aggregate  # noqa: E402
from bots.tradegenome_sentinel.data.bars import AGGREGATED, UTC, Timeframe  # noqa: E402
from bots.tradegenome_sentinel.data.session_series import HISTORY_START, SessionSeries, build  # noqa: E402
from bots.tradegenome_sentinel.data import daily  # noqa: E402
from bots.tradegenome_sentinel.facts.regime import REGIME_03, REGIME_03_TFS, REGIME_04, REGIME_04_TFS, regime  # noqa: E402
from bots.tradegenome_sentinel.state import structure_events as se  # noqa: E402
from bots.tradegenome_sentinel.state import structure_events_v2 as se2  # noqa: E402

PKG = Path(__file__).resolve().parent
CODE = [PKG / p for p in ("facts/regime.py", "state/swings.py", "state/structure.py", "state/structure_events.py",
                          "data/aggregate.py", "data/session_series.py")]


def ms(t: datetime) -> int:
    return int(t.timestamp() * 1000)


def regime_row(r) -> dict:
    return {"opened_at": r.opened_at.isoformat(), "at": r.at.isoformat(), "at_ms": ms(r.at), "label": r.label,
            "structure": r.structure, "volatility": r.volatility, "atr": None if r.atr is None else str(r.atr)}


# ---- regime-0.4 display extras (72_MTF_BIAS_DAILY_AND_TRADER_VIEW.md §1–§2): 1M / 3M / 1D rows served BESIDE the
# regime-0.3 rows under `regime_x`, with the 1D bars. compute(), the artifact, the loader and the 9-part rotation are
# untouched; the extras have their own resumable scanners, their own check and their own `verification_x`.
X_LABELS = [t.label for t in REGIME_04_TFS] + [daily.LABEL]
DAY_LOOKBACK_MS = 120 * 86_400_000  # 1D rows and bars a viewer day carries (label age, yesterday / last-days ranges)
X_VERIFY_EVERY = 15  # live: one extras part (a full 1M or 3M recomputation) checked every 15th rebuild (was 5; owner 10 Dec 2026
# "every page is slow": py-spy, the extras check was half of gold's CPU after the strategies fix; same pace as Z01_CHECK_EVERY)


def x_header() -> dict:
    return {"regime_x_version": REGIME_04, "regime_x_tfs": list(X_LABELS)}


def day_part(series: dict[Timeframe, SessionSeries]) -> tuple[list[dict], list[dict]]:
    """1D regime-0.4 rows and 1D bars from the 1H series (data/daily.py). Always a full recomputation: ~200 entries."""
    h1 = series[Timeframe.H1]
    if not h1.entries:
        return [], []
    d = daily.series_1d(h1, h1.entries[-1].closes_at)
    return [regime_row(r) for r in regime(d, REGIME_04)], daily.bar_rows(d)


def compute_x(series: dict[Timeframe, SessionSeries], cache: "TfCache | None" = None) -> dict:
    """The full recomputation of the extras (the reference for the live scanners, and what replay serves)."""
    rows, timings = {}, {}
    for tf in REGIME_04_TFS:
        t0 = time.perf_counter()
        fn = lambda s: [regime_row(r) for r in regime(s, REGIME_04)]
        rows[tf.label] = cache.get("regimex:" + tf.label, series[tf], fn)[0] if cache else fn(series[tf])
        timings[tf.label] = round(time.perf_counter() - t0, 3)
    t0 = time.perf_counter()
    rows[daily.LABEL], bars_1d = day_part(series)
    timings[daily.LABEL] = round(time.perf_counter() - t0, 3)
    return {**x_header(), "regime_x": rows, "bars_1d": bars_1d, "timings_x": timings}


def series_m30(m1: dict, end: datetime, start: datetime = HISTORY_START) -> SessionSeries:
    """30M is not in AGGREGATED (the gate, resolution and facts keep their timeframes): aggregated here only."""
    return build(Timeframe.M30, m1, {Timeframe.M30: aggregate(m1, Timeframe.M30)}, end, start=start)


def all_series(m1: dict, end: datetime, start: datetime = HISTORY_START) -> dict[Timeframe, SessionSeries]:
    aggs = {tf: aggregate(m1, tf) for tf in AGGREGATED}
    series = {tf: build(tf, m1, aggs, end, start=start) for tf in (Timeframe.M1, *AGGREGATED)}
    series[Timeframe.M30] = series_m30(m1, end, start)
    return series


def content_key(series: SessionSeries) -> tuple:
    """Identity of a series' content: length, last open, invalid count and a hash over every entry's open time and
    OHLC (R3: a changed or revised bar always changes the key, not only a new or a filled bar)."""
    last = series.entries[-1] if series.entries else None
    digest = hash(tuple((e.opened_at, e.bar.ohlc if e.bar is not None else None) for e in series.entries))
    return (len(series.entries), None if last is None else last.opened_at, len(series.invalid()), digest)


class TfCache:
    """Per-timeframe results, recomputed only when that timeframe's series content changed (content_key): a new
    completed bar, an entry turning valid/invalid, or any revised bar. Unchanged history is never recomputed (D-8)."""

    def __init__(self) -> None:
        self._store: dict[tuple, tuple] = {}

    @staticmethod
    def key(series: SessionSeries) -> tuple:
        return content_key(series)

    def get(self, name: str, series: SessionSeries, fn):
        k = self.key(series)
        hit = self._store.get(name)
        if hit is not None and hit[0] == k:
            return hit[1], True
        value = fn(series)
        self._store[name] = (k, value)
        return value, False


def compute(series: dict[Timeframe, SessionSeries], cache: TfCache | None = None) -> dict:
    """regime-0.3 rows and struct-0.1 events (JSON rows), with per-timeframe timings (seconds) and cache hits; the
    proposed struct-0.2 events beside them under `events_v2` (display only; never in rows_sha256 or the artifact)."""
    timings, hits, regimes, events, events_v2, hits_v2 = {}, [], {}, {}, {}, []
    for tf in REGIME_03_TFS:
        t0 = time.perf_counter()
        fn = lambda s: [regime_row(r) for r in regime(s, REGIME_03)]
        regimes[tf.label], hit = cache.get("regime:" + tf.label, series[tf], fn) if cache else (fn(series[tf]), False)
        timings["regime:" + tf.label] = round(time.perf_counter() - t0, 3)
        if hit:
            hits.append("regime:" + tf.label)
    for tf in se.TFS:
        t0 = time.perf_counter()
        fn = lambda s: [e.to_json() for e in se.classify(s)]
        events[tf.label], hit = cache.get("struct:" + tf.label, series[tf], fn) if cache else (fn(series[tf]), False)
        timings["struct:" + tf.label] = round(time.perf_counter() - t0, 3)
        if hit:
            hits.append("struct:" + tf.label)
    for tf in se.TFS:
        t0 = time.perf_counter()
        fn = lambda s: [e.to_json() for e in se2.classify_v2(s)]
        events_v2[tf.label], hit = cache.get("struct2:" + tf.label, series[tf], fn) if cache else (fn(series[tf]), False)
        timings["struct2:" + tf.label] = round(time.perf_counter() - t0, 3)
        if hit:
            hits_v2.append("struct2:" + tf.label)
    return {"regime_version": REGIME_03, "regime_tfs": [t.label for t in REGIME_03_TFS],
            "struct_version": se.VERSION, "struct_tfs": [t.label for t in se.TFS],
            "regime": regimes, "events": events, "timings": timings, "cache_hits": hits, **v2_header(),
            "events_v2": events_v2, "cache_hits_v2": hits_v2}


def v2_header() -> dict:
    return {"struct_v2_version": se2.VERSION, "struct_v2_atr_m": str(se2.INTERNAL_ATR_M)}


# Output of a full recomputation is verified by construction (it IS the reference).
FULL_VERIFICATION = {"mode": "full", "healthy": None, "disabled_reason": None, "parts": {}}

RESUMABLE = True  # kill switch for the live source: False = the full-recompute path (TfCache) only


class ResumableStore:
    """The live source's resumable path (state/resumable.py): one ResumableTf per timeframe, same output shape as
    compute(). `keep_from_ms` (per timeframe label) bounds what is kept to what live can serve; `trusted_until` is the
    gated end (only entries closing at or before it are fingerprinted once — see ResumableTf).

    Verification compares kept rows with a fresh full recomputation of one PART (regime of a timeframe, or the
    structure events of a timeframe): `verify()` checks every part, `verify_part()` one. The first difference — or any
    exception in the resumable path — calls `disable()`: the store stops being healthy for good and the caller serves the
    full recomputation from that rebuild on."""

    def __init__(self, keep_from_ms: dict[str, int] | None = None, trusted_until: datetime | None = None) -> None:
        from bots.tradegenome_sentinel.state.resumable import ResumableTf
        tfs = sorted({*REGIME_03_TFS, *se.TFS}, key=lambda t: t.minutes)
        self.tfs = {tf: ResumableTf(tf.label, tf in se.TFS, tf in REGIME_03_TFS,
                                    keep_from_ms=(keep_from_ms or {}).get(tf.label), trusted_until=trusted_until,
                                    to_regime=regime_row, events_v2=tf in se.TFS) for tf in tfs}
        self.parts = [("regime", tf) for tf in REGIME_03_TFS] + [("struct", tf) for tf in se.TFS]
        # struct-0.2 (proposed) is verified the same way but in its own rotation and status, so the struct-0.1 parts,
        # their rotation and their status are exactly what they were
        self.parts_v2 = [("struct2", tf) for tf in se.TFS]
        self._next_v2 = 0
        self.healthy, self.disabled_reason, self.verifications, self.mismatches = True, None, 0, []
        # per part: when it was last found equal to a fresh full recomputation, on which rebuild, and up to which data
        # time (`asof_ms`: rows confirmed at or before it are verified). A rollback re-scans rows, so it lowers asof_ms.
        self.verified: dict[str, dict] = {}
        self.rebuild = 0
        self._next = 0
        # regime-0.4 extras: regime-only scanners for 1M / 3M (the 1D rows are a full recomputation every time)
        self.xtfs = {tf: ResumableTf(tf.label, False, True, keep_from_ms=(keep_from_ms or {}).get(tf.label),
                                     trusted_until=trusted_until, to_regime=regime_row) for tf in REGIME_04_TFS}
        self.parts_x = [("regimex", tf) for tf in REGIME_04_TFS]
        self._next_x, self.x_rebuild, self.x_checked_all = 0, 0, False
        self.x_healthy, self.x_disabled_reason, self.x_verified = True, None, {}

    @property
    def verified_at(self) -> dict[str, str]:
        return {k: v["at"] for k, v in self.verified.items()}

    def status(self) -> dict:
        """Per part: `verified_now` (compared equal on this rebuild), `resumable_unverified` (resumable rows newer than
        the last check; `verified_asof_ms` says up to where rows were checked) or `never_verified`."""
        def states(parts):
            out = {}
            for part in parts:
                name = self.part_name(part)
                v = self.verified.get(name)
                if v is None:
                    out[name] = {"state": "never_verified", "verified_asof_ms": None, "verified_at": None,
                                 "rebuilds_ago": None}
                else:
                    ago = self.rebuild - v["rebuild"]
                    out[name] = {"state": "verified_now" if ago == 0 and v["asof_ms"] == v["series_end_ms"] else
                                 "resumable_unverified", "verified_asof_ms": v["asof_ms"], "verified_at": v["at"],
                                 "rebuilds_ago": ago}
            return out
        return {"mode": "resumable", "healthy": self.healthy, "disabled_reason": self.disabled_reason,
                "rotation_parts": len(self.parts), "parts": states(self.parts), "parts_v2": states(self.parts_v2)}

    def compute(self, series: dict[Timeframe, SessionSeries]) -> dict:
        timings = {}
        self.rebuild += 1
        for tf, r in self.tfs.items():
            t0 = time.perf_counter()
            info = r.update(series[tf])
            if info["rolled_back_to"] is not None:  # rows from the first re-scanned entry on are no longer verified
                entries = series[tf].entries
                mark = (ms(entries[info["rolled_back_to"]].closes_at) - 1) if info["rolled_back_to"] < len(entries) else None
                for kind in ("regime", "struct", "struct2"):
                    v = self.verified.get(f"{kind}:{tf.label}")
                    if v is not None and mark is not None:
                        v["asof_ms"] = min(v["asof_ms"], mark)
            timings[tf.label] = round(time.perf_counter() - t0, 3)
        return {"regime_version": REGIME_03, "regime_tfs": [t.label for t in REGIME_03_TFS],
                "struct_version": se.VERSION, "struct_tfs": [t.label for t in se.TFS],
                "regime": {tf.label: list(self.tfs[tf].regime_rows) for tf in REGIME_03_TFS},
                "events": {tf.label: list(self.tfs[tf].event_rows) for tf in se.TFS},
                "timings": timings, "cache_hits": [], "mode": "resumable",
                "stats": {tf.label: dict(r.stats) for tf, r in self.tfs.items()}, **v2_header(),
                "events_v2": {tf.label: list(self.tfs[tf].event_rows_v2) for tf in se.TFS}, "cache_hits_v2": []}

    def compute_x(self, series: dict[Timeframe, SessionSeries]) -> dict:
        timings = {}
        self.x_rebuild += 1
        for tf, r in self.xtfs.items():
            t0 = time.perf_counter()
            info = r.update(series[tf])
            v = self.x_verified.get(tf.label)
            if info["rolled_back_to"] is not None and v is not None:
                entries = series[tf].entries
                if info["rolled_back_to"] < len(entries):
                    v["asof_ms"] = min(v["asof_ms"], ms(entries[info["rolled_back_to"]].closes_at) - 1)
            timings[tf.label] = round(time.perf_counter() - t0, 3)
        t0 = time.perf_counter()
        day_rows, bars_1d = day_part(series)
        timings[daily.LABEL] = round(time.perf_counter() - t0, 3)
        return {**x_header(), "regime_x": {**{tf.label: list(r.regime_rows) for tf, r in self.xtfs.items()},
                                           daily.LABEL: day_rows}, "bars_1d": bars_1d, "timings_x": timings}

    def verify_x(self, series: dict[Timeframe, SessionSeries], tf: Timeframe) -> bool:
        r = self.xtfs[tf]
        rows = [regime_row(x) for x in regime(series[tf], REGIME_04)]
        if r.keep_from_ms is not None:
            rows = [x for x in rows if x["at_ms"] >= r.keep_from_ms]
        ok = rows == r.regime_rows
        if ok:
            end = ms(series[tf].entries[-1].closes_at) if series[tf].entries else 0
            self.x_verified[tf.label] = {"at": datetime.now(UTC).isoformat(), "rebuild": self.x_rebuild, "asof_ms": end,
                                         "series_end_ms": end}
        else:
            self.disable_x(f"mismatch regime:{tf.label}")
        return ok

    def check_x(self, series: dict[Timeframe, SessionSeries]) -> str | None:
        """Every extras part on the first build, then one part every X_VERIFY_EVERY rebuilds. Returns what was checked."""
        if not self.x_checked_all:
            self.x_checked_all = True
            for tf in REGIME_04_TFS:
                if not self.verify_x(series, tf):
                    break
            return "all extras"
        if self.x_rebuild % X_VERIFY_EVERY:
            return None
        tf = REGIME_04_TFS[self._next_x % len(REGIME_04_TFS)]
        self._next_x += 1
        self.verify_x(series, tf)
        return "regime:" + tf.label

    def disable_x(self, reason: str) -> None:
        self.x_healthy, self.x_disabled_reason = False, reason

    def status_x(self) -> dict:
        parts = {}
        for tf in REGIME_04_TFS:
            v = self.x_verified.get(tf.label)
            parts["regime:" + tf.label] = ({"state": "never_verified", "verified_asof_ms": None, "verified_at": None,
                                             "rebuilds_ago": None} if v is None else
                                            {"state": "verified_now" if v["rebuild"] == self.x_rebuild and
                                             v["asof_ms"] == v["series_end_ms"] else "resumable_unverified",
                                             "verified_asof_ms": v["asof_ms"], "verified_at": v["at"],
                                             "rebuilds_ago": self.x_rebuild - v["rebuild"]})
        return {"mode": "resumable", "healthy": self.x_healthy, "disabled_reason": self.x_disabled_reason, "parts": parts}

    @staticmethod
    def part_name(part) -> str:
        return f"{part[0]}:{part[1].label}"

    def _full_part(self, series, part) -> list[dict]:
        kind, tf = part
        if kind == "regime":
            return [regime_row(r) for r in regime(series[tf], REGIME_03)]
        if kind == "struct2":
            return [e.to_json() for e in se2.classify_v2(series[tf])]
        return [e.to_json() for e in se.classify(series[tf])]

    def verify_part(self, series: dict[Timeframe, SessionSeries], part, full_rows: list[dict] | None = None) -> bool:
        kind, tf = part
        r = self.tfs[tf]
        rows = self._full_part(series, part) if full_rows is None else full_rows
        if r.keep_from_ms is not None:
            rows = [x for x in rows if x["at_ms"] >= r.keep_from_ms]
        ok = rows == {"regime": r.regime_rows, "struct": r.event_rows, "struct2": r.event_rows_v2}[kind]
        self.verifications += 1
        if ok:
            end = ms(series[tf].entries[-1].closes_at) if series[tf].entries else 0
            self.verified[self.part_name(part)] = {"at": datetime.now(UTC).isoformat(), "rebuild": self.rebuild,
                                                   "asof_ms": end, "series_end_ms": end}
        else:
            self.disable("mismatch " + self.part_name(part), [self.part_name(part)])
        return ok

    def next_part(self):
        part = self.parts[self._next % len(self.parts)]
        self._next += 1
        return part

    def verify(self, series: dict[Timeframe, SessionSeries], full: dict | None = None) -> tuple[list[str], dict]:
        full = full or compute(series)
        bad = [self.part_name(p) for p in self.parts
               if not self.verify_part(series, p, full["regime" if p[0] == "regime" else "events"][p[1].label])]
        return bad, full

    def next_part_v2(self):
        part = self.parts_v2[self._next_v2 % len(self.parts_v2)]
        self._next_v2 += 1
        return part

    def verify_v2(self, series: dict[Timeframe, SessionSeries], full: dict | None = None) -> tuple[list[str], dict]:
        full = full or compute(series)
        bad = [self.part_name(p) for p in self.parts_v2 if not self.verify_part(series, p, full["events_v2"][p[1].label])]
        return bad, full

    def disable(self, reason: str, parts: list[str] | None = None) -> None:
        self.healthy, self.disabled_reason = False, reason
        self.mismatches = sorted(set(self.mismatches) | set(parts or []))


def view(mtf: dict, start_ms: int, end_ms: int, lookback_ms: dict[str, int]) -> dict:
    """The rows a viewer day needs: regime rows and events closed within [start - lookback(tf), end]."""
    lo = lambda tf: start_ms - lookback_ms.get(tf, 0)
    out = {"regime_version": mtf["regime_version"], "struct_version": mtf["struct_version"],
           "regime_tfs": mtf["regime_tfs"], "struct_tfs": mtf["struct_tfs"],
           "regime": {tf: [r for r in rows if lo(tf) <= r["at_ms"] <= end_ms] for tf, rows in mtf["regime"].items()},
           "events": {tf: [e for e in rows if lo(tf) <= e["at_ms"] <= end_ms] for tf, rows in mtf["events"].items()},
           "verification": mtf.get("verification", FULL_VERIFICATION)}
    if "regime_x" in mtf:
        look = {daily.LABEL: DAY_LOOKBACK_MS, **lookback_ms}
        lox = lambda tf: start_ms - look.get(tf, 0)
        out.update({**x_header(), "verification_x": mtf.get("verification_x", FULL_VERIFICATION),
                    "regime_x": {tf: [r for r in rows if lox(tf) <= r["at_ms"] <= end_ms] for tf, rows in mtf["regime_x"].items()},
                    "bars_1d": [b for b in mtf.get("bars_1d", []) if lox(daily.LABEL) <= b["ct"] * 1000 <= end_ms]})
    if "events_v2" in mtf:
        out.update({"struct_v2_version": mtf["struct_v2_version"], "struct_v2_atr_m": mtf["struct_v2_atr_m"],
                    "events_v2": {tf: [e for e in rows if lo(tf) <= e["at_ms"] <= end_ms]
                                  for tf, rows in mtf["events_v2"].items()}})
    return out


def rows_sha256(mtf: dict) -> str:
    body = {"regime": mtf["regime"], "events": mtf["events"]}
    return hashlib.sha256(json.dumps(body, sort_keys=True).encode()).hexdigest()


def artifact(now: datetime | None = None) -> dict:
    from bots.tradegenome_sentinel import observer
    from bots.tradegenome_sentinel.data import gate
    from bots.tradegenome_sentinel.data.gate_lq02 import identity
    from bots.tradegenome_sentinel.data.identity import file_identity
    from bots.tradegenome_sentinel.data.loader import load_cache

    m1 = load_cache(gate.CACHE_1M, Timeframe.M1)
    mtf = compute(all_series(m1.bars, m1.last + MINUTE))
    ident = identity({"DQ-1": {"dataset_id": gate.dataset_id([gate.CACHE_1M, gate.CACHE_15M]),
                               "files": [file_identity(p).__dict__ for p in (gate.CACHE_1M, gate.CACHE_15M)]}})
    return {"identity": ident, "definition": definition.current(), "regime_version": mtf["regime_version"],
            "struct_version": mtf["struct_version"], "regime_tfs": mtf["regime_tfs"], "struct_tfs": mtf["struct_tfs"],
            "parameters": {"swing_k": se.SWING_K, "fail_window": se.FAIL_WINDOW, "mss": "transition_confirmed (D-2)"},
            "code_sha256": {p.relative_to(PKG).as_posix(): hashlib.sha256(p.read_bytes()).hexdigest() for p in CODE},
            "built_at": (now or datetime.now(UTC)).isoformat(), "observer_dir": str(observer.OBSERVER_DIR),
            "counts": {"regime": {k: len(v) for k, v in mtf["regime"].items()},
                       "events": {k: len(v) for k, v in mtf["events"].items()}},
            "rows_sha256": rows_sha256(mtf), "regime": mtf["regime"], "events": mtf["events"]}


def write(body: dict, folder: Path) -> Path:
    folder.mkdir(parents=True, exist_ok=True)
    path = folder / f"mtf_{body['regime_version']}_{body['struct_version']}_{body['rows_sha256'][:12]}.json"
    if not path.exists():  # content-addressed: the same rows are never rewritten
        path.write_text(json.dumps(body, default=str), encoding="utf-8")
    return path


if __name__ == "__main__":
    with definition.active(definition.LQ05):
        b = artifact()
        summary = {k: b[k] for k in ("definition", "regime_version", "struct_version", "counts", "rows_sha256")}
        if "--write" in sys.argv[1:]:
            from bots.tradegenome_sentinel import observer
            print(write(b, observer.OBSERVER_DIR / b["identity"]["lq02_dataset_id"]))
        else:
            print(json.dumps(summary, indent=1))
