"""lq-0.4: `sweep_failed` is observed for 96 session 15M entries after the sweep (01_DEFINITIONS_LQ_0_4.md). The
failure test is unchanged; a window that ends without failure records `sweep_unresolved` at the 96th entry's close
and the sweep is never called failed. Entries are session entries, so closed windows (daily break, weekend, the
lq-0.3 Good Friday closure) are not counted."""
import json
import re
import shutil
import subprocess
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import definition
from bots.tradegenome_sentinel.data.bars import Timeframe
from bots.tradegenome_sentinel.data.gate_lq02 import identity
from bots.tradegenome_sentinel.facts import liquidity as lq
from bots.tradegenome_sentinel.facts.model import Fact
from bots.tradegenome_sentinel.tests.test_sentinel_facts import M, flat_minutes, noisy, series_from, utc

D = Decimal
LEVEL = D(105)
REPO = Path(__file__).resolve().parents[3]
OBS = REPO / "storage/bot-sentinel/observer"


def swept_level(start, end, take_at, extra_pins=None, drop=()):
    """A 1H buy-side level at 105 confirmed at `start`; minute `take_at` trades 105.50 and closes back, so its 15M bar
    is the sweep (extreme 105.50). Returns the fact (lifecycle under the active definition) and the 15M series."""
    pins = {take_at: (D(100), D("105.50"), D(100), D(100))}
    pins.update(extra_pins or {})
    m1 = flat_minutes(start, end, pins=pins)
    for t in drop:
        del m1[t]
    s = series_from(m1, start, end)
    f = Fact("liq.level", "1H", lq.BUY, LEVEL, start - timedelta(hours=1), start)
    lq.lifecycle(f, s[Timeframe.M1], s[Timeframe.M15], None)
    return f, s[Timeframe.M15]


def window_bar(m15, sweep_at, k):
    """The k-th session 15M entry after the sweep (k = 1 is the first entry opening at/after the sweep close)."""
    return m15.entries[m15.first_index_from(sweep_at) + k - 1]


def failing_close_at(bar):
    """A pin that makes `bar` close at 106 > 105.50 (the sweep extreme)."""
    return {bar.opened_at + timedelta(minutes=14): (D(100), D(106), D(100), D(106))}


def events(f):
    return [(e.kind, e.at) for e in f.events]


MON0, MON_TAKE = utc(2026, 4, 13, 8, 0), utc(2026, 4, 13, 10, 7)  # sweep confirmed at the 10:15 close
SWEEP = utc(2026, 4, 13, 10, 15)
END = utc(2026, 4, 16, 0, 0)


def _bar(k):
    with definition.active(definition.LQ04):
        _, m15 = swept_level(MON0, END, MON_TAKE)
    return window_bar(m15, SWEEP, k)


# ---- the window boundary ------------------------------------------------------------------------------------

def test_failure_on_the_final_eligible_bar_is_a_failure_at_its_close():
    b96 = _bar(96)
    for v in (definition.LQ03, definition.LQ04):
        with definition.active(v):
            f, _ = swept_level(MON0, END, MON_TAKE, failing_close_at(b96))
        assert events(f)[1:] == [("sweep", SWEEP), ("sweep_failed", b96.closes_at)], v


def test_failure_on_the_first_bar_after_expiry_is_unresolved_under_lq04_only():
    b96, b97 = _bar(96), _bar(97)
    with definition.active(definition.LQ04):
        f, _ = swept_level(MON0, END, MON_TAKE, failing_close_at(b97))
    assert events(f)[1:] == [("sweep", SWEEP), ("sweep_unresolved", b96.closes_at)]
    assert f.events[-1].attributes == {"window_bars": 96}
    assert f.state_at(b96.closes_at) == "swept" and f.state_at(b97.closes_at) == "swept"  # never failed
    with definition.active(definition.LQ03):  # the unchanged lq-0.3 behaviour
        g, _ = swept_level(MON0, END, MON_TAKE, failing_close_at(b97))
    assert events(g)[1:] == [("sweep", SWEEP), ("sweep_failed", b97.closes_at)]


def test_unresolved_is_stamped_only_once_bar_96_has_closed():
    b96 = _bar(96)
    with definition.active(definition.LQ04):
        f, _ = swept_level(MON0, END, MON_TAKE)
        short, _ = swept_level(MON0, b96.closes_at - M, MON_TAKE)  # data stops one minute early
        exact, _ = swept_level(MON0, b96.closes_at, MON_TAKE)
    assert events(f)[-1] == ("sweep_unresolved", b96.closes_at)
    assert [e for e, _ in events(short)] == ["taken", "sweep"]  # undecided at the end of the data
    assert events(exact)[-1] == ("sweep_unresolved", b96.closes_at)
    assert f.state_at(b96.closes_at - M) == "swept"


