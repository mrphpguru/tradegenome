"""News Risk Engine (62_NEWS_RISK.md §13)."""
from __future__ import annotations

import json
import re
from datetime import datetime
from pathlib import Path

import pytest

from bots.tradegenome_sentinel.news import alerts, calendar, catalog, db, reactions, review, sources

NEWS = Path(__file__).resolve().parents[1] / "news"
MIN = 60_000


def ny(y, mo, d, h, mi) -> int:
    return int(datetime(y, mo, d, h, mi, tzinfo=catalog.NY).timestamp() * 1000)


FF = json.dumps([
    {"title": "Non-Farm Employment Change", "country": "USD", "date": "2026-11-06T08:30:00-05:00", "impact": "High", "forecast": "65K", "previous": "29K"},
    {"title": "Unemployment Rate", "country": "USD", "date": "2026-11-06T08:30:00-05:00", "impact": "High", "forecast": "4.2%", "previous": "4.2%"},
    {"title": "ADP Non-Farm Employment Change", "country": "USD", "date": "2026-11-04T08:15:00-05:00", "impact": "Low", "forecast": "67K", "previous": "90K"},
    {"title": "Natural Gas Storage", "country": "USD", "date": "2026-11-05T10:30:00-05:00", "impact": "Low", "forecast": "81B", "previous": "80B"},
    {"title": "Daylight Saving Time Shift", "country": "USD", "date": "2026-11-01T02:00:00-05:00", "impact": "Holiday", "forecast": "", "previous": ""},
    {"title": "CPI m/m", "country": "EUR", "date": "2026-11-03T05:00:00-05:00", "impact": "High", "forecast": "", "previous": ""},
]).encode()

ICS = ("BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:146914\r\nSUMMARY:⁎ US Non-Farm Employment Change\r\n"
       "DTSTART;TZID=America/New_York:20261106T083000\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n").encode()


# ---- sources and time ----------------------------------------------------------------------------------------------

def test_ff_json_keeps_only_our_catalogue_and_converts_to_utc():
    rows, span = sources.parse_ff_json(FF)
    assert sorted(r["title"] for r in rows) == ["Natural Gas Storage", "Non-Farm Employment Change", "Unemployment Rate"]
    nfp = next(r for r in rows if r["title"] == "Non-Farm Employment Change")
    assert nfp["utc_ms"] == int(datetime(2026, 11, 6, 13, 30, tzinfo=catalog.ZoneInfo("UTC")).timestamp() * 1000)
    assert nfp["event_key"] == "us_jobs:2026-11" and catalog.ist(nfp["utc_ms"]) == "19:00"
    assert span[0] == ny(2026, 11, 1, 2, 0)
    gas = next(r for r in rows if r["type"] == "eia_gas")
    assert gas["ff_impact"] == "Low" and catalog.tier("eia_gas", "natgas") == 1  # our tier, not FF's impact


def test_ics_uid_is_attached_by_time_and_title():
    rows, _ = sources.parse_ff_json(FF)
    rows = sources.attach_uids(rows, sources.parse_ff_ics(ICS))
    assert next(r for r in rows if r["title"] == "Non-Farm Employment Change")["uid"] == "146914"


@pytest.mark.parametrize("when,ist", [((2026, 3, 6, 8, 30), "19:00"), ((2026, 3, 9, 8, 30), "18:00"),
                                      ((2026, 10, 30, 8, 30), "18:00"), ((2026, 11, 2, 8, 30), "19:00"),
                                      ((2027, 3, 15, 8, 30), "18:00")])
def test_new_york_release_times_follow_us_daylight_saving(when, ist):
    assert catalog.ist(ny(*when)) == ist


def test_fed_page_gives_decision_and_press_conference():
    page = ('<h4>2026 FOMC Meetings</h4><div class="fomc-meeting__month col-md-2"><strong>October</strong></div>'
            '<div class="fomc-meeting__date col-md-4">27-28</div>').encode()
    rows = sources.parse_fed(page)
    assert [(r["type"], catalog.ny(r["utc_ms"], "%Y-%m-%d %H:%M")) for r in rows] == [
        ("fomc_decision", "2026-10-28 14:00"), ("fomc_presser", "2026-10-28 14:30")]


