"""regime-0.3 + struct-0.1 layer (24_EXECUTION_REFINEMENT_DESIGN.md; Gate 5 decisions D-2, D-4, D-5, D-6, D-8):
the structure-event classifier's invariants on irregular data, point-in-time behaviour, the per-timeframe cache, the
shared builder and its content-addressed artifact, and the idempotent loader — the loader against an in-memory fake
connection only (no database is touched by these tests)."""
from __future__ import annotations

import copy
import json
from datetime import timedelta
from decimal import Decimal

import pytest

from bots.tradegenome_sentinel import definition, observer_mtf
from bots.tradegenome_sentinel.data.bars import Bar, Timeframe
from bots.tradegenome_sentinel.data.session_series import Entry, SessionSeries
from bots.tradegenome_sentinel.facts.regime import REGIME_02, REGIME_03, regime
from bots.tradegenome_sentinel.state import structure_events as se
from bots.tradegenome_sentinel.state.structure import (BEARISH, BULLISH, DOWN, TRANSITION_DOWN, TRANSITION_UP, UP,
                                                       structure)
from bots.tradegenome_sentinel.store import mtf_load
from bots.tradegenome_sentinel.store.observer_load import Conflict, SnapshotInvalid
from bots.tradegenome_sentinel.tests.test_sentinel_facts import M, noisy, series_from, utc

START, END = utc(2026, 4, 13, 0, 0), utc(2026, 4, 16, 0, 0)
BREAKS = (se.BOS, se.CHOCH, se.MSS)


@pytest.fixture(scope="module")
def market():
    data = noisy(START, END)
    with definition.active(definition.LQ05):
        series = series_from(data, START, END)
        series[Timeframe.M30] = observer_mtf.series_m30(data, END, START)
    return data, series


# ---- classifier invariants ----------------------------------------------------------------------------------------

@pytest.mark.parametrize("tf", [Timeframe.M1, Timeframe.M3, Timeframe.M5])
def test_every_production_break_is_labelled_once_and_nothing_else_is_a_break(market, tf):
    s = market[1][tf]
    raw = [(e.at, e.kind) for e in structure(s).events if e.kind in (UP, DOWN)]
    ev = se.classify(s)
    labelled = [(e.confirmed_at, e.direction) for e in ev if e.label in BREAKS]
    assert labelled == raw and len(raw) > 30
    assert all(e.status == "confirmed" and e.tf == tf.label for e in ev)
    assert all(e.formed_at + tf.delta == e.confirmed_at for e in ev)


@pytest.mark.parametrize("tf", [Timeframe.M1, Timeframe.M3])
def test_labels_follow_the_definition_table_and_mss_is_the_second_break_after_a_choch(market, tf):
    ev = [e for e in se.classify(market[1][tf]) if e.label in BREAKS + ("reset", "ambiguous")]
    mss = 0
    for i, e in enumerate(ev):
        if e.label not in BREAKS:
            continue
        before = e.state_before
        if len(before) == 1:
            s = next(iter(before))
            if e.label == se.MSS:
                mss += 1
                assert s == (TRANSITION_UP if e.direction == UP else TRANSITION_DOWN) and e.qualifier == se.CONFIRMED_TRANSITION
                prev = ev[i - 1]  # D-2: the break right before an MSS is the CHoCH in the same direction
                assert prev.label == se.CHOCH and prev.direction == e.direction
            elif e.label == se.CHOCH:
                assert s == (BEARISH if e.direction == UP else BULLISH)
            else:
                assert e.qualifier in (None, se.FAILED_CHOCH, se.INITIAL)
        else:
            assert e.label != se.MSS and e.qualifier in (None, se.INITIAL)
    assert mss > 3


