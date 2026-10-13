"""Replay viewer data path: facts/events/regime read from the loaded sentinel_* tables equal the loaded snapshot exactly
(retrieval, timestamp alignment, fact/event links), the dataset association is enforced, the day payload is causal,
and the page's point-in-time projection (app.js stateAt) equals facts/model.py Fact.state_at."""
import copy
import json
import re
import shutil
import subprocess
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.data.bars import UTC
from bots.tradegenome_sentinel.facts.model import Event, Fact
from bots.tradegenome_sentinel.viewer import db_source

REPO = Path(__file__).resolve().parents[3]
SNAPSHOT = REPO / "storage/bot-sentinel/observer/1bc363b5ff5c/snapshot_lq-0.2_regime-0.1_1a0025365383.json"
APP_JS = REPO / "bots/tradegenome_sentinel/viewer/static/app.js"


def ms(iso):
    return int(datetime.fromisoformat(iso).timestamp() * 1000)


@pytest.fixture(scope="module")
def candle_identity():
    from bots.tradegenome_sentinel.data import gate
    from bots.tradegenome_sentinel.data.gate_lq02 import identity
    from bots.tradegenome_sentinel.data.identity import file_identity
    return identity({"DQ-1": {"dataset_id": gate.dataset_id([gate.CACHE_1M, gate.CACHE_15M]),
                              "files": [file_identity(p).__dict__ for p in (gate.CACHE_1M, gate.CACHE_15M)]}})


@pytest.fixture(scope="module")
def conn():
    try:
        from bots.tradegenome_sentinel.store.db import connect
        c = connect()
    except Exception as e:  # no local MySQL: the DB-backed checks cannot run here
        pytest.skip(f"local tradegenome MySQL unavailable: {type(e).__name__}")
    yield c
    c.close()


@pytest.fixture(scope="module")
def source(conn, candle_identity):
    return db_source.read(conn, candle_identity)


@pytest.fixture(scope="module")
def snapshot():
    if not SNAPSHOT.exists():
        pytest.skip("loaded snapshot file not present")
    return json.loads(SNAPSHOT.read_bytes())


# ---- retrieval, timestamps, links -----------------------------------------------------------------------------

def test_db_facts_equal_the_loaded_snapshot_exactly(source, snapshot):
    assert source["dataset_key"] == "1bc363b5ff5c" and source["facts_sha256"] == snapshot["facts_sha256"]
    db = {f["id"]: f for f in source["facts"]}
    assert len(db) == len(snapshot["facts"]) == 2013
    for s in snapshot["facts"]:
        d = db[s["id"]]
        assert (d["kind"], d["tf"], d["side"], d["derived_from"], d["attributes"]) == \
               (s["kind"], s["tf"], s["side"], s["derived_from"], s["attributes"])
        assert Decimal(d["price"]) == Decimal(s["price"])
        # timestamp alignment: the same instants, as the page parses them (epoch ms)
        assert ms(d["formed_at"]) == ms(s["formed_at"]) and ms(d["confirmed_at"]) == ms(s["confirmed_at"])
        assert d["confirmed_at_ms"] == ms(s["confirmed_at"])
        assert [(e["kind"], ms(e["at"]), e["attributes"]) for e in d["events"]] == \
               [(e["kind"], ms(e["at"]), e["attributes"]) for e in s["events"]]


def test_every_event_reference_resolves_to_a_pool_in_the_db_source(source):
    by_id = {f["id"]: f for f in source["facts"]}
    refs = [e["attributes"][k] for f in source["facts"] for e in f["events"] for k in ("pool", "superseded_by")
            if k in e["attributes"]]
    assert len(refs) == 312 and all(by_id[r]["kind"] == "liq.pool" for r in refs)
    members = [m for f in source["facts"] if f["kind"] == "liq.pool" for m in f["derived_from"]]
    assert members and all(m in by_id for m in members)


def test_regime_rows_equal_the_snapshot_including_exact_atr(source, snapshot):
    for tf, rows in snapshot["regime"].items():
        got = source["regime"][tf]
        assert len(got) == len(rows)
        for g, s in zip(got, rows):
            assert (ms(g["opened_at"]), g["at_ms"], g["label"], g["structure"], g["volatility"]) == \
                   (ms(s["opened_at"]), ms(s["at"]), s["label"], s["structure"], s["volatility"])
            assert (g["atr"] is None) == (s["atr"] is None)
            assert g["atr"] is None or Decimal(g["atr"]) == Decimal(s["atr"])


# ---- dataset association --------------------------------------------------------------------------------------

def test_candles_of_another_dataset_are_refused(conn, candle_identity):
    other = dict(candle_identity, lq02_dataset_id="000000000000")
    with pytest.raises(db_source.SourceMismatch, match="candles are dataset"):
        db_source.read(conn, other)


def test_candle_files_that_changed_under_the_same_key_are_refused(conn, candle_identity):
    changed = copy.deepcopy(candle_identity)
    changed["source_files"][0]["sha256"] = "0" * 64
    with pytest.raises(db_source.SourceMismatch, match="does not match the loaded dataset"):
        db_source.read(conn, changed)


# ---- causal day payload ---------------------------------------------------------------------------------------