def test_the_existing_failure_trigger_is_unchanged_inside_the_window():
    b1 = _bar(1)
    with definition.active(definition.LQ04):
        f, _ = swept_level(MON0, END, MON_TAKE, failing_close_at(b1))
    assert events(f)[1:] == [("sweep", SWEEP), ("sweep_failed", b1.closes_at)]
    at_extreme = {b1.opened_at + timedelta(minutes=14): (D(100), D("105.50"), D(100), D("105.50"))}  # not beyond
    with definition.active(definition.LQ04):
        g, _ = swept_level(MON0, END, MON_TAKE, at_extreme)
    assert "sweep_failed" not in [k for k, _ in events(g)]


def test_a_gap_inside_the_window_stays_a_gap():
    b50 = _bar(50)
    with definition.active(definition.LQ04):
        f, _ = swept_level(MON0, END, MON_TAKE, drop=(b50.opened_at + timedelta(minutes=3),))
    assert events(f)[1:] == [("sweep", SWEEP), ("gap", b50.closes_at)]


# ---- closed windows are not counted -------------------------------------------------------------------------

@pytest.mark.parametrize("take, expected_close", [
    # Friday sweep: 27 entries to the Fri 17:00 NY close, weekend skipped, 69 more from the Sunday 18:00 reopen.
    (utc(2026, 4, 10, 14, 7), utc(2026, 4, 13, 15, 15)),
    # Thursday-before-Good-Friday sweep: 27 entries to Thu 17:00 NY; the lq-0.3 closure (Thu 17:00 → Sun 18:00 NY)
    # is skipped; 69 more from the Sunday reopen.
    (utc(2026, 4, 2, 14, 7), utc(2026, 4, 6, 15, 15)),
    # Monday sweep: the 1-hour daily break is skipped (24 h of entries end 25 h later).
    (MON_TAKE, utc(2026, 4, 14, 11, 15)),
])
def test_the_window_counts_session_entries_across_closed_windows(take, expected_close):
    start = take.replace(hour=8, minute=0)
    with definition.active(definition.LQ04):
        f, m15 = swept_level(start, start + timedelta(days=6), take)
    sweep_at = next(e.at for e in f.events if e.kind == "sweep")
    assert events(f)[-1] == ("sweep_unresolved", expected_close)
    i0 = m15.first_index_from(sweep_at)
    assert m15.index_of(expected_close - timedelta(minutes=15)) - i0 + 1 == 96
    assert expected_close - sweep_at > timedelta(hours=24)  # wall clock is longer than 96 × 15 min


# ---- late failures (8–24 days) -------------------------------------------------------------------------------

@pytest.mark.parametrize("days_later", [8, 16, 24])
def test_a_failure_days_later_is_unresolved_not_failed(days_later):
    start = MON0
    fail_minute = (SWEEP + timedelta(days=days_later)).replace(hour=14, minute=14)
    while fail_minute.weekday() >= 5:  # move a weekend date to Monday's session
        fail_minute += timedelta(days=1)
    pins = {fail_minute: (D(100), D(106), D(100), D(106))}
    end = fail_minute + timedelta(hours=2)
    with definition.active(definition.LQ03):
        old, _ = swept_level(start, end, MON_TAKE, pins)
    with definition.active(definition.LQ04):
        new, m15 = swept_level(start, end, MON_TAKE, pins)
    failed_at = fail_minute + M
    assert events(old)[-1] == ("sweep_failed", failed_at) and failed_at - SWEEP >= timedelta(days=days_later - 1)
    b96 = window_bar(m15, SWEEP, 96)
    assert events(new)[-1] == ("sweep_unresolved", b96.closes_at)
    assert "sweep_failed" not in [k for k, _ in events(new)]
    assert new.state_at(failed_at) == "swept"


# ---- point in time, determinism, identity ------------------------------------------------------------------

def _content(facts, cut):
    return sorted((f.kind, f.tf, f.side, str(f.price), f.formed_at, f.confirmed_at,
                   tuple((e.kind, e.at) for e in f.events if e.kind != "pooled" and e.at <= cut))
                  for f in facts if f.confirmed_at <= cut)