@pytest.mark.parametrize("tf", [Timeframe.M1, Timeframe.M3])
def test_attempts_and_level_closes_are_not_breaks_and_failed_breaks_follow_d4(market, tf):
    s = market[1][tf]
    bars = {e.closes_at: e.bar for e in s.entries if e.valid}
    index = {e.closes_at: i for i, e in enumerate(s.entries)}
    ev = se.classify(s)
    breaks = {(e.ref_opened_at, e.direction): e for e in ev if e.label in BREAKS}
    seen_failed = set()
    counts = {se.ATTEMPT: 0, se.CLOSE_AT_LEVEL: 0, se.BREAK_FAILED: 0}
    for e in ev:
        b = bars.get(e.confirmed_at)
        if e.label == se.ATTEMPT:
            counts[e.label] += 1
            if e.direction == UP:
                assert b.high > e.ref_price > b.close
            else:
                assert b.low < e.ref_price < b.close
            assert (e.ref_opened_at, e.direction) not in breaks or breaks[(e.ref_opened_at, e.direction)].confirmed_at > e.confirmed_at
        elif e.label == se.CLOSE_AT_LEVEL:
            counts[e.label] += 1
            assert b.close == e.ref_price
        elif e.label == se.BREAK_FAILED:
            counts[e.label] += 1
            br = breaks[(e.ref_opened_at, e.direction)]
            assert 1 <= index[e.confirmed_at] - index[br.confirmed_at] <= se.FAIL_WINDOW
            assert (b.close < e.ref_price) if e.direction == UP else (b.close > e.ref_price)
            assert (e.ref_opened_at, e.direction) not in seen_failed  # once per break
            seen_failed.add((e.ref_opened_at, e.direction))
    assert counts[se.ATTEMPT] > 10 and counts[se.BREAK_FAILED] > 5


@pytest.mark.parametrize("tf", [Timeframe.M1, Timeframe.M3])
def test_events_are_point_in_time(market, tf):
    data, full_series = market
    full = se.classify(full_series[tf])
    for cut in (utc(2026, 4, 13, 9, 7), utc(2026, 4, 14, 16, 41), utc(2026, 4, 15, 3, 0)):
        with definition.active(definition.LQ05):
            short = series_from({t: b for t, b in data.items() if t + M <= cut}, START, cut)[tf]
        assert se.classify(short) == [e for e in full if e.confirmed_at <= cut], (tf, cut)


def test_a_missing_minute_gives_a_reset_and_no_reference_survives_it(market):
    data = market[0]
    hole = utc(2026, 4, 14, 9, 4)
    with definition.active(definition.LQ05):
        s = series_from({t: b for t, b in data.items() if t != hole}, START, END)[Timeframe.M3]
    ev = se.classify(s)
    resets = [e for e in ev if e.label == "reset"]
    assert [r.formed_at for r in resets] == [utc(2026, 4, 14, 9, 3)]
    after = [e for e in ev if e.confirmed_at > resets[0].confirmed_at and e.ref_opened_at is not None]
    assert after and all(e.ref_opened_at > resets[0].formed_at for e in after)


def test_duplicate_events_never_occur(market):
    for tf in (Timeframe.M1, Timeframe.M3):
        ev = se.classify(market[1][tf])
        keys = [(e.label, e.direction, e.ref_opened_at, e.confirmed_at) for e in ev]
        assert len(keys) == len(set(keys))


def test_provisional_swings_only_at_the_unfinished_edge():
    rows = [(1, 2, 1, 1), (1, 3, 1, 2), (2, 5, 1.5, 4), (4, 4.5, 2, 3)]  # bar 2: high pivot candidate only
    out = []
    t0 = utc(2026, 4, 14, 8, 0)
    for i, (o, h, lo, c) in enumerate(rows):
        t = t0 + M * i
        out.append(Entry(Timeframe.M1, t, Bar(Timeframe.M1, t, *(Decimal(str(x)) for x in (o, h, lo, c)), Decimal(1))))
    s = SessionSeries(Timeframe.M1, out)
    prov = se.provisional_swings(s)
    assert [(p.kind, p.opened_at, p.bars_after, p.status) for p in prov] == [("high", t0 + M * 2, 1, "provisional")]
    assert not [e for e in se.classify(s) if e.ref_opened_at == t0 + M * 2]