def _src(facts, regime=None):
    for f in facts:
        f["confirmed_at_ms"] = ms(f["confirmed_at"])
        for e in f["events"]:
            e["at_ms"] = ms(e["at"])
    return {"facts": facts, "regime": regime or {}}


def _f(fid, confirmed, events=()):
    return {"id": fid, "confirmed_at": confirmed, "events": [{"kind": k, "at": a, "attributes": {}} for k, a in events]}


def test_day_payload_never_contains_facts_confirmed_or_events_after_the_day():
    start, end = ms("2026-03-03T00:00:00+00:00"), ms("2026-03-04T00:00:00+00:00")
    src = _src([_f("before", "2026-03-02T10:00:00+00:00", [("taken", "2026-03-03T05:00:00+00:00"),
                                                           ("run", "2026-03-04T02:00:00+00:00")]),
                _f("next_day", "2026-03-04T00:00:01+00:00"),
                _f("at_end", "2026-03-04T00:00:00+00:00"),
                _f("long_dead", "2026-01-30T00:00:00+00:00", [("expired", "2026-01-31T00:00:00+00:00")])],
               {"1H": [{"at_ms": start - 1, "x": 1}, {"at_ms": end, "x": 2}, {"at_ms": end + 1, "x": 3}]})
    v = db_source.day_view(src, start, end, lookback_ms=0)
    assert [f["id"] for f in v["facts"]] == ["before", "at_end"]
    assert [e["kind"] for e in v["facts"][0]["events"]] == ["taken"]
    assert [r["x"] for r in v["regime"]["1H"]] == [2]


# ---- the page's point-in-time projection ----------------------------------------------------------------------

@pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
def test_app_js_state_at_matches_the_python_model_over_the_db_facts(source):
    js = APP_JS.read_text(encoding="utf-8")
    state_at = re.search(r"function stateAt\(f, t\) \{.*?\n\}", js, re.S).group(0)
    facts = [f for f in source["facts"] if f["events"]][:400]
    t0 = datetime(2026, 2, 19, tzinfo=UTC)
    times = [t0 + timedelta(hours=7 * i, minutes=3 * i) for i in range(0, 900, 9)]
    for f in facts:  # include the exact instants where the projection changes, and one second either side
        for iso_t in [f["confirmed_at"], *[e["at"] for e in f["events"]]]:
            t = datetime.fromisoformat(iso_t)
            times += [t - timedelta(seconds=1), t, t + timedelta(seconds=1)]
    secs = sorted({int(t.timestamp()) for t in times})
    script = ("const ts = (iso) => Math.floor(Date.parse(iso) / 1000);\n" + state_at +
              "\nconst [facts, secs] = JSON.parse(require('fs').readFileSync(0, 'utf8'));"
              "\nprocess.stdout.write(JSON.stringify(facts.map((f) => secs.map((t) => stateAt(f, t)))));")
    out = subprocess.run(["node", "-e", script], input=json.dumps([facts, secs]), capture_output=True, text=True,
                         check=True)
    got = json.loads(out.stdout)
    for f, js_states in zip(facts, got):
        model = Fact(f["kind"], f["tf"], f["side"], Decimal(f["price"]), datetime.fromisoformat(f["formed_at"]),
                     datetime.fromisoformat(f["confirmed_at"]), tuple(f["derived_from"]), f["attributes"],
                     [Event(e["kind"], datetime.fromisoformat(e["at"]), e["attributes"]) for e in f["events"]])
        assert js_states == [model.state_at(datetime.fromtimestamp(t, UTC)) for t in secs], f["id"]
        assert js_states[secs.index(int(datetime.fromisoformat(f["confirmed_at"]).timestamp()) - 1)] == "pending"


# ---- lq-0.3 alongside lq-0.2 ----------------------------------------------------------------------------------

def test_the_lq03_dataset_is_read_separately_and_matches_its_snapshot(conn):
    from bots.tradegenome_sentinel import definition
    snaps = sorted((REPO / "storage/bot-sentinel/observer").glob("*/snapshot_lq-0.3_*.json"))
    if not snaps:
        pytest.skip("no lq-0.3 snapshot built")
    snap = json.loads(snaps[-1].read_bytes())
    from bots.tradegenome_sentinel.data import gate
    from bots.tradegenome_sentinel.data.gate_lq02 import identity
    from bots.tradegenome_sentinel.data.identity import file_identity
    with definition.active("lq-0.3"):
        ident = identity({"DQ-1": {"dataset_id": gate.dataset_id([gate.CACHE_1M, gate.CACHE_15M]),
                                   "files": [file_identity(p).__dict__ for p in (gate.CACHE_1M, gate.CACHE_15M)]}})
    src = db_source.read(conn, ident, ident["lq02_dataset_id"])
    assert src["dataset_key"] == snap["identity"]["lq02_dataset_id"] != db_source.DATASET_KEY
    assert src["definition"] == "lq-0.3" and src["facts_sha256"] == snap["facts_sha256"]
    assert {f["id"] for f in src["facts"]} == {f["id"] for f in snap["facts"]}
    with pytest.raises(db_source.SourceMismatch):  # lq-0.3 candles never pass as the lq-0.2 dataset
        db_source.read(conn, dict(ident, lq02_dataset_id=db_source.DATASET_KEY))