def test_eia_page_without_the_stated_rule_gives_nothing_rather_than_a_guess():
    from datetime import date
    assert sources.parse_eia_wpsr(b"<p>new layout</p>", [date(2026, 11, 2)]) == []


def test_bls_hand_list_loads():
    rows = sources.bls_rows()
    assert any(r["event_key"] == "us_jobs:2026-11" and catalog.ist(r["utc_ms"]) == "19:00" for r in rows)


# ---- the schedule ---------------------------------------------------------------------------------------------------

def _ff_state(t0):
    st = calendar.empty()
    rows, span = sources.parse_ff_json(FF)
    calendar.merge_ff(st, rows, span, t0)
    return st, rows, span


def test_same_minute_titles_are_one_release_and_versions_only_on_change():
    st, rows, span = _ff_state(1)
    ev = st["events"]["us_jobs:2026-11"]
    assert set(ev["ff"]) == {"Non-Farm Employment Change", "Unemployment Rate"} and ev["version"] == 1
    assert [r for r in calendar.merge_ff(st, rows, span, 2) if r["kind"] == "version"] == []


def test_a_moved_release_is_a_new_version_and_logged_change():
    st, rows, span = _ff_state(1)
    moved = [r | {"utc_ms": r["utc_ms"] + 60 * MIN} if r["type"] == "us_jobs" else r for r in rows]
    recs = calendar.merge_ff(st, moved, span, 2)
    ev = st["events"]["us_jobs:2026-11"]
    assert {r["status"] for r in recs if r["kind"] == "version"} == {"moved"}
    assert ev["version"] == 2 and ev["changes"][-1]["to_ms"] == ev["scheduled_ms"]


def test_missing_twice_is_cancelled_and_coming_back_restores_it():
    st, rows, span = _ff_state(1)
    rest = [r for r in rows if r["type"] != "eia_gas"]
    calendar.merge_ff(st, rest, span, 2)
    assert st["events"]["eia_gas:2026-W45"]["status"] == "scheduled"
    calendar.merge_ff(st, rest, span, 3)
    assert st["events"]["eia_gas:2026-W45"]["status"] == "cancelled"
    assert calendar.upcoming(st, ny(2026, 11, 5, 10, 0), 60 * MIN) == []
    calendar.merge_ff(st, rows, span, 4)
    assert st["events"]["eia_gas:2026-W45"]["status"] == "scheduled"


def test_official_agreement_verifies_and_disagreement_is_a_conflict_at_the_earlier_time():
    st, rows, _ = _ff_state(1)
    bls = [r for r in sources.bls_rows() if r["event_key"] == "us_jobs:2026-11"]
    calendar.merge_official(st, bls, 2)
    assert st["events"]["us_jobs:2026-11"]["verdict"] == "verified"
    early = [bls[0] | {"utc_ms": bls[0]["utc_ms"] - 30 * MIN}]
    recs = calendar.merge_official(st, early, 3)
    ev = st["events"]["us_jobs:2026-11"]
    assert ev["verdict"] == "conflict" and ev["scheduled_ms"] == early[0]["utc_ms"]
    assert any(r["kind"] == "verification" and r["verdict"] == "conflict" for r in recs)


def test_overrides_add_move_cancel_and_mute():
    st = calendar.empty()
    t = ny(2026, 11, 12, 8, 30)
    calendar.apply_override(st, {"event_key": "us_cpi:2026-11", "action": "add", "scheduled_utc_ms": t, "reason": "BLS page"}, 1)
    assert st["events"]["us_cpi:2026-11"]["scheduled_ms"] == t
    calendar.apply_override(st, {"event_key": "us_cpi:2026-11", "action": "mute", "reason": "x"}, 2)
    assert calendar.upcoming(st, t - MIN, 10 * MIN) == []
    calendar.apply_override(st, {"event_key": "us_cpi:2026-11", "action": "cancel", "reason": "x"}, 3)
    assert st["events"]["us_cpi:2026-11"]["status"] == "cancelled"


# ---- warnings ------------------------------------------------------------------------------------------------------

