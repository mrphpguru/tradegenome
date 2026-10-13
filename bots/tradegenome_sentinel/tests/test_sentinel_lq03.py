"""lq-0.3: Good Friday 2026-04-03 is a closed trading day classified `thin_market` (01_DEFINITIONS_LQ_0_3.md).
The whole trading day — Thu 2026-04-02 18:00 → Fri 2026-04-03 17:00 New York — is a closed window and behaves like
the weekend under lq-0.2 §0.2–§0.4; every other instant keeps its lq-0.2 classification."""
import copy
import json
from datetime import date, datetime, timedelta
from decimal import Decimal
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.bars import UTC, Bar, Timeframe
from bots.tradegenome_sentinel.data.gate_lq02 import identity
from bots.tradegenome_sentinel.data.sessions import (
    DAILY_BREAK,
    WEEKEND,
    bar_closed,
    closed,
    last_open_start,
    next_trading_day,
    trading_day,
)
from bots.tradegenome_sentinel.facts import liquidity as lq
from bots.tradegenome_sentinel.facts.model import Fact
from bots.tradegenome_sentinel.facts.regime import regime
from bots.tradegenome_sentinel.tests.test_sentinel_facts import M, flat_minutes, noisy, series_from, utc

D = Decimal
REPO = Path(__file__).resolve().parents[3]
OBS = REPO / "storage/bot-sentinel/observer"
LQ02_SNAPSHOT = OBS / "1bc363b5ff5c/snapshot_lq-0.2_regime-0.1_1a0025365383.json"
CLOSE_START, CLOSE_END = utc(2026, 4, 2, 21, 0), utc(2026, 4, 5, 22, 0)  # Thu 17:00 → Sun 18:00 New York (EDT)
GF_START, GF_END = utc(2026, 4, 2, 22, 0), utc(2026, 4, 3, 21, 0)  # the Good Friday trading day itself


def in_closure(t):
    return CLOSE_START <= t < CLOSE_END


# ---- classification ------------------------------------------------------------------------------------------

def test_default_is_lq02_and_unknown_versions_are_refused():
    assert definition.current() == definition.LQ02
    with pytest.raises(ValueError):
        definition.use("lq-9.9")


def test_good_friday_trading_day_is_thin_market_only_under_lq03():
    probes = [GF_START, utc(2026, 4, 3, 0, 0), utc(2026, 4, 3, 14, 0), GF_END - M]
    with definition.active(definition.LQ03):
        assert [closed(t) for t in probes] == ["thin_market"] * 4
        assert closed(GF_START - M) == DAILY_BREAK and closed(GF_END) == WEEKEND  # adjoining windows keep their kind
        assert closed(CLOSE_START - M) is None and closed(CLOSE_END) is None  # Thu 16:59 and Sun 18:00 NY are open
        assert all(trading_day(t) is None for t in probes)
    with definition.active(definition.LQ02):
        assert [closed(t) for t in probes] == [None] * 4
        assert trading_day(probes[1]) == date(2026, 4, 3)


def test_every_other_instant_keeps_its_lq02_classification():
    t, end, differ = utc(2026, 1, 1, 0, 0), utc(2027, 1, 1, 0, 0), []
    while t < end:
        with definition.active(definition.LQ02):
            a = closed(t)
        with definition.active(definition.LQ03):
            b = closed(t)
        if a != b:
            differ.append(t)
        t += timedelta(minutes=15)
    assert differ and all(GF_START <= x < GF_END for x in differ)
    assert len(differ) == (GF_END - GF_START) // timedelta(minutes=15)


def test_buckets_trading_days_and_session_starts_around_the_closure():
    fri_4h, thu_4h = utc(2026, 4, 3, 20, 0), utc(2026, 4, 2, 20, 0)
    with definition.active(definition.LQ03):
        assert bar_closed(fri_4h, Timeframe.H4) == "thin_market"  # Fri 16:00–20:00 NY: now wholly closed
        assert bar_closed(thu_4h, Timeframe.H4) is None  # Thu 16:00 NY still open: an ordinary mixed bucket
        assert bar_closed(utc(2026, 4, 3, 10, 0), Timeframe.H1) == "thin_market"
        assert next_trading_day(date(2026, 4, 2)) == date(2026, 4, 6)
        assert next_trading_day(date(2026, 4, 1)) == date(2026, 4, 2)
        monday = last_open_start(utc(2026, 4, 6, 9, 0))
        assert monday == CLOSE_END and last_open_start(monday - M) == utc(2026, 4, 1, 22, 0)  # Thursday's session
    with definition.active(definition.LQ02):
        assert bar_closed(fri_4h, Timeframe.H4) is None
        assert next_trading_day(date(2026, 4, 2)) == date(2026, 4, 3)
        assert last_open_start(CLOSE_END - M) == utc(2026, 4, 2, 22, 0)
    for d in (date(2026, 3, 27) + timedelta(days=i) for i in range(200)):
        if d.weekday() < 5 and d not in (date(2026, 4, 2), date(2026, 4, 3)):
            with definition.active(definition.LQ02):
                a = next_trading_day(d)
            with definition.active(definition.LQ03):
                assert next_trading_day(d) == a, d