# ---- builder, cache, view -----------------------------------------------------------------------------------------

def test_compute_gives_regime_03_equal_to_regime_02_and_the_approved_coverage(market):
    s = market[1]
    with definition.active(definition.LQ05):
        out = observer_mtf.compute(s)
        for tf in (Timeframe.H4, Timeframe.H1, Timeframe.M15):
            assert out["regime"][tf.label] == [observer_mtf.regime_row(r) for r in regime(s[tf], REGIME_02)]
    assert out["regime_version"] == REGIME_03 and sorted(out["regime"]) == sorted(["4H", "1H", "30M", "15M", "5M"])
    assert sorted(out["events"]) == sorted(["1M", "3M", "5M", "15M"])
    assert out["regime"]["30M"] and all(r["opened_at"][14:16] in ("00", "30") for r in out["regime"]["30M"])


def test_30m_bars_are_the_complete_epoch_aligned_merge_of_1m(market):
    data, s = market
    for e in s[Timeframe.M30].entries[:50]:
        if not e.valid:
            continue
        mins = [data[e.opened_at + M * k] for k in range(30)]
        assert (e.bar.open, e.bar.high, e.bar.low, e.bar.close) == (
            mins[0].open, max(m.high for m in mins), min(m.low for m in mins), mins[-1].close)


def test_cache_returns_identical_rows_and_recomputes_only_changed_timeframes(market):
    data, s = market
    cache = observer_mtf.TfCache()
    with definition.active(definition.LQ05):
        first = observer_mtf.compute(s, cache)
        again = observer_mtf.compute(s, cache)
        assert again["regime"] == first["regime"] and again["events"] == first["events"]
        assert sorted(again["cache_hits"]) == sorted([f"regime:{t}" for t in ("5M", "15M", "30M", "1H", "4H")] +
                                                     [f"struct:{t}" for t in ("1M", "3M", "5M", "15M")])
        later = END + timedelta(minutes=1)
        grown = series_from({**data, **noisy(END, later)}, START, later)
        grown[Timeframe.M30] = s[Timeframe.M30]
        third = observer_mtf.compute(grown, cache)
    assert "struct:1M" not in third["cache_hits"] and "regime:4H" in third["cache_hits"]
    fresh = observer_mtf.compute(grown)
    assert third["events"] == fresh["events"] and third["regime"] == fresh["regime"]  # cached == recomputed


def test_view_filters_by_time_and_per_timeframe_lookback(market):
    with definition.active(definition.LQ05):
        out = observer_mtf.compute(market[1])
    lo, hi = int(utc(2026, 4, 14).timestamp() * 1000), int(utc(2026, 4, 15).timestamp() * 1000)
    v = observer_mtf.view(out, lo, hi, {"1M": 3_600_000})
    assert v["events"]["1M"] and all(lo - 3_600_000 <= e["at_ms"] <= hi for e in v["events"]["1M"])
    assert all(lo <= e["at_ms"] <= hi for e in v["events"]["3M"])


def test_artifact_write_is_content_addressed_and_never_overwrites(tmp_path, market):
    with definition.active(definition.LQ05):
        out = observer_mtf.compute(market[1])
    body = {"regime_version": out["regime_version"], "struct_version": out["struct_version"], "regime": out["regime"],
            "events": out["events"], "rows_sha256": observer_mtf.rows_sha256(out)}
    p = observer_mtf.write(body, tmp_path)
    assert p.name == f"mtf_regime-0.3_struct-0.1_{body['rows_sha256'][:12]}.json"
    stamp = p.stat().st_mtime_ns
    assert observer_mtf.write({**body, "regime": {}}, tmp_path) == p and p.stat().st_mtime_ns == stamp