T = ny(2026, 11, 6, 8, 30)
POS = {"xau": [alerts.Position("xau", "lotA", "long", "0.4", 4079.77, 4043.0)]}
PRICES = {"xau": 4067.1}


def _decide(st, t, positions=None, forming=None, sent=()):
    return alerts.decide(st, t, positions or {}, forming or {}, PRICES, {("us_jobs", "xau"): {"n": 7, "median": 38.0, "max": 110.0, "max_ms": T, "median_x": 20.0, "up": 3, "down": 4, "back": 2}}, set(sent))


def test_stage_by_stage_for_an_open_trade():
    st, _, _ = _ff_state(1)
    t60 = _decide(st, T - 60 * MIN, POS)
    assert len(t60) == 1 and t60[0].title.startswith("🟠 NEWS IN 60 MIN") and "SL 4043.00 (24.10 away)" in t60[0].text
    assert "past 7 · median 1-min move 38.00" in t60[0].text and "max 110.00" in t60[0].text
    t15 = _decide(st, T - 15 * MIN, POS)
    assert t15[0].red and t15[0].title.startswith("🔴 NEWS IN 15 MIN")
    t5 = _decide(st, T - 4 * MIN, POS)
    assert t5[0].title.startswith("🔴🔴 NEWS IN 5 MIN · LAST WARNING")
    after = _decide(st, T + 3 * MIN, POS)
    assert after[0].title.startswith("⚪ NEWS OUT")
    for m in t60 + t15 + t5 + after:
        assert alerts.FOOT in m.text


def test_always_warned_at_t60_without_a_trade_but_no_red_stages():
    st, _, _ = _ff_state(1)
    assert _decide(st, T - 58 * MIN)[0].title.startswith("⚠️ NEWS IN 60 MIN")
    assert _decide(st, T - 14 * MIN) == [] and _decide(st, T - 4 * MIN) == [] and _decide(st, T + 4 * MIN) == []


def test_a_forming_setup_gets_t15():
    st, _, _ = _ff_state(1)
    out = _decide(st, T - 14 * MIN, forming={"xag": "SILVER SELL · EMA5 forming"})
    assert len(out) == 1 and "SILVER setup: SILVER SELL · EMA5 forming" in out[0].text and not out[0].red


def test_each_warning_goes_once_and_a_missed_stage_is_never_sent_late():
    st, _, _ = _ff_state(1)
    first = _decide(st, T - 15 * MIN, POS)
    sent = {r["dedup_key"] for m in first for r in m.rows}
    assert _decide(st, T - 14 * MIN, POS, sent=sent) == []
    assert _decide(st, T - 11 * MIN, POS) == []  # the T-15 window has passed


def test_a_moved_release_says_time_changed_once():
    st, rows, span = _ff_state(1)
    sent = {r["dedup_key"] for m in _decide(st, T - 60 * MIN, POS) for r in m.rows}
    moved = [r | {"utc_ms": r["utc_ms"] + 120 * MIN} if r["type"] == "us_jobs" else r for r in rows]
    calendar.merge_ff(st, moved, span, 2)
    out = _decide(st, T - 50 * MIN, POS, sent=sent)
    assert [m.title for m in out] == ["🕒 TIME CHANGED · US jobs report"]
    sent |= {r["dedup_key"] for m in out for r in m.rows}
    assert _decide(st, T - 49 * MIN, POS, sent=sent) == []


def test_digest_at_seven_ist_lists_the_day():
    st, _, _ = _ff_state(1)
    seven = int(datetime(2026, 11, 6, 7, 0, tzinfo=catalog.IST).timestamp() * 1000)
    d = _decide(st, seven + MIN)
    assert d[0].title.startswith("📅 NEWS TODAY") and "19:00 IST · US jobs report · GOLD, SILVER" in d[0].text