def test_lq04_is_truncation_invariant_and_deterministic():
    start, end = utc(2026, 4, 6, 0, 0), utc(2026, 4, 17, 0, 0)
    data = noisy(start, end)
    with definition.active(definition.LQ04):
        full = lq.liquidity_facts(series_from(data, start, end))
        again = lq.liquidity_facts(series_from(data, start, end))
        assert [f.to_json() for f in full] == [f.to_json() for f in again]
        assert any(e.kind == "sweep_unresolved" for f in full for e in f.events)
        for cut in (utc(2026, 4, 9, 13, 7), utc(2026, 4, 14, 2, 0), utc(2026, 4, 16, 9, 41)):
            short = lq.liquidity_facts(series_from({t: b for t, b in data.items() if t + M <= cut}, start, cut))
            assert _content(short, cut) == _content(full, cut), cut


def test_lq04_has_its_own_identity_and_earlier_identities_are_unchanged():
    snaps = {v: sorted(OBS.glob(f"*/snapshot_{v}_*.json")) for v in ("lq-0.2", "lq-0.3")}
    if not all(snaps.values()):
        pytest.skip("earlier snapshots not present")
    ident = json.loads(snaps["lq-0.2"][-1].read_bytes())["identity"]
    stage2 = {"DQ-1": {"dataset_id": ident["source_dataset_id"], "files": ident["source_files"]}}
    ids = {}
    for v in (definition.LQ02, definition.LQ03, definition.LQ04):
        with definition.active(v):
            ids[v] = identity(stage2)
    if ids["lq-0.2"]["session_calendar"]["tzdata"] == ident["session_calendar"]["tzdata"]:
        assert ids["lq-0.2"]["lq02_dataset_id"] == "1bc363b5ff5c"
        assert ids["lq-0.3"]["lq02_dataset_id"] == json.loads(snaps["lq-0.3"][-1].read_bytes())["identity"]["lq02_dataset_id"]
    assert "sweep_failed_window_15m" not in ids["lq-0.2"] and "sweep_failed_window_15m" not in ids["lq-0.3"]
    assert ids["lq-0.4"]["sweep_failed_window_15m"] == 96 and ids["lq-0.4"]["definition"] == "lq-0.4"
    assert ids["lq-0.4"]["session_calendar"]["closed_trading_days"] == {"2026-04-03": "thin_market"}
    assert len({i["lq02_dataset_id"] for i in ids.values()}) == 3


@pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")
def test_the_page_projects_unresolved_as_swept_like_the_model():
    js = (REPO / "bots/tradegenome_sentinel/viewer/static/app.js").read_text(encoding="utf-8")
    state_at = re.search(r"function stateAt\(f, t\) \{.*?\n\}", js, re.S).group(0)
    f = {"confirmed_at": "2026-04-13T08:00:00+00:00", "events": [
        {"kind": "taken", "at": "2026-04-13T10:08:00+00:00"}, {"kind": "sweep", "at": "2026-04-13T10:15:00+00:00"},
        {"kind": "sweep_unresolved", "at": "2026-04-14T11:15:00+00:00"}]}
    secs = [int(datetime.fromisoformat(x).timestamp()) for x in
            ("2026-04-13T10:15:00+00:00", "2026-04-14T11:14:59+00:00", "2026-04-14T11:15:00+00:00", "2026-05-01T00:00:00+00:00")]
    script = ("const ts = (iso) => Math.floor(Date.parse(iso) / 1000);\n" + state_at +
              f"\nprocess.stdout.write(JSON.stringify({json.dumps(secs)}.map((t) => stateAt({json.dumps(f)}, t))));")
    assert json.loads(subprocess.run(["node", "-e", script], capture_output=True, text=True, check=True).stdout) == ["swept"] * 4


def test_built_lq04_snapshot_never_fails_an_unresolved_sweep():
    snaps = sorted(OBS.glob("*/snapshot_lq-0.4_*.json"))
    if not snaps:
        pytest.skip("no lq-0.4 snapshot built")
    s = json.loads(snaps[-1].read_bytes())
    assert s["definition"] == "lq-0.4" and s["identity"]["sweep_failed_window_15m"] == 96
    for f in s["facts"]:
        kinds = [e["kind"] for e in f["events"]]
        assert kinds.count("sweep_failed") + kinds.count("sweep_unresolved") <= 1
        if "sweep_unresolved" in kinds or "sweep_failed" in kinds:
            assert kinds.index("sweep") < max(kinds.index(k) for k in ("sweep_failed", "sweep_unresolved") if k in kinds)
    with definition.active("lq-0.4"):
        P = datetime.fromisoformat
        assert all(Fact(f["kind"], f["tf"], f["side"], D(f["price"]), P(f["formed_at"]), P(f["confirmed_at"]),
                        tuple(f["derived_from"]), f["attributes"]).id == f["id"] for f in s["facts"])