# ---- facts on hand-built data --------------------------------------------------------------------------------

START, END = utc(2026, 3, 30, 0, 0), utc(2026, 4, 9, 0, 0)  # Mon → Thu, across Good Friday


def good_friday_tape():
    """Flat 100. Thursday 04-02 trades 111 / 95 (its PDH / PDL); Good Friday trades 115 and 90 (beyond both);
    Monday 04-06 stays inside 95–111."""
    pins = {utc(2026, 4, 2, 3, 0): (D(100), D(111), D(100), D(100)),
            utc(2026, 4, 2, 15, 0): (D(100), D(100), D(95), D(100)),
            utc(2026, 4, 3, 10, 0): (D(100), D(115), D(100), D(100)),
            utc(2026, 4, 3, 13, 0): (D(100), D(100), D(90), D(100))}
    return flat_minutes(START, END, pins=pins)


def pd(facts, kind, day):
    return next((f for f in facts if f.kind == kind and f.attributes["trading_day"] == day), None)


def test_no_pdh_pdl_from_good_friday_and_monday_inherits_thursday():
    with definition.active(definition.LQ03):
        facts = lq.previous_day_levels(series_from(good_friday_tape(), START, END))
        assert pd(facts, "liq.pdh", "2026-04-03") is None and pd(facts, "liq.pdl", "2026-04-03") is None
        thu_h, thu_l = pd(facts, "liq.pdh", "2026-04-02"), pd(facts, "liq.pdl", "2026-04-02")
        assert (thu_h.price, thu_l.price) == (D(111), D(95))
        # Good Friday's 115 / 90 are inside the closure: invisible, so Thursday's levels are not taken and stay the
        # prior-day reference through Monday, expiring at Monday's 17:00 New York close.
        assert [(e.kind, e.at) for e in thu_h.events] == [("expired", utc(2026, 4, 6, 21, 0))]
        assert [(e.kind, e.at) for e in thu_l.events] == [("expired", utc(2026, 4, 6, 21, 0))]
        mon = pd(facts, "liq.pdh", "2026-04-06")
        assert mon.confirmed_at == utc(2026, 4, 6, 21, 0)
    with definition.active(definition.LQ02):
        facts = lq.previous_day_levels(series_from(good_friday_tape(), START, END))
        gf = pd(facts, "liq.pdh", "2026-04-03")
        assert gf is not None and gf.price == D(115)  # the lq-0.2 behaviour D-1 removes
        assert [e.kind for e in pd(facts, "liq.pdh", "2026-04-02").events] == ["taken", "sweep"]


def test_nothing_forms_confirms_or_happens_inside_the_closure():
    data = noisy(START, END)
    with definition.active(definition.LQ03):
        s = series_from(data, START, END)
        # only the ordinary mixed 4H reopen bucket (Sun 20:00 UTC, lq-0.2 §0.3) opens inside, as on every weekend
        assert [(e.tf, e.opened_at) for tf in s for e in s[tf].entries if in_closure(e.opened_at)] ==                [(Timeframe.H4, utc(2026, 4, 5, 20, 0))]
        mixed_opens = {e.opened_at for tf in s for e in s[tf].entries if e.mixed}
        facts = lq.liquidity_facts(s)
        assert len(facts) > 20
        closes = {e.closes_at for tf in s for e in s[tf].entries}  # e.g. Thu 17:00 NY, the mixed 4H bucket's close
        assert all(f.formed_at in mixed_opens for f in facts if in_closure(f.formed_at))
        assert all(t in closes for f in facts for t in [f.confirmed_at, *(e.at for e in f.events)] if in_closure(t))
        for tf in (Timeframe.M15, Timeframe.H1, Timeframe.H4):
            assert all(r.opened_at in mixed_opens for r in regime(s[tf]) if in_closure(r.opened_at))
    with definition.active(definition.LQ02):  # the same tape does put facts there under lq-0.2
        facts = lq.liquidity_facts(series_from(data, START, END))
        assert [f for f in facts if GF_START <= f.formed_at < GF_END]


def _content(facts, cut=None):
    return sorted((f.kind, f.tf, f.side, str(f.price), f.formed_at, f.confirmed_at,
                   tuple((e.kind, e.at) for e in f.events if e.kind != "pooled" and (cut is None or e.at <= cut)))
                  for f in facts if cut is None or f.confirmed_at <= cut)