def test_reopen_only_with_a_position_and_at_the_right_new_york_times():
    thu = ny(2026, 11, 5, 17, 50)
    assert alerts.decide(calendar.empty(), thu, {}, {}, PRICES, {}, set()) == []
    out = alerts.decide(calendar.empty(), thu, POS, {}, PRICES, {}, set())
    assert out[0].title.startswith("🔴 REOPEN RISK") and "18:00 New York" in out[0].text
    fri = alerts.decide(calendar.empty(), ny(2026, 11, 6, 16, 45), POS, {}, PRICES, {}, set())
    assert "weekly reopen is Sunday" in fri[0].text
    sun = alerts.decide(calendar.empty(), ny(2026, 11, 8, 17, 46), POS, {}, PRICES, {}, set())
    assert sun[0].title.startswith("🔴 REOPEN RISK")


def test_position_sl_falls_back_to_the_position_own_sl():
    views = {"B-NATGAS_USDT": {"lots": [{"key": "k", "side": "short", "qty": "100", "entry": "3.012", "sl": None, "manual": None}],
                               "position_tpsl": ["3.067", None]}}
    p = alerts.positions_from_lots(views, {"natgas": "B-NATGAS_USDT"})["natgas"][0]
    assert p.stop == 3.067 and p.stop_distance(3.052) == pytest.approx(0.015)


# ---- measurement, review, record -----------------------------------------------------------------------------------

def _minutes(spike_at):
    m = {}
    for i in range(-70, 40):
        t = spike_at + i * MIN
        m[t] = (100.0, 100.5, 99.5, 100.0, 10.0)
    m[spike_at] = (100.0, 101.0, 90.0, 95.0, 300.0)
    return m


def test_reaction_measures_the_release_minute_and_refuses_gaps():
    m = _minutes(T)
    r = reactions.measure("xau", T, m)
    assert r["max_1m_range_pts"] == 11.0 and r["range_x"] == 11.0 and r["volume_x"] == 30.0 and r["direction"] == -1
    del m[T + 30 * MIN]
    assert reactions.measure("xau", T, m) is None


def test_attribution_is_timing_only():
    rel = [("us_jobs:2026-11", T)]
    assert reactions.attribute(T + 60_000, rel)[2] == "at_release"
    assert reactions.attribute(T - 10 * MIN, rel)[2] == "near"
    assert reactions.attribute(T + 5 * 60 * MIN, rel)[2] == "none"


FORBIDDEN = re.compile(r"\b(caus\w*|because|should|bad|aggressive|disciplined|tend\w*|habit\w*|blame\w*|fault)\b", re.I)


def test_review_is_descriptive(monkeypatch):
    st, _, _ = _ff_state(1)
    monkeypatch.setattr(reactions.candles, "minutes", lambda mk, a, b: _minutes(T))
    tr = review.Trade("xau", T - 4 * 60 * MIN, T, "long", 4079.77, 4043.0, 4043.0)
    out = review.text(tr, st)
    assert "US jobs report" in out and "Your SL was" in out and "Warnings sent: none" in out
    assert not FORBIDDEN.search(out)
    for m in _decide(st, T - 15 * MIN, POS) + _decide(st, T - 60 * MIN, POS):
        assert not FORBIDDEN.search(m.title + m.text)


def test_mysql_down_queues_in_order_and_replays(tmp_path):
    q = tmp_path / "pending.jsonl"
    got = []

    def down():
        raise OSError("mysql down")
    assert db.write([{"kind": "fetch"}], connect=down, path=q).startswith("queued")
    assert db.write([{"kind": "fetch", "n": 2}], connect=down, path=q).startswith("queued")

    class Cur:
        def execute(self, *a):
            pass

    class Conn:
        def cursor(self):
            return Cur()

        def commit(self):
            pass

        def rollback(self):
            pass

        def close(self):
            pass
    monkey = db._one
    try:
        db._one = lambda c, r: got.append(r)
        assert db.write([{"kind": "fetch", "n": 3}], connect=lambda: Conn(), path=q) == "ok"
    finally:
        db._one = monkey
    assert [r.get("n") for r in got] == [None, 2, 3] and not q.exists()


# ---- guards ----------------------------------------------------------------------------------------------------------

def test_news_never_imports_order_code_and_has_no_fixed_ist_offset():
    for p in NEWS.glob("*.py"):
        src = p.read_text(encoding="utf-8")
        assert "protect" not in src and "create_tpsl" not in src, p.name
        assert "+05:30" not in src and "hours=5, minutes=30" not in src and "19800" not in src, p.name