def test_ddl_0019_is_one_additive_create_table_matching_the_loader():
    """Gate 6B: 0019 is in ddl/ as one CREATE TABLE (no ALTER / DROP / data change), and its columns and unique key
    are exactly the ones store/mtf_load.py inserts and deduplicates on."""
    import re
    root = observer_mtf.PKG.parents[1] / "database" / "sentinel"
    assert not (root / "ddl_proposed").exists()
    sql = (root / "ddl" / "0019_sentinel_structure_events.sql").read_text(encoding="utf-8")
    assert ";\n" not in sql and sql.startswith("CREATE TABLE sentinel_structure_events (")
    assert not re.search(r"\b(drop|alter|truncate|delete|update|rename|replace|insert)\b", sql, re.I)
    key = re.search(r"UNIQUE KEY sentinel_structure_events_identity \(([^)]*)\)", sql).group(1).replace(" ", "")
    assert key == "dataset_id,version,tf,label,direction,ref_opened_at_ms,confirmed_at_ms"
    src = (observer_mtf.PKG / "store" / "mtf_load.py").read_text(encoding="utf-8")
    cols = re.search(r"INSERT INTO sentinel_structure_events \(([^)]*)\)", src.replace('"\n', "").replace('                      "', "")).group(1)
    for col in [c.strip() for c in cols.split(",")]:
        assert re.search(rf"^\s+{col} ", sql, re.M), col


# ---- loader (fake connection; no database) ------------------------------------------------------------------------

def artifact_body(out):
    body = {"identity": {"lq02_dataset_id": "ds"}, "regime_version": out["regime_version"],
            "struct_version": out["struct_version"], "regime": out["regime"], "events": out["events"],
            "counts": {"regime": {k: len(v) for k, v in out["regime"].items()},
                       "events": {k: len(v) for k, v in out["events"].items()}}}
    body["rows_sha256"] = mtf_load.rows_sha256(body)
    return body


class FakeDb:
    """Just enough of the three statements mtf_load issues, with commit / rollback."""

    def __init__(self, regime02=(), events_table=True, ledger_0019=True, fail_on=None):
        self.datasets = {"ds": 7}
        self.regime = {(7, "regime-0.2", r["tf"], r["opened_at_ms"]): r for r in regime02}
        self.events = {}
        self._pending = None
        self.events_table, self.ledger_0019, self.fail_on = events_table, ledger_0019, fail_on
        self.statements = []

    def cursor(self):
        return FakeCursor(self)

    def commit(self):
        if self._pending:
            self.regime.update(self._pending[0])
            self.events.update(self._pending[1])
        self._pending = None

    def rollback(self):
        self._pending = None


class FakeCursor:
    def __init__(self, db):
        self.db, self.rows = db, []

    def execute(self, sql, args):
        import pymysql
        self.db.statements.append(sql)
        if self.db.fail_on and self.db.fail_on in sql:  # an unrelated database error, as MySQL would raise it
            raise pymysql.err.OperationalError(2013, "Lost connection to MySQL server during query")
        if "FROM sentinel_structure_events" in sql and not self.db.events_table:
            raise pymysql.err.ProgrammingError(1146, "Table 'tradegenome.sentinel_structure_events' doesn't exist")
        if sql.startswith("SELECT COUNT(*) FROM information_schema.tables"):
            self.rows = [(1 if self.db.events_table else 0,)]
        elif sql.startswith("SELECT COUNT(*) FROM sentinel_schema_migrations"):
            self.rows = [(1 if self.db.ledger_0019 else 0,)]
        elif sql.startswith("SELECT id FROM sentinel_datasets"):
            self.rows = [(self.db.datasets[args[0]],)] if args[0] in self.db.datasets else []
        elif sql.startswith("SELECT tf, opened_at_ms"):
            self.rows = [(r["tf"], r["opened_at_ms"], r["at_ms"], r["label"], r["structure"], r["volatility"],
                          None if r["atr"] is None else str(r["atr"]))
                         for (d, v, _, _), r in self.db.regime.items() if (d, v) == tuple(args)]
        elif sql.startswith("SELECT tf, label, direction"):
            self.rows = [(*k[2:], *v) for k, v in self.db.events.items() if k[:2] == tuple(args)]
        else:
            raise AssertionError(sql)

    def executemany(self, sql, rows):
        pend = self.db._pending or ({}, {})
        if "sentinel_regime_labels" in sql:
            for r in rows:
                pend[0][(r[0], r[1], r[2], r[3])] = {"tf": r[2], "opened_at_ms": r[3], "at_ms": r[4], "label": r[5],
                                                     "structure": r[6], "volatility": r[7], "atr": r[8]}
        else:
            for r in rows:
                key = (r[0], r[1], r[2], r[3], r[4], r[6], r[9])
                pend[1][key] = (r[5], r[7], r[8], r[10], r[11])
        self.db._pending = pend

    def fetchone(self):
        return self.rows[0] if self.rows else None

    def fetchall(self):
        return self.rows

    def close(self):
        pass