def test_ordinary_sessions_keep_their_lq02_facts():
    away = noisy(utc(2026, 4, 13, 0, 0), utc(2026, 4, 24, 0, 0))  # no listed closure in this window
    with definition.active(definition.LQ02):
        a = lq.liquidity_facts(series_from(away, utc(2026, 4, 13, 0, 0), utc(2026, 4, 24, 0, 0)))
    with definition.active(definition.LQ03):
        b = lq.liquidity_facts(series_from(away, utc(2026, 4, 13, 0, 0), utc(2026, 4, 24, 0, 0)))
    assert _content(a) == _content(b) and len(a) > 20
    assert {f.id for f in a}.isdisjoint({f.id for f in b})  # ids name their definition version
    data = noisy(START, END)  # across the closure: everything before it is identical too
    with definition.active(definition.LQ02):
        a = lq.liquidity_facts(series_from(data, START, END))
    with definition.active(definition.LQ03):
        b = lq.liquidity_facts(series_from(data, START, END))
    assert _content(a, CLOSE_START) == _content(b, CLOSE_START)


def test_lq03_is_truncation_invariant_and_deterministic():
    data = noisy(START, END)
    with definition.active(definition.LQ03):
        full = lq.liquidity_facts(series_from(data, START, END))
        again = lq.liquidity_facts(series_from(data, START, END))
        assert [f.to_json() for f in full] == [f.to_json() for f in again]
        for cut in (utc(2026, 4, 2, 20, 33), utc(2026, 4, 4, 12, 0), utc(2026, 4, 6, 3, 17), utc(2026, 4, 7, 15, 0)):
            short = lq.liquidity_facts(series_from({t: b for t, b in data.items() if t + M <= cut}, START, cut))
            assert _content(short, cut) == _content(full, cut), cut


# ---- identity and the built snapshot -------------------------------------------------------------------------

@pytest.mark.skipif(not LQ02_SNAPSHOT.exists(), reason="lq-0.2 snapshot not present")
def test_lq02_identity_is_unchanged_and_lq03_gets_its_own():
    ident = json.loads(LQ02_SNAPSHOT.read_bytes())["identity"]
    stage2 = {"DQ-1": {"dataset_id": ident["source_dataset_id"], "files": ident["source_files"]}}
    tz = ident["session_calendar"]["tzdata"]
    with definition.active(definition.LQ02):
        a = identity(stage2)
    with definition.active(definition.LQ03):
        b = identity(stage2)
    if a["session_calendar"]["tzdata"] == tz:
        assert a["lq02_dataset_id"] == "1bc363b5ff5c"
    assert "closed_trading_days" not in a["session_calendar"]
    assert b["session_calendar"]["closed_trading_days"] == {"2026-04-03": "thin_market"}
    assert b["definition"] == "lq-0.3" and b["lq02_dataset_id"] != a["lq02_dataset_id"]


def lq03_snapshot():
    snaps = sorted(OBS.glob("*/snapshot_lq-0.3_*.json"))
    if not snaps:
        pytest.skip("no lq-0.3 snapshot built")
    return json.loads(snaps[-1].read_bytes())


def test_built_lq03_snapshot_has_no_good_friday_facts_and_thursday_pdh_pdl_carry_to_monday():
    s = lq03_snapshot()
    assert s["definition"] == "lq-0.3"
    assert s["identity"]["session_calendar"]["closed_trading_days"] == {"2026-04-03": "thin_market"}
    P = datetime.fromisoformat
    # Only open-market data: inside the closure a time can only be the Thursday 17:00 NY close or the close of the
    # ordinary mixed 4H bucket that opened Thursday 20:00 UTC (lq-0.2 §0.3) — as on every weekend.
    boundary = {CLOSE_START, utc(2026, 4, 3, 0, 0)}
    assert not [f for f in s["facts"] if in_closure(P(f["formed_at"]))]
    times = [P(t) for f in s["facts"] for t in [f["confirmed_at"], *(e["at"] for e in f["events"])]]
    assert all(t in boundary for t in times if in_closure(t))
    assert not [f for f in s["facts"] if f["attributes"].get("trading_day") == "2026-04-03"]
    thu = [f for f in s["facts"] if f["attributes"].get("trading_day") == "2026-04-02"]
    assert sorted((f["kind"], D(f["price"])) for f in thu) == [("liq.pdh", D("4794.47")), ("liq.pdl", D("4557.60"))]
    assert all([(e["kind"], P(e["at"])) for e in f["events"]] == [("expired", utc(2026, 4, 6, 21, 0))] for f in thu)
    assert [(tf, P(r["opened_at"])) for tf, rows in s["regime"].items() for r in rows if in_closure(P(r["opened_at"]))]         == [("4H", utc(2026, 4, 5, 20, 0))]  # the mixed 4H reopen bucket only
    ids = {f["id"] for f in s["facts"]}
    assert len(ids) == len(s["facts"])
    with definition.active("lq-0.3"):
        for f in s["facts"]:
            fact = Fact(f["kind"], f["tf"], f["side"], D(f["price"]), P(f["formed_at"]), P(f["confirmed_at"]),
                        tuple(f["derived_from"]), f["attributes"])
            assert fact.id == f["id"]
    refs = [e["attributes"][k] for f in s["facts"] for e in f["events"] for k in ("pool", "superseded_by")
            if k in e["attributes"]]
    assert refs and all(r in ids for r in refs)