def test_news_writes_only_inside_its_own_folder():
    src = (NEWS / "__main__.py").read_text(encoding="utf-8")
    for target in re.findall(r"(\w+)\.(?:write_text|write_bytes|open\(\"a\")", src):
        assert target in ("f", "LOG", "RAW", "p", "path") or target.isupper(), target


# ---- /news on Telegram -----------------------------------------------------------------------------------------------

def test_news_command_lists_today_and_tomorrow_and_filters():
    from bots.tradegenome_sentinel.news import board
    st, _, _ = _ff_state(1)
    st["fetch"]["ff_ok_ms"] = T - 200 * MIN
    out = board.text(T - 180 * MIN, "/news", st, {("us_jobs", "xau"): {"n": 7, "median": 38.0, "max": 110.0, "max_ms": T, "median_x": 20.0, "up": 3, "down": 4, "back": 2}})
    assert "Today" in out and "19:00 · US jobs report · GOLD, SILVER · in 3h 00m" in out
    assert "Natural Gas" not in out and "EIA natural gas storage" not in out  # Thursday's, already past
    assert "US jobs report" not in board.text(T - 180 * MIN, "/news natgas", st, {})
    assert "Nothing scheduled" in board.text(T - 180 * MIN, "/news crude", st, {})
    assert board.parse("/news week gold all") == {"days": 7, "markets": ["xau"], "tier2": True}


def test_news_command_without_a_calendar_says_so(tmp_path, monkeypatch):
    from bots.tradegenome_sentinel.news import board
    monkeypatch.setattr(board, "STATE", tmp_path / "none.json")
    assert "not available yet" in board.text(T, "/news")


def test_news_lines_carry_past_impact_and_reactions_are_kept_locally(tmp_path):
    from bots.tradegenome_sentinel.news import board, impact
    st, _, _ = _ff_state(1)
    out = board.text(T - 180 * MIN, "/news gold", st, {("us_jobs", "xau"): {"n": 7, "median": 38.0, "max": 110.0, "max_ms": T,
                                                                          "median_x": 20.0, "up": 3, "down": 4, "back": 2}})
    assert "gold: past 7 · median 1-min move 38.00 (20× normal) · max 110.00" in out and "↑3 ↓4" in out
    p = tmp_path / "r.json"
    r = reactions.measure("xau", T, _minutes(T))
    impact.add([{"event_key": "us_jobs:2026-11", **r}], p)
    impact.add([{"event_key": "us_jobs:2026-11", **r}], p)  # same release again: replaced, not counted twice
    s = impact.summary("us_jobs", "xau", impact.load(p))
    assert s["n"] == 1 and s["down"] == 1 and s["median"] == 11.0
    assert "no past release measured yet" in impact.line({"n": 0}, "natgas")


# ---- stop comparison (risk assessment only; the stop is always the strategy's rule stop) ---------------------------

def _exc_minutes(drop: float, back_at: int | None):
    """A release that drops `drop` in its first minute from 100, closing back above 100 - drop/2 at minute back_at."""
    m = {T - MIN: (100.0, 100.2, 99.8, 100.0, 10.0)}
    for i in range(31):
        c = 100.0 - drop / 2 if back_at is not None and i >= back_at else 100.0 - drop
        m[T + i * MIN] = (100.0, 100.3, 100.0 - drop if i == 0 else c - 0.1, c, 10.0)
    return m


def test_excursion_measures_each_side_and_finds_the_stop_and_the_return():
    x = reactions.excursion("xau", T, _exc_minutes(30.0, 3))
    assert x["down_1m"] == 30.0 and x["up_1m"] == pytest.approx(0.3) and len(x["path"]) == 31
    assert reactions.stop_hit(x, "long", 20.0) == (0, 3)        # reached in the release minute, back at minute 3
    assert reactions.stop_hit(x, "long", 40.0) == (None, None)  # beyond the move: not reached
    assert reactions.stop_hit(x, "short", 5.0) == (None, None)
    assert reactions.level_hit(x, "long", 80.0) == (0, 3)
    assert reactions.excursion("xau", T, {T - MIN: (1, 1, 1, 1, 1)}) is None  # a gap is never filled in