@pytest.fixture(scope="module")
def small():
    start, end = utc(2026, 4, 14, 6, 0), utc(2026, 4, 14, 14, 0)
    data = noisy(start, end)
    with definition.active(definition.LQ05):
        s = series_from(data, start, end)
        s[Timeframe.M30] = observer_mtf.series_m30(data, end, start)
        return observer_mtf.compute(s)


def test_loader_verifies_before_writing(small):
    body = artifact_body(small)
    mtf_load.verify(body)
    bad = copy.deepcopy(body)
    bad["events"]["1M"][0]["label"] = "MSS"
    with pytest.raises(SnapshotInvalid, match="rows_sha256"):
        mtf_load.verify(bad)
    dup = copy.deepcopy(body)
    dup["events"]["1M"].append(dup["events"]["1M"][0])
    dup["counts"]["events"]["1M"] += 1
    dup["rows_sha256"] = mtf_load.rows_sha256(dup)
    with pytest.raises(SnapshotInvalid, match="duplicate"):
        mtf_load.verify(dup)


def test_loader_is_idempotent_and_stops_on_conflicts(tmp_path, small):
    from bots.tradegenome_sentinel.store.observer_load import regime_row
    body = artifact_body(small)
    path = tmp_path / "a.json"
    path.write_text(json.dumps(body), encoding="utf-8")
    base = [regime_row(tf, r) for tf in ("4H", "1H", "15M") for r in body["regime"][tf]]
    db = FakeDb(base)
    plan = mtf_load.plan(db, body)
    assert plan["regime_to_insert"] == sum(len(v) for v in body["regime"].values())
    assert plan["events_to_insert"] == sum(len(v) for v in body["events"].values()) and not db.events  # plan writes nothing
    first = mtf_load.load(db, path)
    second = mtf_load.load(db, path)
    assert first["events_inserted"] == plan["events_to_insert"] and second["events_inserted"] == 0
    assert second["regime_inserted"] == 0 and second["events_existing"] == plan["events_to_insert"]
    changed = copy.deepcopy(body)
    changed["events"]["1M"][0]["state_after"] = ["BEARISH", "BULLISH"]
    changed["rows_sha256"] = mtf_load.rows_sha256(changed)
    p2 = tmp_path / "b.json"
    p2.write_text(json.dumps(changed), encoding="utf-8")
    before = dict(db.events)
    with pytest.raises(Conflict, match="different content"):
        mtf_load.load(db, p2)
    assert db.events == before  # rolled back


def test_loader_refuses_a_regime_03_that_differs_from_loaded_regime_02_and_a_missing_dataset(small):
    from bots.tradegenome_sentinel.store.observer_load import regime_row
    body = artifact_body(small)
    base = [regime_row(tf, r) for tf in ("4H", "1H", "15M") for r in body["regime"][tf]]
    base[0] = {**base[0], "label": "ranging" if base[0]["label"] != "ranging" else "trending_up"}
    with pytest.raises(Conflict, match="differs from the loaded regime-0.2"):
        mtf_load.plan(FakeDb(base), body)
    nodb = FakeDb()
    nodb.datasets = {}
    with pytest.raises(Conflict, match="not loaded"):
        mtf_load.plan(nodb, body)