def test_stop_risk_counts_per_side_with_n_and_says_nothing_about_what_to_do():
    from bots.tradegenome_sentinel.news import impact
    rows = [reactions.excursion("xau", T, _exc_minutes(d, b)) for d, b in ((30.0, 3), (25.0, None), (5.0, None))]
    r = impact.stop_risk(rows, 20.0)
    assert r["n"] == 3 and r["long"] == {"1m": 2, "5m": 2, "back": 1} and r["short"]["5m"] == 0
    both = impact.stop_line(r, "xau", "EMA5 rule stop (median of 640)")
    one = impact.stop_line(r, "xau", "your SL", "long")
    assert "against a long 2 of 3, against a short 0 of 3 within 5 min" in both
    assert "moved past it against a long in 2 of 3 within 5 min (2 in the first minute)" in one
    for s in (both, one):
        assert not FORBIDDEN.search(s) and not re.search(r"\b(hold|close it|tighten|widen|skip|avoid|reduce)\b", s, re.I)


def test_setup_messages_give_their_own_rule_stop():
    from bots.tradegenome_sentinel.news.__main__ import setup_of
    s = setup_of({"kind": "ema5", "title": "TradeGenome · GOLD SELL · EMA5 setup", "text": "Entry ≈ 4055.31 at the 19:03 open\nSL ≈ 4076.25"})
    assert s["side"] == "short" and s["stop_dist"] == pytest.approx(20.94) and s["engine"] == "ema5"
    g = setup_of({"kind": "ngfvg", "title": "TradeGenome · NATGAS SELL · FVG", "text": "Entry limit 3.012\nSL 3.067 (55 ticks)"})
    assert g["stop_dist"] == pytest.approx(0.055)
    assert setup_of({"kind": "emabuy", "title": "TradeGenome · GOLD BUY · forming", "text": "Return candle closed"})["stop_dist"] is None


def _exc_store():
    from bots.tradegenome_sentinel.news import impact
    rows = [reactions.excursion("xau", T, _exc_minutes(30.0, 3)) | {"event_key": "us_jobs:2026-10"}]
    p = Path(__import__("tempfile").mkdtemp()) / "e.json"
    impact.add_exc(rows, p)
    return impact.load_exc(p)


RULE = {"xau": {"ema5": {"median": 11.4, "n": 640, "label": "EMA5 rule stop", "computed_ms": 1}}}


def test_warnings_compare_the_trade_sl_and_the_setup_rule_stop():
    st, _, _ = _ff_state(1)
    exc = _exc_store()
    out = alerts.decide(st, T - 15 * MIN, POS, {}, PRICES, {}, set(), exc=exc, rule=RULE)
    assert "vs your SL 24.10 (LONG): moved past it against a long in 1 of 1 within 5 min" in out[0].text
    setup = {"xau": {"title": "GOLD BUY · EMA buy 15M forming", "engine": "ema5", "side": "long", "stop_dist": None}}
    out = alerts.decide(st, T - 15 * MIN, {}, setup, PRICES, {}, set(), exc=exc, rule=RULE)
    assert "vs EMA5 rule stop (median of 640 rule trades) 11.40 (LONG)" in out[0].text
    setup["xau"]["stop_dist"] = 20.94
    out = alerts.decide(st, T - 15 * MIN, {}, setup, PRICES, {}, set(), exc=exc, rule=RULE)
    assert "vs this setup's rule stop 20.94 (LONG)" in out[0].text


def test_news_board_shows_each_rule_stop_on_that_market():
    from bots.tradegenome_sentinel.news import board
    st, _, _ = _ff_state(1)
    out = board.text(T - 180 * MIN, "/news gold", st, {}, _exc_store(), RULE)
    assert "vs EMA5 rule stop (median of 640) 11.40: against a long 1 of 1, against a short 0 of 1 within 5 min" in out


def test_review_says_when_the_sl_was_reached_and_when_price_came_back(monkeypatch):
    st, _, _ = _ff_state(1)
    m = _exc_minutes(30.0, 3)
    monkeypatch.setattr(reactions.candles, "minutes", lambda mk, a, b: {**_minutes(T), **m})
    tr = review.Trade("xau", T - 60 * MIN, T + 10 * MIN, "long", 100.0, 80.0)
    out = review.text(tr, st, exc={})
    assert "it reached your SL 80.00 at 19:00 and closed back past it at 19:03" in out
    assert not FORBIDDEN.search(out)


# ---- severity (descriptive: the size of past release minutes on CoinDCX) ---------------------------------------------

def test_severity_levels_and_not_rated_below_five():
    from bots.tradegenome_sentinel.news import impact
    st = lambda x, n=10: {"n": n, "median": 30.0, "median_x": x}  # noqa: E731
    assert impact.severity(st(12.2))[1] == "HIGH" and impact.severity(st(8.0))[1] == "HIGH"
    assert impact.severity(st(4.5))[1] == "MEDIUM" and impact.severity(st(3.5))[1] == "LOW"
    assert impact.severity(st(20.0, 4))[1] == "NOT RATED" and impact.severity(None)[1] == "NOT RATED"


def test_severity_line_covers_all_four_markets_hardest_first():
    from bots.tradegenome_sentinel.news import impact
    stats = {("us_cpi", "xau"): {"n": 10, "median": 34.23, "median_x": 12.2}, ("us_cpi", "xag"): {"n": 9, "median": 1.28, "median_x": 13.8},
             ("us_cpi", "cl"): {"n": 7, "median": 0.32, "median_x": 2.9}, ("us_cpi", "natgas"): {"n": 3, "median": 0.009, "median_x": 2.4}}
    line = impact.severity_line("us_cpi", stats)
    assert line == ("Severity:\n   🔴 SILVER HIGH (1.28, 14×)\n   🔴 GOLD HIGH (34.23, 12×)\n   🟢 CRUDE LOW (0.32, 2.9×)\n"
                    "   ⚪ NATGAS not rated (n 3)")
    assert not FORBIDDEN.search(line)


def test_severity_shows_in_news_price_and_warnings():
    from bots.tradegenome_sentinel.news import board
    st, _, _ = _ff_state(1)
    stats = {("us_jobs", "xau"): {"n": 10, "median": 38.6, "median_x": 19.0, "max": 110.0, "max_ms": T, "up": 4, "down": 6, "back": 1}}
    assert "Severity:\n      🔴 GOLD HIGH (38.60, 19×)" in board.text(T - 180 * MIN, "/news", st, stats, {}, {})
    assert "Severity:\n   🔴 GOLD HIGH (38.60, 19×)" in alerts.decide(st, T - 60 * MIN, {}, {}, PRICES, stats, set())[0].text


def test_book_plan_records_each_release_for_its_markets():
    from bots.tradegenome_sentinel.news import book
    st = {"events": {"us_cpi:2027-01": {"type": "us_cpi", "scheduled_ms": 10_000_000, "status": "scheduled"},
                     "eia_gas:2027-W2": {"type": "eia_gas", "scheduled_ms": 20_000_000, "status": "scheduled"},
                     "reopen:x": {"type": "session_reopen", "scheduled_ms": 15_000_000, "status": "scheduled"},
                     "us_jobs:2027-01": {"type": "us_jobs", "scheduled_ms": 30_000_000, "status": "cancelled"}}}
    p = book.plan(st, 0)
    assert [(t, k, sorted(m for m, _ in ms)) for t, k, ms in p] == [(10_000_000, "us_cpi:2027-01", ["cl", "xag", "xau"]),
                                                                   (20_000_000, "eia_gas:2027-W2", ["natgas"])]
    assert book.plan(st, 10_000_000 + book.AFTER_S * 1000) == [(20_000_000, "eia_gas:2027-W2", [("natgas", "B-NATGAS_USDT")])]
    st["events"]["us_claims:2027-W1"] = {"type": "us_claims", "scheduled_ms": 10_000_000, "status": "scheduled"}
    first = book.plan(st, 0)[0]
    assert first[1] == "us_claims:2027-W1+us_cpi:2027-01" and [m for m, _ in first[2]] == ["cl", "xag", "xau"]  # one recording