def test_r2_loader_refuses_when_the_regime_02_baseline_is_not_loaded(small):
    body = artifact_body(small)
    with pytest.raises(Conflict, match="regime-0.2 4H rows are not loaded"):
        mtf_load.plan(FakeDb(), body)  # dataset present, no regime-0.2 rows: refuse, never skip the equality proof


def test_r5_no_unused_timeframe_constant():
    assert not hasattr(observer_mtf, "TFS")


# ---- Gate 6C: read-only plan before migration 0019 ------------------------------------------------------------------

def _baseline(body):
    from bots.tradegenome_sentinel.store.observer_load import regime_row
    return [regime_row(tf, r) for tf in ("4H", "1H", "15M") for r in body["regime"][tf]]


def test_plan_works_while_0019_is_pending_and_states_its_assumption(small):
    body = artifact_body(small)
    db = FakeDb(_baseline(body), events_table=False, ledger_0019=False)
    out = mtf_load.plan(db, body)
    assert out["structure_events_table"] == "pending" and len(out["assumptions"]) == 1
    assert "migration 0019_sentinel_structure_events.sql is pending" in out["assumptions"][0]
    assert out["events_to_insert"] == sum(len(v) for v in body["events"].values())
    assert out["events_to_insert_by_tf"] == {tf: len(v) for tf, v in sorted(body["events"].items()) if v}
    assert out["regime_to_insert"] == sum(len(v) for v in body["regime"].values())
    assert (out["updates"], out["duplicate_identities"], out["conflicts"]) == (0, 0, 0)
    assert all(s.lstrip().upper().startswith("SELECT") for s in db.statements)  # read-only
    assert not any("FROM sentinel_structure_events" in s for s in db.statements)  # the absent table is never queried
    assert not db.events and db._pending is None


def test_plan_on_the_normal_path_has_no_assumption(small):
    body = artifact_body(small)
    out = mtf_load.plan(FakeDb(_baseline(body)), body)
    assert out["structure_events_table"] == "present" and out["assumptions"] == []


def test_missing_table_with_0019_recorded_as_applied_is_refused(small):
    body = artifact_body(small)
    with pytest.raises(Conflict, match="applied_but_objects_missing"):
        mtf_load.plan(FakeDb(_baseline(body), events_table=False, ledger_0019=True), body)


def test_missing_table_without_the_0019_ddl_file_is_refused(small, tmp_path, monkeypatch):
    body = artifact_body(small)
    monkeypatch.setattr(mtf_load, "DDL_DIR", tmp_path)
    with pytest.raises(Conflict, match="not a pending migration"):
        mtf_load.plan(FakeDb(_baseline(body), events_table=False, ledger_0019=False), body)


@pytest.mark.parametrize("where", ["FROM sentinel_regime_labels", "FROM sentinel_datasets", "information_schema"])
def test_unrelated_database_errors_are_not_suppressed(small, where):
    import pymysql
    body = artifact_body(small)
    with pytest.raises(pymysql.err.OperationalError, match="Lost connection"):
        mtf_load.plan(FakeDb(_baseline(body), events_table=False, ledger_0019=False, fail_on=where), body)


def test_commit_never_runs_on_the_pre_migration_assumption(small, tmp_path):
    body = artifact_body(small)
    path = tmp_path / "a.json"
    path.write_text(json.dumps(body), encoding="utf-8")
    db = FakeDb(_baseline(body), events_table=False, ledger_0019=False)
    before = dict(db.regime)
    with pytest.raises(Conflict, match="apply migration 0019_sentinel_structure_events.sql before --commit"):
        mtf_load.load(db, path)
    assert db.regime == before and not db.events and db._pending is None
